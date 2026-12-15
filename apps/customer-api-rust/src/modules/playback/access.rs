use super::rentals::{PpvWindow, has_verified_ppv_payment, rental_window_available};
use laravel::db::{self, col};
use laravel::prelude::Dates;
use laravel::prelude::Request;

#[derive(db::FromRow)]
pub(super) struct PlaybackContent {
    pub(super) media_asset_id: Option<i64>,
    pub(super) access: Option<String>,
    pub(super) plan_id: Option<i64>,
    pub(super) is_restricted: Option<i64>,
    pub(super) status: i64,
}

#[derive(db::FromRow)]
struct PlaybackPlan {
    level: Option<i64>,
}

#[derive(db::FromRow)]
struct PlaybackSubscription {
    level: Option<i64>,
    plan_level: Option<i64>,
}

#[derive(db::FromRow)]
struct LegacyPlaybackSource {
    url: Option<String>,
}

pub(super) async fn playback_content(content_id: &str, content_type: &str) -> laravel::Result<Option<PlaybackContent>> {
    let table = match content_type {
        "movie" | "tvshow" => "entertainments",
        "episode" => "episodes",
        "video" => "videos",
        _ => return Ok(None),
    };
    let access_column = if table == "entertainments" {
        "movie_access"
    } else {
        "access"
    };
    let mut query = db::table(table)
        .select(vec![
            "media_asset_id".to_owned(),
            format!("{access_column} as access"),
            "plan_id".to_owned(),
            "is_restricted".to_owned(),
            "status".to_owned(),
        ])
        .filter(col("id").eq(content_id))
        .filter(col("deleted_at").is_null());
    if table == "entertainments" {
        query = query.filter(col("type").eq(content_type));
    }
    query.first::<PlaybackContent>().await
}

pub(super) async fn license_window_allows(content_id: &str, content_type: &str) -> laravel::Result<bool> {
    let refs = playback_license_refs(content_id, content_type).await?;
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    for (kind, id) in refs {
        let windows: Vec<PlaybackLicenseWindow> = db::table("content_license_windows")
            .select(["starts_at", "ends_at"])
            .filter(col("content_type").eq(kind.as_str()))
            .filter(col("content_id").eq(id.as_str()))
            .get()
            .await?;
        if !windows.into_iter().all(|window| {
            window.starts_at.as_deref().is_none_or(|starts| starts <= now.as_str())
                && window.ends_at.as_deref().is_none_or(|ends| ends > now.as_str())
                && !matches!((window.starts_at.as_deref(), window.ends_at.as_deref()), (Some(starts), Some(ends)) if ends <= starts)
        }) {
            return Ok(false);
        }
    }
    Ok(true)
}

#[derive(db::FromRow)]
struct PlaybackLicenseWindow {
    starts_at: Option<String>,
    ends_at: Option<String>,
}

pub(super) async fn territory_policy_allows(
    request: &Request,
    content_id: &str,
    content_type: &str,
) -> laravel::Result<bool> {
    let refs = playback_license_refs(content_id, content_type).await?;
    let mut policies = Vec::new();
    for (kind, id) in refs {
        let territories: Vec<PlaybackTerritory> = db::table("content_license_territories")
            .select(["country_code"])
            .filter(col("content_type").eq(kind.as_str()))
            .filter(col("content_id").eq(id.as_str()))
            .get()
            .await?;
        if !territories.is_empty() {
            policies.push(territories.into_iter().map(|row| row.country_code).collect::<Vec<_>>());
        }
    }
    if policies.is_empty() {
        return Ok(true);
    }
    let Some(country) = crate::modules::commerce::trusted_country(request).await? else {
        return Ok(false);
    };
    Ok(policies
        .iter()
        .all(|allowed| allowed.iter().any(|code| code.eq_ignore_ascii_case(&country))))
}

#[derive(db::FromRow)]
struct PlaybackTerritory {
    country_code: String,
}

