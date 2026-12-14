use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[derive(db::FromRow)]
struct AccountId {
    id: i64,
}

/// Permanently delete the authenticated customer account and retire its customer state.
pub async fn delete(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let user_id = viewer.user_id;
    let deleted = db::transaction(async |_| {
        let account: Option<AccountId> = db::table("users")
            .select(["id"])
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        if account.as_ref().map(|account| account.id) != Some(user_id) {
            return Ok(false);
        }

        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        db::table("playback_sessions")
            .filter(col("user_id").eq(user_id))
            .filter(col("ended_at").is_null())
            .update(db::values! { ended_at: now.clone(), updated_at: now.clone() })
            .await?;
        db::table("sessions")
            .filter(col("user_id").eq(user_id))
            .delete()
            .await?;
        db::table("personal_access_tokens")
            .filter(col("tokenable_id").eq(user_id))
            .filter(col("tokenable_type").eq("App\\Models\\User"))
            .delete()
            .await?;
        // Devices are authorization records. Remove them physically so no
        // stale device row can outlive the account or a live playback session.
        db::table("devices").filter(col("user_id").eq(user_id)).delete().await?;
        db::table("user_multi_profiles")
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .delete()
            .await?;

        // Keep subscription history for billing/audit while deactivating access.
        db::table("subscriptions")
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! { status: "deactivated", updated_at: now.clone() })
            .await?;
        for table in [
            "continue_watch",
            "watchlists",
            "entertainment_downloads",
            "user_reminder",
        ] {
            db::table(table)
                .filter(col("user_id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .update(db::values! { deleted_at: now.clone(), updated_at: now.clone() })
                .await?;
        }
        db::table("users")
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .delete()
            .await?;
        Ok(true)
    })
    .await?;

    if !deleted {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    }
    Ok(Json(json!({ "status": true, "data": null, "message": "Account deleted." })).into_response())
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}
