use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::http::handlers::customer_auth::{resolve_customer_viewer, resolve_device_management_session};

#[derive(db::FromRow)]
struct TvLoginSessionId {
    id: i64,
}

#[derive(db::FromRow)]
struct DeviceRecord {
    id: i64,
    sanctum_token_id: Option<i64>,
    session_id: Option<String>,
    device_id: Option<String>,
}

/// Log a customer out of one of their registered devices.
pub async fn device_logout(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_account_access(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let Some(device_id) = query_integer(&request, "id").filter(|value| *value > 0) else {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A valid device id is required.",
        ));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let result = db::transaction(async |_| {
        let device: Option<DeviceRecord> = db::table("devices")
            .select(["id", "sanctum_token_id", "session_id", "device_id"])
            .filter(col("id").eq(device_id))
            .filter(col("user_id").eq(user_id))
            .lock_for_update()
            .first()
            .await?;
        let Some(device) = device else {
            return Ok(false);
        };
        if let Some(token_id) = device.sanctum_token_id {
            db::table("playback_sessions")
                .filter(col("user_id").eq(user_id))
                .filter(col("device_token_id").eq(token_id))
                .filter(col("ended_at").is_null())
                .update(db::values! { ended_at: now.clone(), updated_at: now.clone() })
                .await?;
            db::table("personal_access_tokens")
                .filter(col("id").eq(token_id))
                .filter(col("tokenable_id").eq(user_id))
                .filter(col("tokenable_type").eq("App\\Models\\User"))
                .delete()
                .await?;
        }
        if let Some(session_id) = device.session_id.as_deref() {
            db::table("sessions")
                .filter(col("user_id").eq(user_id))
                .filter(col("id").eq(session_id))
                .delete()
                .await?;
        }
        db::table("devices")
            .filter(col("id").eq(device.id))
            .filter(col("user_id").eq(user_id))
            .delete()
            .await?;
        Ok(true)
    })
    .await?;
    if !result {
        return Ok(error_response(StatusCode::NOT_FOUND, "Device not found."));
    }
    Ok(Json(json!({ "status": true, "data": null, "message": "Device logged out." })).into_response())
}

/// Revoke all customer devices, sessions, tokens, and active playback grants.
pub async fn logout_all(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_account_access(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::transaction(async |_| {
        let devices: Vec<DeviceRecord> = db::table("devices")
            .select(["id", "sanctum_token_id", "session_id", "device_id"])
            .filter(col("user_id").eq(user_id))
            .lock_for_update()
            .get()
            .await?;
        let token_ids = devices
            .iter()
            .filter_map(|device| device.sanctum_token_id)
            .collect::<Vec<_>>();
        if !token_ids.is_empty() {
            db::table("playback_sessions")
                .filter(col("user_id").eq(user_id))
                .filter(col("device_token_id").is_in(&token_ids))
                .filter(col("ended_at").is_null())
                .update(db::values! { ended_at: now.clone(), updated_at: now.clone() })
                .await?;
        }

        db::table("sessions")
            .filter(col("user_id").eq(user_id))
            .delete()
            .await?;
        let session_ids = devices
            .iter()
            .filter_map(|device| device.session_id.as_deref())
            .collect::<Vec<_>>();
        if !session_ids.is_empty() {
            db::table("sessions")
                .filter(col("id").is_in(&session_ids))
                .delete()
                .await?;
        }
        let device_addresses = devices
            .iter()
            .filter_map(|device| device.device_id.as_deref())
            .collect::<Vec<_>>();
        if !device_addresses.is_empty() {
            db::table("sessions")
                .filter(col("user_id").eq(user_id))
                .filter(col("ip_address").is_in(&device_addresses))
                .delete()
                .await?;
        }

        db::table("devices").filter(col("user_id").eq(user_id)).delete().await?;
        db::table("personal_access_tokens")
            .filter(col("tokenable_id").eq(user_id))
            .filter(col("tokenable_type").eq("App\\Models\\User"))
            .delete()
            .await?;
        Ok(())
    })
    .await?;

    Ok(Json(json!({
        "status": true,
        "data": [],
        "message": "All customer devices have been logged out."
    }))
    .into_response())
}

async fn resolve_account_access(request: &Request) -> laravel::Result<Option<i64>> {
    if let Some(viewer) = resolve_customer_viewer(request).await? {
        return Ok(Some(viewer.user_id));
    }
    let Some(management) = resolve_device_management_session(request).await? else {
        return Ok(None);
    };
    if management.can_manage_devices && management.token_name == "device-management" {
        return Ok(Some(management.user_id));
    }
    Ok(None)
}

fn query_integer(request: &Request, key: &str) -> Option<i64> {
    request.uri().query()?.split('&').find_map(|pair| {
        let (name, value) = pair.split_once('=')?;
        (name == key).then(|| value.parse::<i64>().ok()).flatten()
    })
}

/// Revoke only the authenticated Sanctum session and its device-bound playback.
/// This mirrors the customer logout contract without touching other devices.
pub async fn logout(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::transaction(async |_| {
        db::table("playback_sessions")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("device_token_id").eq(viewer.sanctum_token_id))
            .filter(col("ended_at").is_null())
            .update(db::values! { ended_at: now.clone(), updated_at: now.clone() })
            .await?;

        db::table("devices")
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("sanctum_token_id").eq(viewer.sanctum_token_id))
            .delete()
            .await?;

        let tv_session: Option<TvLoginSessionId> = db::table("tv_login_sessions")
            .select(["id"])
            .filter(col("user_id").eq(viewer.user_id))
            .order_by(col("id").asc())
            .first()
            .await?;
        if let Some(session) = tv_session {
            db::table("tv_login_sessions")
                .filter(col("id").eq(session.id))
                .delete()
                .await?;
        }

        db::table("personal_access_tokens")
            .filter(col("id").eq(viewer.sanctum_token_id))
            .filter(col("tokenable_id").eq(viewer.user_id))
            .filter(col("tokenable_type").eq("App\\Models\\User"))
            .delete()
            .await?;
        Ok(())
    })
    .await?;

    Ok(Json(json!({ "status": true, "data": null, "message": "Logged out." })).into_response())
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
