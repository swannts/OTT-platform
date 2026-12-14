use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use laravel::time::ToSpan;
use serde_json::json;
use uuid::Uuid;

use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[laravel::input]
#[validate(anyone)]
#[derive(Default)]
struct ConfirmSessionInput {
    session_id: Option<String>,
}

#[laravel::input]
#[validate(anyone)]
#[derive(Default)]
struct CheckSessionInput {
    session_id: Option<String>,
    device_name: Option<String>,
    platform: Option<String>,
}

#[laravel::input]
#[validate(anyone)]
#[derive(Default)]
struct ScanQrInput {
    session_id: Option<String>,
    r#type: Option<String>,
}

#[derive(db::FromRow)]
struct ConfirmedSession {
    user_id: Option<i64>,
}

#[derive(db::FromRow)]
struct WebQrSessionState {
    created_at: String,
}

/// Confirm a TV pairing or authenticate a pending web QR login from the
/// registered mobile device, preserving the legacy Flutter scan endpoint.
pub async fn scan_qr(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: ScanQrInput = request.parse()?;
    let Some(session_id) = input
        .session_id
        .as_deref()
        .filter(|value| Uuid::parse_str(value).is_ok())
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A valid session_id is required.",
        ));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    if input.r#type.as_deref() == Some("television") {
        let updated = db::table("tv_login_sessions")
            .filter(col("session_id").eq(session_id))
            .filter(col("expires_at").gt(now.clone()))
            .filter(col("confirmed_at").is_null())
            .filter(col("consumed_at").is_null())
            .update(db::values! { user_id: viewer.user_id, confirmed_at: now.clone(), updated_at: now })
            .await?;
        if updated == 0 {
            return Ok((
                StatusCode::NOT_FOUND,
                Json(json!({ "status": false, "message": "Session not found or expired." })),
            )
                .into_response());
        }
        return Ok(Json(json!({ "status": true, "message": localized_scan_message(&request, true) })).into_response());
    }

    let Some(session) = db::table("web_qr_sessions")
        .select(["created_at"])
        .filter(col("session_id").eq(session_id))
        .first::<WebQrSessionState>()
        .await?
    else {
        return Ok((
            StatusCode::NOT_FOUND,
            Json(json!({ "message": "QR session not found." })),
        )
            .into_response());
    };
    let cutoff = laravel::now()
        .checked_sub(2.minutes())
        .map_err(|_| laravel::Error::msg("Unable to calculate QR session expiry"))?
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    if session.created_at <= cutoff {
        return Ok((StatusCode::GONE, Json(json!({ "message": "QR session expired" }))).into_response());
    }
    let updated = db::table("web_qr_sessions")
        .filter(col("session_id").eq(session_id))
        .filter(col("created_at").gt(cutoff))
        .update(db::values! {
            user_id: viewer.user_id,
            status: "authenticated",
            confirmed_at: now.clone(),
            updated_at: now,
        })
        .await?;
    if updated != 1 {
        return Ok((StatusCode::GONE, Json(json!({ "message": "QR session expired" }))).into_response());
    }
    Ok(Json(json!({ "status": true, "message": localized_scan_message(&request, false) })).into_response())
}

fn localized_scan_message(request: &Request, television: bool) -> &'static str {
    let locale = request
        .header("app-locale")
        .or_else(|| request.header("global-localization"))
        .or_else(|| request.header("x-locale"))
        .or_else(|| request.header("accept-language"))
        .unwrap_or("en")
        .to_ascii_lowercase();
    match (television, locale.starts_with("bn")) {
        (true, true) => "টিভি সেশন সফলভাবে জেনারেট হয়েছে",
        (false, true) => "আপনার অ্যাকাউন্ট লিঙ্ক করা হয়েছে। অন্য স্ক্রিনে চালিয়ে যান।",
        (true, false) => "Tv Session generated successfully",
        (false, false) => "Your account has been linked. Continue on the other screen.",
    }
}

pub async fn initiate() -> laravel::Result<Response> {
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let now = laravel::now();
    let now_text = now.format("%Y-%m-%d %H:%M:%S").to_string();
    let expires_at = now
        .checked_add(5.minutes())
        .map_err(|_| laravel::Error::msg("Unable to calculate TV pairing expiry"))?
        .format("%Y-%m-%d %H:%M:%S")
        .to_string();
    let session_id = Uuid::new_v4().to_string();
    db::table("tv_login_sessions")
        .insert(db::values! {
            session_id: session_id.as_str(),
            user_id: Option::<i64>::None,
            confirmed_at: Option::<String>::None,
            expires_at: expires_at.as_str(),
            consumed_at: Option::<String>::None,
            created_at: now_text.as_str(),
            updated_at: now_text.as_str(),
        })
        .await?;

    Ok(Json(json!({ "session_id": session_id, "expires_at": expires_at })).into_response())
}

pub async fn confirm(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: ConfirmSessionInput = request.parse()?;
    let Some(session_id) = input
        .session_id
        .as_deref()
        .filter(|value| Uuid::parse_str(value).is_ok())
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A valid session_id is required.",
        ));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let updated = db::table("tv_login_sessions")
        .filter(col("session_id").eq(session_id))
        .filter(col("expires_at").gt(now.clone()))
        .filter(col("confirmed_at").is_null())
        .filter(col("consumed_at").is_null())
        .update(db::values! { user_id: viewer.user_id, confirmed_at: now.clone(), updated_at: now })
        .await?;
    if updated == 0 {
        return Ok(error_response(StatusCode::NOT_FOUND, "Session not found or expired."));
    }

    Ok(Json(json!({ "status": true, "message": "Tv Session generated successfully" })).into_response())
}

pub async fn check(request: Request) -> laravel::Result<Response> {
    let input: CheckSessionInput = request.parse()?;
    let Some(session_id) = input
        .session_id
        .as_deref()
        .filter(|value| Uuid::parse_str(value).is_ok())
    else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A valid session_id is required.",
        ));
    };
    let device_name = input
        .device_name
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "TV device".to_owned());
    let platform = input
        .platform
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "tv".to_owned());
    if device_name.chars().count() > 255 || platform.chars().count() > 64 {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The device information is invalid.",
        ));
    }
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let session: Option<ConfirmedSession> = db::table("tv_login_sessions")
        .select(["user_id"])
        .filter(col("session_id").eq(session_id))
        .filter(col("confirmed_at").is_not_null())
        .filter(col("expires_at").gt(now.clone()))
        .first()
        .await?;
    let Some(session) = session else {
        return Ok((StatusCode::GONE, Json(json!({ "status": "expired" }))).into_response());
    };
    let claimed = db::table("tv_login_sessions")
        .filter(col("session_id").eq(session_id))
        .filter(col("confirmed_at").is_not_null())
        .filter(col("expires_at").gt(now.clone()))
        .filter(col("consumed_at").is_null())
        .update(db::values! { consumed_at: now.clone(), updated_at: now })
        .await?;
    if claimed != 1 {
        return Ok((StatusCode::CONFLICT, Json(json!({ "status": "consumed" }))).into_response());
    }
    let Some(user_id) = session.user_id else {
        return Ok((StatusCode::NOT_FOUND, Json(json!({ "status": "user_not_found" }))).into_response());
    };

    crate::http::handlers::customer_login::complete_tv_login(user_id, session_id, &device_name, &platform).await
}

fn writes_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}
