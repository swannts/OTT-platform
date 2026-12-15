use super::{content_repository::IdRecord, events::AnalyticsEvent};
use laravel::db::{self, col};
use std::collections::{HashMap, HashSet};

#[derive(db::FromRow)]
pub(super) struct PlaybackSession {
    pub(super) user_id: Option<i64>,
    pub(super) profile_id: Option<i64>,
    pub(super) content_id: String,
    pub(super) content_type: String,
    pub(super) viewer_key: Option<String>,
    pub(super) media_version: Option<String>,
    pub(super) created_at: Option<String>,
    pub(super) ended_at: Option<String>,
}

#[derive(db::FromRow)]
struct ConsentRecord {
    consented: Option<i64>,
}

#[derive(db::FromRow)]
struct PlaybackSessionRecord {
    session_id: String,
    user_id: Option<i64>,
    profile_id: Option<i64>,
    content_id: String,
    content_type: String,
    viewer_key: Option<String>,
    media_version: Option<String>,
    created_at: Option<String>,
    ended_at: Option<String>,
}

pub(super) async fn consent_blocked(user_id: i64) -> laravel::Result<bool> {
    let consent: Option<ConsentRecord> = db::table("marketing_consents")
        .select(["consented"])
        .filter(col("user_id").eq(user_id))
        .filter(col("channel").eq("analytics"))
        .first()
        .await?;
    Ok(consent.is_some_and(|consent| consent.consented.unwrap_or(0) == 0))
}

pub(super) struct Audience {
    pub(super) profile_ids: HashSet<i64>,
    pub(super) sessions: HashMap<String, PlaybackSession>,
}

pub(super) async fn load(actor: Option<i64>, parsed: &[AnalyticsEvent]) -> laravel::Result<Audience> {
    let profile_ids: HashSet<i64> = if let Some(user_id) = actor {
        db::table("user_multi_profiles")
            .select(["id"])
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .get::<IdRecord>()
            .await?
            .into_iter()
            .filter_map(|record| record.id.parse::<i64>().ok())
            .collect()
    } else {
        HashSet::new()
    };

    let session_ids: Vec<String> = parsed
        .iter()
        .filter_map(|event| event.playback_session_id.clone())
        .collect::<HashSet<_>>()
        .into_iter()
        .collect();
    let sessions: HashMap<String, PlaybackSession> = if session_ids.is_empty() {
        HashMap::new()
    } else {
        db::table("playback_sessions")
            .select([
                "session_id",
                "user_id",
                "profile_id",
                "content_id",
                "content_type",
                "viewer_key",
                "media_version",
                "created_at",
                "ended_at",
            ])
            .filter(col("session_id").is_in(&session_ids))
            .get::<PlaybackSessionRecord>()
            .await?
            .into_iter()
            .map(|row| {
                (
                    row.session_id,
                    PlaybackSession {
                        user_id: row.user_id,
                        profile_id: row.profile_id,
                        content_id: row.content_id,
                        content_type: row.content_type,
                        viewer_key: row.viewer_key,
                        media_version: row.media_version,
                        created_at: row.created_at,
                        ended_at: row.ended_at,
                    },
                )
            })
            .collect()
    };
    Ok(Audience { profile_ids, sessions })
}
