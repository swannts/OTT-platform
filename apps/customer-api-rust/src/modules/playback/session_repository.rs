use super::stream_policy::stream_limit;
use laravel::db::{self, col};
use laravel::prelude::*;
use uuid::Uuid;

#[derive(db::FromRow)]
struct PlaybackAccount {
    status: i64,
    is_banned: i64,
}

#[derive(db::FromRow)]
struct PlaybackSubscriptionLimit {
    plan_type: Option<String>,
}

#[derive(db::FromRow)]
struct ExistingPlaybackSession {
    id: i64,
    session_id: String,
    media_version: Option<String>,
}

// Keep the lock, plan lookup, count and insert on one transaction.
pub(super) async fn start(
    user_id: i64, device_token_id: i64, profile_id: i64, content_id: &str,
    content_type: &str, media_version: String, now: String, expires_at: String,
) -> laravel::Result<Option<String>> {
    db::transaction(async |_| {
        // Locking the account serializes concurrent starts, preventing stream-limit races.
        let locked: Option<PlaybackAccount> = db::table("users").select(["status", "is_banned"])
            .filter(col("id").eq(user_id)).lock_for_update().first().await?;
        if locked.as_ref().is_none_or(|row| row.status != 1 || row.is_banned != 0) { return Ok(None); }
        db::table("playback_sessions").filter(col("user_id").eq(user_id))
            .filter(col("ended_at").is_null()).filter(col("expires_at").le(now.clone()))
            .update(db::values! { ended_at: now.clone(), updated_at: now.clone() }).await?;
        let existing: Option<ExistingPlaybackSession> = db::table("playback_sessions")
            .select(["id", "session_id", "media_version"])
            .filter(col("user_id").eq(user_id)).filter(col("device_token_id").eq(device_token_id))
            .filter(col("profile_id").eq(profile_id)).filter(col("content_id").eq(content_id))
            .filter(col("content_type").eq(content_type)).filter(col("ended_at").is_null())
            .filter(col("expires_at").gt(now.clone())).lock_for_update().first().await?;
        if let Some(existing) = existing {
            if existing.media_version.as_deref().is_some_and(|version| version != media_version) {
                db::table("playback_sessions").filter(col("id").eq(existing.id))
                    .update(db::values! { ended_at: now.clone(), updated_at: now.clone() }).await?;
            } else {
                db::table("playback_sessions").filter(col("id").eq(existing.id))
                    .update(db::values! { last_heartbeat_at: now.clone(), expires_at: expires_at.clone(), media_version: media_version.clone(), updated_at: now.clone() }).await?;
                return Ok(Some(existing.session_id));
            }
        }
        let plan: Option<PlaybackSubscriptionLimit> = db::table("subscriptions").select(["plan_type"])
            .filter(col("user_id").eq(user_id)).filter(col("status").is_in(["active", "scheduled"]))
            .filter(db::raw!("(start_date IS NULL OR start_date <= CURRENT_TIMESTAMP)"))
            .filter(db::raw!("(end_date IS NULL OR end_date > CURRENT_TIMESTAMP)"))
            .filter(col("deleted_at").is_null()).order_by(col("id").desc()).first().await?;
        let limit = stream_limit(plan.and_then(|row| row.plan_type)).unwrap_or(1).clamp(1, 10);
        let active: u64 = db::table("playback_sessions").filter(col("user_id").eq(user_id))
            .filter(col("ended_at").is_null()).filter(col("expires_at").gt(now.clone())).count().await?;
        if active >= limit as u64 { return Ok(None); }
        let session_id = Uuid::new_v4().to_string();
        db::table("playback_sessions").insert(db::values! {
            session_id: session_id.clone(), user_id: user_id, device_token_id: device_token_id,
            profile_id: profile_id, content_id: content_id.to_owned(), content_type: content_type.to_owned(),
            media_version: media_version.clone(), viewer_key: format!("user:{}", user_id),
            last_heartbeat_at: now.clone(), expires_at: expires_at.clone(), ended_at: Option::<String>::None,
            created_at: now.clone(), updated_at: now.clone(),
        }).await?;
        Ok(Some(session_id))
    }).await
}