async fn playback_license_refs(content_id: &str, content_type: &str) -> laravel::Result<Vec<(String, String)>> {
    let mut refs = Vec::new();
    if content_type == "episode" {
        let parents: Vec<ParentContentType> = db::table("episodes")
            .select(["entertainment_id"])
            .filter(col("id").eq(content_id))
            .get()
            .await?;
        if let Some(parent_id) = parents.first().and_then(|parent| parent.entertainment_id) {
            refs.push(("entertainment".to_owned(), parent_id.to_string()));
        }
    }
    let kind = if matches!(content_type, "movie" | "tvshow") {
        "entertainment"
    } else {
        content_type
    };
    refs.push((kind.to_owned(), content_id.to_owned()));
    Ok(refs)
}

pub(super) async fn has_playback_entitlement(
    user_id: i64,
    content_id: &str,
    content_type: &str,
    content: &PlaybackContent,
) -> laravel::Result<bool> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let access = content
        .access
        .as_deref()
        .unwrap_or_default()
        .trim()
        .to_ascii_lowercase();
    match access.as_str() {
        "free" => Ok(true),
        "pay-per-view" | "unlock" => {
            let mut types = vec![content_type.to_owned()];
            if content_type == "episode" {
                let parents: Vec<ParentContentType> = db::table("episodes")
                    .select(["entertainment_id"])
                    .filter(col("id").eq(content_id))
                    .get()
                    .await?;
                if parents.iter().any(|parent| parent.entertainment_id.is_some()) {
                    types.push("tvshow".to_owned());
                }
            }
            let purchases: Vec<PpvWindow> = db::table("pay_per_views")
                .select([
                    "id",
                    "first_play_date",
                    "view_expiry_date",
                    "access_duration",
                    "DATE_ADD(first_play_date, INTERVAL access_duration DAY) as calculated_expiry",
                ])
                .filter(col("user_id").eq(user_id))
                .filter(col("movie_id").eq(content_id))
                .filter(col("type").is_in(&types))
                .order_by(col("id").desc())
                .get()
                .await?;
            for purchase in purchases {
                if rental_window_available(&purchase, &now) && has_verified_ppv_payment(user_id, purchase.id).await? {
                    return Ok(true);
                }
            }
            Ok(false)
        }
        "paid" | "premium" | "subscription" => {
            let Some(plan_id) = content.plan_id else {
                return Ok(false);
            };
            let required: Option<PlaybackPlan> = db::table("plan")
                .select(["level"])
                .filter(col("id").eq(plan_id))
                .first()
                .await?;
            let required_level = required.and_then(|plan| plan.level).unwrap_or_default();
            if required_level <= 0 {
                return Ok(false);
            }
            let subscription: Option<PlaybackSubscription> = db::table("subscriptions as s")
                .left_join("plan as p", col("p.id").eq(col("s.plan_id")))
                .select(["s.level", "p.level as plan_level"])
                .filter(col("s.user_id").eq(user_id))
                .filter(col("s.status").is_in(["active", "scheduled"]))
                .filter(db::raw!("(s.start_date IS NULL OR s.start_date <= CURRENT_TIMESTAMP)"))
                .filter(db::raw!("(s.end_date IS NULL OR s.end_date > CURRENT_TIMESTAMP)"))
                .filter(col("s.deleted_at").is_null())
                .order_by(col("s.id").desc())
                .first()
                .await?;
            Ok(subscription.is_some_and(|sub| sub.plan_level.or(sub.level).unwrap_or_default() >= required_level))
        }
        _ => Ok(false),
    }
}

#[derive(db::FromRow)]
struct ParentContentType {
    entertainment_id: Option<i64>,
}

pub(super) async fn legacy_playback_source(content_id: &str, content_type: &str) -> laravel::Result<Option<String>> {
    let (table, fk) = match content_type {
        "movie" | "tvshow" => ("entertainment_stream_content_mapping", "entertainment_id"),
        "episode" => ("episode_stream_content_mapping", "episode_id"),
        "video" => ("video_stream_content_mapping", "video_id"),
        _ => return Ok(None),
    };
    let source = db::table(table)
        .select(["url"])
        .filter(col(fk).eq(content_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .first::<LegacyPlaybackSource>()
        .await?;
    Ok(source.and_then(|source| source.url.filter(|url| !url.trim().is_empty())))
}
