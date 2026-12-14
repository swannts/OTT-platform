use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use laravel::validation::ValidRequest;
use serde_json::json;

use crate::http::handlers::customer_auth::{CustomerManagementSession, resolve_device_management_session};

#[laravel::input]
#[validate(anyone)]
pub struct RevokeDeviceInput {
    #[validate(required)]
    device_id: i64,
}

#[derive(db::FromRow)]
struct DeviceSession {
    id: i64,
    sanctum_token_id: Option<i64>,
}

/// Revoke a selected device using a short-lived, explicitly scoped token.
pub async fn revoke(input: ValidRequest<RevokeDeviceInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    if form.device_id <= 0 {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "device_id must be a positive integer.",
        ));
    }
    let Some(session) = resolve_device_management_session(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !session.can_manage_devices {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This token cannot manage device sessions.",
        ));
    }
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let result = db::transaction(async |_| {
        let device: Option<DeviceSession> = db::table("devices")
            .select(["id", "sanctum_token_id"])
            .filter(col("id").eq(form.device_id))
            .filter(col("user_id").eq(session.user_id))
            .lock_for_update()
            .first()
            .await?;
        let Some(device) = device else {
            return Ok(Err(StatusCode::NOT_FOUND));
        };
        if device.sanctum_token_id == Some(session.token_id) {
            return Ok(Err(StatusCode::UNPROCESSABLE_ENTITY));
        }

        if let Some(token_id) = device.sanctum_token_id {
            db::table("playback_sessions")
                .filter(col("user_id").eq(session.user_id))
                .filter(col("device_token_id").eq(token_id))
                .filter(col("ended_at").is_null())
                .update(db::values! { ended_at: now.clone(), updated_at: now.clone() })
                .await?;
            db::table("personal_access_tokens")
                .filter(col("id").eq(token_id))
                .filter(col("tokenable_id").eq(session.user_id))
                .filter(col("tokenable_type").eq("App\\Models\\User"))
                .delete()
                .await?;
        }
        db::table("devices")
            .filter(col("id").eq(device.id))
            .filter(col("user_id").eq(session.user_id))
            .delete()
            .await?;
        revoke_management_token(&session).await?;
        Ok(Ok(()))
    })
    .await?;

    match result {
        Ok(()) => {
            Ok(Json(json!({ "status": true, "data": null, "message": "Device session revoked." })).into_response())
        }
        Err(StatusCode::NOT_FOUND) => Ok(error_response(StatusCode::NOT_FOUND, "Device not found.")),
        Err(StatusCode::UNPROCESSABLE_ENTITY) => Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This temporary device-management session cannot revoke itself.",
        )),
        Err(status) => Ok(error_response(status, "The device session could not be revoked.")),
    }
}

/// Revoke every session on the account, including the management token.
pub async fn revoke_all(request: Request) -> laravel::Result<Response> {
    let Some(session) = resolve_device_management_session(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !session.can_manage_devices {
        return Ok(error_response(
            StatusCode::FORBIDDEN,
            "This token cannot manage device sessions.",
        ));
    }
    if !writes_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "The scoped customer write database is not configured.",
        ));
    }

    db::transaction(async |_| {
        let devices: Vec<DeviceSession> = db::table("devices")
            .select(["id", "sanctum_token_id"])
            .filter(col("user_id").eq(session.user_id))
            .lock_for_update()
            .get()
            .await?;
        let token_ids = devices
            .iter()
            .filter_map(|device| device.sanctum_token_id)
            .collect::<Vec<_>>();
        if !token_ids.is_empty() {
            let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
            db::table("playback_sessions")
                .filter(col("user_id").eq(session.user_id))
                .filter(col("device_token_id").is_in(&token_ids))
                .filter(col("ended_at").is_null())
                .update(db::values! { ended_at: now.clone(), updated_at: now })
                .await?;
        }
        db::table("personal_access_tokens")
            .filter(col("tokenable_type").eq("App\\Models\\User"))
            .filter(col("tokenable_id").eq(session.user_id))
            .delete()
            .await?;
        db::table("devices")
            .filter(col("user_id").eq(session.user_id))
            .delete()
            .await?;
        Ok(())
    })
    .await?;

    Ok(Json(json!({
        "status": true,
        "data": null,
        "message": "All device sessions revoked. Sign in again to continue."
    }))
    .into_response())
}

async fn revoke_management_token(session: &CustomerManagementSession) -> laravel::Result<()> {
    db::table("personal_access_tokens")
        .filter(col("id").eq(session.token_id))
        .filter(col("tokenable_id").eq(session.user_id))
        .filter(col("tokenable_type").eq("App\\Models\\User"))
        .delete()
        .await?;
    Ok(())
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
