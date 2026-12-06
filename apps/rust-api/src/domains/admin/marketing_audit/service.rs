use std::{
    collections::{HashMap, HashSet},
    path::{Path as FsPath, PathBuf},
};

use base64::Engine;
use chrono::{NaiveDate, NaiveDateTime, Utc};
use rand::{distributions::Alphanumeric, Rng};
use serde_json::{json, Map, Value};
use sha2::{Digest, Sha256};
use sqlx::MySqlPool;

use crate::{
    shared::{has_permission, pagination_bounds, storage_url},
    ApiError,
};

use super::{
    models::{
        AnalyticsQuery, AuditQuery, BannerInput, BannerRow, CampaignFullRow, CampaignInput,
        CampaignsQuery, CastDetailsQuery, ConsentRow, ConsentUpdateBody, HomepageCatalogQuery,
        PageQuery, RejectCampaignBody, ReportRunRow, ScheduleCampaignBody, ScheduleReportBody,
        UninstallBody, ANALYTICS_GROUP_PERMISSIONS, HOMEPAGE_SECTIONS,
    },
    repository,
};

pub async fn cast_details_v3(pool: &MySqlPool, query: CastDetailsQuery) -> Result<Value, ApiError> {
    let castcrew_id = query.id.ok_or(ApiError::NotFound)?;
    let cast_type = query
        .r#type
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .ok_or(ApiError::NotFound)?;

    let row = repository::find_cast_crew_detail(pool, castcrew_id, cast_type)
        .await?
        .ok_or(ApiError::NotFound)?;

    let movie_count = repository::count_cast_movies(pool, castcrew_id).await?;
    let tvshow_count = repository::count_cast_tvshows(pool, castcrew_id).await?;
    let avg_rating = repository::fetch_cast_avg_rating(pool, castcrew_id).await?;
    let top_genre = repository::fetch_cast_top_genre(pool, castcrew_id).await?;

    let rounded_rating = avg_rating.map(|r| (r * 10.0).round() / 10.0).unwrap_or(0.0);
    let profile_image = storage_url(row.file_url.as_deref(), "image", "castcrew");

    Ok(json!({
        "name": row.name,
        "birth_date": row.dob,
        "birth_place": row.place_of_birth,
        "total_movies": movie_count,
        "total_tv_show": tvshow_count,
        "rating": rounded_rating,
        "role": row.r#type,
        "top_genres": top_genre,
        "profile_image": profile_image,
        "bio": row.bio,
    }))
}

fn validate_hex_token(token: &str) -> Result<String, ApiError> {
    if token.len() != 64 || !token.chars().all(|c| c.is_ascii_hexdigit()) {
        return Err(ApiError::NotFound);
    }
    Ok(hex::encode(Sha256::digest(token.as_bytes())))
}

pub async fn track_click(pool: &MySqlPool, token: &str) -> Result<String, ApiError> {
    let token_hash = validate_hex_token(token)?;
    let row = repository::find_track_click_delivery(pool, &token_hash)
        .await?
        .ok_or(ApiError::NotFound)?;

    repository::mark_delivery_clicked(pool, row.id).await?;

    let mut destination = row.destination_url;
    if row.variant == "B" {
        if let Some(vb_raw) = row.variant_b.as_deref() {
            if let Ok(vb) = serde_json::from_str::<Value>(vb_raw) {
                if let Some(url) = vb.get("destination_url").and_then(Value::as_str) {
                    destination = Some(url.to_owned());
                }
            }
        }
    }

    let dest = destination.ok_or(ApiError::NotFound)?;
    if !dest.starts_with("http://") && !dest.starts_with("https://") {
        return Err(ApiError::NotFound);
    }
    Ok(dest)
}

pub async fn track_open(pool: &MySqlPool, token: &str) -> Result<Vec<u8>, ApiError> {
    let token_hash = validate_hex_token(token)?;
    repository::mark_delivery_opened(pool, &token_hash).await;
    let gif = base64::engine::general_purpose::STANDARD
        .decode("R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=")
        .unwrap_or_default();
    Ok(gif)
}

pub async fn unsubscribe_prompt(pool: &MySqlPool, token: &str) -> Result<String, ApiError> {
    let token_hash = validate_hex_token(token)?;
    let exists = repository::count_unsubscribe_delivery(pool, &token_hash).await?;
    if exists == 0 {
        return Err(ApiError::NotFound);
    }

    let action = format!("/api/marketing/unsubscribe/{token}");
    Ok(format!(
        "<!doctype html><html><head><meta charset=\"utf-8\"><title>Email preferences</title></head>\
         <body><main><h1>Email preferences</h1><p>Confirm that you want to stop marketing email.</p>\
         <form method=\"post\" action=\"{action}\"><button type=\"submit\">Unsubscribe</button></form>\
         </main></body></html>"
    ))
}

pub async fn unsubscribe(pool: &MySqlPool, token: &str) -> Result<String, ApiError> {
    let token_hash = validate_hex_token(token)?;
    let mut tx = pool.begin().await?;
    let delivery = repository::find_unsubscribe_delivery_tx(&mut tx, &token_hash)
        .await?
        .ok_or(ApiError::NotFound)?;

    repository::revoke_email_consent_tx(&mut tx, delivery.user_id, delivery.id).await?;
    tx.commit().await?;

    Ok(
        "<!doctype html><html><head><meta charset=\"utf-8\"><title>Email preferences</title></head>\
         <body><main><h1>Email preferences updated</h1><p>You have been unsubscribed from marketing email.</p>\
         </main></body></html>"
            .to_owned(),
    )
}

pub async fn marketing_consents_show(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let rows = repository::fetch_user_consents(pool, user_id).await?;
    let mut by_channel: HashMap<String, ConsentRow> =
        rows.into_iter().map(|r| (r.channel.clone(), r)).collect();
    let mut data = Map::new();
    for ch in ["email", "push"] {
        if let Some(row) = by_channel.remove(ch) {
            data.insert(
                ch.to_owned(),
                json!({
                    "consented": row.consented != 0,
                    "updated_at": row.updated_at.map(|d| d.and_utc().to_rfc3339()),
                }),
            );
        } else {
            data.insert(
                ch.to_owned(),
                json!({ "consented": false, "updated_at": null }),
            );
        }
    }
    Ok(json!({ "data": data }))
}

pub async fn marketing_consents_update(
    pool: &MySqlPool,
    user_id: u64,
    body: ConsentUpdateBody,
) -> Result<Value, ApiError> {
    if !matches!(body.channel.as_str(), "email" | "push") {
        return Err(ApiError::BadRequest("channel must be email or push"));
    }

    let mut tx = pool.begin().await?;
    let updated =
        repository::upsert_user_consent_tx(&mut tx, user_id, &body.channel, body.consented).await?;
    tx.commit().await?;

    Ok(json!({
        "data": {
            "channel": updated.channel,
            "consented": updated.consented != 0,
            "consented_at": updated.consented_at.map(|d| d.and_utc().to_rfc3339()),
        }
    }))
}

pub async fn audit_logs_index(pool: &MySqlPool, query: AuditQuery) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let (total, rows) =
        repository::list_audit_logs_paginated(pool, &query, per_page, offset).await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|row| {
            let actor = row.actor_id.map(|id| {
                let name = format!(
                    "{} {}",
                    row.actor_first_name.as_deref().unwrap_or(""),
                    row.actor_last_name.as_deref().unwrap_or("")
                )
                .trim()
                .to_owned();
                let display = if name.is_empty() {
                    row.actor_email.unwrap_or_default()
                } else {
                    name
                };
                json!({ "id": id, "name": display })
            });
            json!({
                "id": row.id,
                "actor": actor,
                "action": row.action,
                "resource_type": row.resource_type,
                "resource_id": row.resource_id,
                "request_id": row.request_id,
                "before": row.before_values.as_deref().and_then(|s| serde_json::from_str::<Value>(s).ok()),
                "after": row.after_values.as_deref().and_then(|s| serde_json::from_str::<Value>(s).ok()),
                "outcome": row.outcome,
                "created_at": row.created_at.map(|d| d.and_utc().to_rfc3339()),
            })
        })
        .collect();

    let last_page = ((total as u64).max(1)).div_ceil(per_page);
    Ok(json!({
        "data": data,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

fn csv_escape(val: &str) -> String {
    let neutralized = if val.trim_start().starts_with(['=', '+', '@', '-']) {
        format!("'{val}")
    } else {
        val.to_owned()
    };
    if neutralized.contains([',', '"', '\n', '\r']) {
        format!("\"{}\"", neutralized.replace('"', "\"\""))
    } else {
        neutralized
    }
}

pub async fn audit_logs_export(
    pool: &MySqlPool,
    query: AuditQuery,
) -> Result<(String, String), ApiError> {
    let rows = repository::fetch_audit_logs_export(pool, &query).await?;
    let mut csv = String::from(
        "id,actor_id,action,resource_type,resource_id,request_id,before,after,outcome,created_at\n",
    );
    for row in rows {
        let fields = [
            row.id.to_string(),
            row.actor_id.map(|id| id.to_string()).unwrap_or_default(),
            csv_escape(&row.action),
            csv_escape(row.resource_type.as_deref().unwrap_or("")),
            csv_escape(row.resource_id.as_deref().unwrap_or("")),
            csv_escape(row.request_id.as_deref().unwrap_or("")),
            csv_escape(row.before_values.as_deref().unwrap_or("null")),
            csv_escape(row.after_values.as_deref().unwrap_or("null")),
            csv_escape(&row.outcome),
            csv_escape(
                &row.created_at
                    .map(|d| d.and_utc().to_rfc3339())
                    .unwrap_or_default(),
            ),
        ];
        csv.push_str(&fields.join(","));
        csv.push('\n');
    }

    let filename = format!("admin-audit-{}.csv", Utc::now().format("%Y%m%d-%H%M%S"));
    Ok((filename, csv))
}

fn group_permission(group: &str) -> Option<&'static str> {
    ANALYTICS_GROUP_PERMISSIONS
        .iter()
        .find(|(g, _)| *g == group)
        .map(|(_, p)| *p)
}

fn parse_date_range(
    from: Option<&str>,
    to: Option<&str>,
) -> Result<(NaiveDate, NaiveDate), ApiError> {
    let today = Utc::now().date_naive();
    let end = match to {
        Some(s) => NaiveDate::parse_from_str(s.get(..10).unwrap_or(s), "%Y-%m-%d")
            .map_err(|_| ApiError::BadRequest("invalid to date"))?,
        None => today,
    };
    let start = match from {
        Some(s) => NaiveDate::parse_from_str(s.get(..10).unwrap_or(s), "%Y-%m-%d")
            .map_err(|_| ApiError::BadRequest("invalid from date"))?,
        None => today - chrono::Duration::days(29),
    };
    if start > end || (end - start).num_days() > 365 || end > today {
        return Err(ApiError::BadRequest(
            "Choose a date range of at most 366 days ending today or earlier.",
        ));
    }
    Ok((start, end))
}

async fn compute_analytics_group(
    pool: &MySqlPool,
    group: &str,
    from: NaiveDate,
    to: NaiveDate,
) -> Result<Value, ApiError> {
    let from_dt = format!("{from} 00:00:00");
    let to_dt = format!("{to} 23:59:59");
    match group {
        "audience" => {
            let (new_accounts, new_subscribers, active_accounts) =
                repository::fetch_audience_metrics(pool, &from_dt, &to_dt).await?;
            Ok(json!({
                "new_accounts": new_accounts,
                "active_accounts": active_accounts,
                "new_subscribers": new_subscribers,
                "geography": [],
                "popular_search_terms": [],
                "visitor_series": [],
                "visitor_funnel": {
                    "visitors": 0, "content_views": 0, "playback_starts": 0,
                    "registrations": 0, "subscriptions": 0,
                }
            }))
        }
        "subscriptions" => {
            let (acquired, active, churned) =
                repository::fetch_subscription_metrics(pool, &from_dt, &to_dt).await?;
            Ok(json!({
                "acquired_subscriptions": acquired,
                "new_subscribers": acquired,
                "churned_subscriptions": churned,
                "trial_starts": 0,
                "trial_to_paid_conversions": 0,
                "trial_to_paid_percent": 0.0,
                "active_subscriptions": active,
                "mrr_by_currency": [],
                "conversion_funnel": { "trial_started": 0, "converted_to_paid": 0 },
            }))
        }
        "content" => {
            let popular = repository::fetch_popular_content(pool, &from_dt, &to_dt).await;
            let pop_json: Vec<Value> = popular
                .into_iter()
                .map(|r| json!({ "content_id": r.id, "title": r.name, "type": r.r#type, "views": r.view_count }))
                .collect();
            Ok(json!({
                "watch_hours": 0.0,
                "playback_session_count": 0,
                "session_watch_hours": 0.0,
                "session_completion_rate_percent": null,
                "popular_playback_content": [],
                "continue_watch_records": 0,
                "completion_rate_percent": 0.0,
                "audience_retention_percent": 0.0,
                "popular_content": pop_json,
                "engagement_series": [],
                "retention_curve": [],
            }))
        }
        "revenue" => {
            let paid_count = repository::fetch_paid_payment_count(pool, &from_dt, &to_dt).await;
            Ok(json!({
                "payment_series": [],
                "paid_payment_count": paid_count,
            }))
        }
        "playback" => {
            let (startup_failures, rebuffer_events) =
                repository::fetch_playback_diagnostic_counts(pool, &from_dt, &to_dt).await;
            Ok(json!({
                "startup_failures": startup_failures,
                "rebuffer_events": rebuffer_events,
                "average_startup_ms": null,
                "event_counts": [],
                "quality_distribution": [],
                "platforms": [],
            }))
        }
        _ => Err(ApiError::BadRequest("Unknown analytics report group.")),
    }
}

pub async fn analytics_overview(
    pool: &MySqlPool,
    user_id: u64,
    query: AnalyticsQuery,
) -> Result<Value, ApiError> {
    let mut allowed_groups = Vec::new();
    for (group, perm) in ANALYTICS_GROUP_PERMISSIONS {
        if has_permission(pool, user_id, perm).await? {
            allowed_groups.push(group);
        }
    }
    if allowed_groups.is_empty() {
        return Err(ApiError::Forbidden);
    }

    let (from, to) = parse_date_range(query.from.as_deref(), query.to.as_deref())?;
    let mut data = Map::new();
    data.insert(
        "range".to_owned(),
        json!({ "from": from.to_string(), "to": to.to_string() }),
    );
    data.insert("metric_definitions".to_owned(), json!({}));
    for group in allowed_groups {
        let group_val = compute_analytics_group(pool, group, from, to).await?;
        data.insert(group.to_owned(), group_val);
    }

    Ok(json!({ "data": Value::Object(data) }))
}

pub async fn analytics_realtime(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let can_audience = has_permission(pool, user_id, "analytics.audience.view").await?;
    let can_playback = has_permission(pool, user_id, "analytics.playback.view").await?;
    if !can_audience && !can_playback {
        return Err(ApiError::Forbidden);
    }

    let (active_viewers, active_visitors) = repository::fetch_realtime_counts(pool).await;
    Ok(json!({
        "data": {
            "active_viewers": active_viewers,
            "active_visitor_sessions": active_visitors,
            "measured_at": Utc::now().to_rfc3339(),
            "viewer_window_seconds": 120,
            "visitor_window_seconds": 300,
            "alerts": [],
        }
    }))
}

pub async fn analytics_export(
    pool: &MySqlPool,
    user_id: u64,
    query: AnalyticsQuery,
) -> Result<(String, String), ApiError> {
    let group = query
        .group
        .as_deref()
        .ok_or(ApiError::BadRequest("group is required"))?;
    let perm = group_permission(group).ok_or(ApiError::BadRequest("invalid analytics group"))?;
    if !has_permission(pool, user_id, perm).await? {
        return Err(ApiError::Forbidden);
    }
    let (from, to) = parse_date_range(query.from.as_deref(), query.to.as_deref())?;
    let metrics = compute_analytics_group(pool, group, from, to).await?;
    let meta = json!({ "group": group, "from": from.to_string(), "to": to.to_string() });
    repository::record_audit(
        pool,
        user_id,
        "analytics.exported",
        Some("analytics_report"),
        None,
        None,
        Some(&meta),
    )
    .await;

    let mut csv = String::from("metric,value\n");
    if let Value::Object(map) = metrics {
        for (k, v) in map {
            match v {
                Value::Array(items) => {
                    for (idx, item) in items.iter().enumerate() {
                        let key = format!("{k}.{idx}");
                        let val = item.to_string();
                        csv.push_str(&format!("{},{}\n", csv_escape(&key), csv_escape(&val)));
                    }
                }
                other => {
                    let val = match other {
                        Value::String(s) => s,
                        o => o.to_string(),
                    };
                    csv.push_str(&format!("{},{}\n", csv_escape(&k), csv_escape(&val)));
                }
            }
        }
    }

    let filename = format!(
        "ott-{group}-analytics-{}-{}.csv",
        from.format("%Y%m%d"),
        to.format("%Y%m%d")
    );
    Ok((filename, csv))
}

fn present_report_run(r: &ReportRunRow) -> Value {
    json!({
        "id": r.id,
        "metric_group": r.metric_group,
        "date_from": r.date_from.map(|d| d.to_string()),
        "date_to": r.date_to.map(|d| d.to_string()),
        "scheduled_at": r.scheduled_at.map(|d| d.and_utc().to_rfc3339()),
        "status": r.status,
        "error_code": r.error_code,
        "generated_at": r.generated_at.map(|d| d.and_utc().to_rfc3339()),
        "created_at": r.created_at.map(|d| d.and_utc().to_rfc3339()),
    })
}

pub async fn analytics_reports_index(
    pool: &MySqlPool,
    user_id: u64,
    query: PageQuery,
) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let (total, rows) =
        repository::list_analytics_reports_paginated(pool, user_id, per_page, offset).await?;

    let data: Vec<Value> = rows.iter().map(present_report_run).collect();
    let last_page = ((total as u64).max(1)).div_ceil(per_page);
    Ok(json!({
        "data": data,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    }))
}

pub async fn analytics_reports_schedule(
    pool: &MySqlPool,
    user_id: u64,
    body: ScheduleReportBody,
) -> Result<Value, ApiError> {
    let perm =
        group_permission(&body.group).ok_or(ApiError::BadRequest("invalid analytics group"))?;
    if !has_permission(pool, user_id, perm).await? {
        return Err(ApiError::Forbidden);
    }
    let (from, to) = parse_date_range(Some(&body.from), Some(&body.to))?;
    let sched = chrono::DateTime::parse_from_rfc3339(&body.scheduled_at)
        .map(|dt| dt.naive_utc())
        .or_else(|_| NaiveDateTime::parse_from_str(&body.scheduled_at, "%Y-%m-%d %H:%M:%S"))
        .map_err(|_| ApiError::BadRequest("invalid scheduled_at timestamp"))?;
    if sched <= Utc::now().naive_utc() {
        return Err(ApiError::BadRequest("scheduled_at must be in the future"));
    }

    let item = repository::insert_analytics_report_run(
        pool,
        user_id,
        &body.group,
        &from.to_string(),
        &to.to_string(),
        sched,
    )
    .await?;

    let id_str = item.id.to_string();
    let after = json!({ "group": body.group, "scheduled_at": body.scheduled_at });
    repository::record_audit(
        pool,
        user_id,
        "analytics.report.scheduled",
        Some("analytics_report"),
        Some(&id_str),
        None,
        Some(&after),
    )
    .await;

    Ok(json!({ "data": present_report_run(&item) }))
}

pub async fn analytics_report_show(
    pool: &MySqlPool,
    user_id: u64,
    report: u64,
) -> Result<Value, ApiError> {
    let item = repository::find_analytics_report_run(pool, report, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;

    let perm = group_permission(&item.metric_group).ok_or(ApiError::Forbidden)?;
    if !has_permission(pool, user_id, perm).await? {
        return Err(ApiError::Forbidden);
    }

    Ok(json!({ "data": present_report_run(&item) }))
}

pub async fn marketing_overview(pool: &MySqlPool) -> Result<Value, ApiError> {
    let (banners, templates) = repository::fetch_marketing_overview_counts(pool).await;
    Ok(json!({
        "data": {
            "banners": banners,
            "notification_templates": templates,
        }
    }))
}

pub async fn marketing_dashboard(pool: &MySqlPool) -> Result<Value, ApiError> {
    let (campaigns, scheduled, active, expired, banners, email_consents, push_consents) =
        repository::fetch_marketing_dashboard_counts(pool).await?;

    Ok(json!({
        "data": {
            "campaigns": campaigns,
            "scheduled": scheduled,
            "active": active,
            "expired": expired,
            "banners": banners,
            "email_consents": email_consents,
            "push_consents": push_consents,
        }
    }))
}

fn present_campaign(row: CampaignFullRow) -> Value {
    json!({
        "id": row.id,
        "name": row.name,
        "slug": row.slug,
        "kind": row.kind,
        "channel": row.channel,
        "status": row.status,
        "audience_segment": row.audience_segment,
        "subject": row.subject,
        "body": row.body,
        "call_to_action": row.call_to_action,
        "destination_url": row.destination_url,
        "coupon_id": row.coupon_id,
        "featured_content": row.featured_content.as_deref().and_then(|s| serde_json::from_str::<Value>(s).ok()),
        "landing_page": row.landing_page.as_deref().and_then(|s| serde_json::from_str::<Value>(s).ok()),
        "variant_b": row.variant_b.as_deref().and_then(|s| serde_json::from_str::<Value>(s).ok()),
        "variant_b_percent": row.variant_b_percent,
        "scheduled_at": row.scheduled_at.map(|d| d.and_utc().to_rfc3339()),
        "expires_at": row.expires_at.map(|d| d.and_utc().to_rfc3339()),
        "created_by": row.created_by,
        "approved_by": row.approved_by,
        "approved_at": row.approved_at.map(|d| d.and_utc().to_rfc3339()),
        "published_at": row.published_at.map(|d| d.and_utc().to_rfc3339()),
        "deactivated_at": row.deactivated_at.map(|d| d.and_utc().to_rfc3339()),
        "created_at": row.created_at.map(|d| d.and_utc().to_rfc3339()),
        "updated_at": row.updated_at.map(|d| d.and_utc().to_rfc3339()),
        "recipients_count": row.recipients_count,
        "sent_count": row.sent_count,
        "failed_count": row.failed_count,
    })
}

pub async fn marketing_campaigns_index(
    pool: &MySqlPool,
    query: CampaignsQuery,
) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    if let Some(status) = query.status.as_deref().filter(|s| !s.is_empty()) {
        if !matches!(
            status,
            "draft"
                | "pending_approval"
                | "approved"
                | "scheduled"
                | "published"
                | "paused"
                | "expired"
                | "rejected"
        ) {
            return Err(ApiError::BadRequest("invalid campaign status"));
        }
    }

    let status_filter = query.status.as_deref().filter(|s| !s.is_empty());
    let (total, rows) =
        repository::list_campaigns_paginated(pool, status_filter, per_page, offset).await?;
    let data: Vec<Value> = rows.into_iter().map(present_campaign).collect();
    let last_page = ((total as u64).max(1)).div_ceil(per_page);

    Ok(json!({
        "data": data,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    }))
}

async fn validate_campaign_input(
    pool: &MySqlPool,
    user_id: u64,
    input: &CampaignInput,
) -> Result<(), ApiError> {
    if input.name.trim().is_empty() || input.name.len() > 120 {
        return Err(ApiError::BadRequest("invalid campaign name"));
    }
    if !matches!(
        input.kind.as_str(),
        "campaign" | "promotion" | "landing_page" | "featured_collection" | "notification"
    ) {
        return Err(ApiError::BadRequest("invalid campaign kind"));
    }
    if !matches!(
        input.audience_segment.as_str(),
        "all_consented" | "subscribers" | "registered" | "email_consented" | "push_consented"
    ) {
        return Err(ApiError::BadRequest("invalid audience_segment"));
    }
    if input.kind == "notification" {
        if !has_permission(pool, user_id, "marketing.notifications.manage").await? {
            return Err(ApiError::Forbidden);
        }
        if !matches!(input.channel.as_deref(), Some("email" | "push")) {
            return Err(ApiError::BadRequest(
                "Notification campaigns require an email or push channel.",
            ));
        }
    }
    if input.kind == "promotion" {
        if !has_permission(pool, user_id, "marketing.promotions.manage").await? {
            return Err(ApiError::Forbidden);
        }
        if input.coupon_id.is_none() {
            return Err(ApiError::BadRequest(
                "Promotional campaigns must be linked to a coupon.",
            ));
        }
    }
    if input.kind == "featured_collection"
        && input
            .featured_content
            .as_ref()
            .map_or(true, |fc| fc.is_empty())
    {
        return Err(ApiError::BadRequest(
            "Featured collections require at least one content item.",
        ));
    }
    if input.variant_b_percent.unwrap_or(0) > 50 {
        return Err(ApiError::BadRequest("variant_b_percent must be <= 50"));
    }
    Ok(())
}

fn slugify(input: &str) -> String {
    let mut out = String::new();
    let mut prev_dash = false;
    for ch in input.to_ascii_lowercase().chars() {
        if ch.is_ascii_alphanumeric() {
            out.push(ch);
            prev_dash = false;
        } else if !prev_dash && !out.is_empty() {
            out.push('-');
            prev_dash = true;
        }
    }
    out.trim_matches('-').to_owned()
}

pub async fn marketing_campaigns_create(
    pool: &MySqlPool,
    user_id: u64,
    body: CampaignInput,
) -> Result<Value, ApiError> {
    validate_campaign_input(pool, user_id, &body).await?;

    let suffix: String = rand::thread_rng()
        .sample_iter(&Alphanumeric)
        .take(6)
        .map(char::from)
        .collect::<String>()
        .to_ascii_lowercase();
    let slug = body
        .slug
        .clone()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| format!("{}-{suffix}", slugify(&body.name)));

    let fc_json = body
        .featured_content
        .as_ref()
        .and_then(|v| serde_json::to_string(v).ok());
    let lp_json = body
        .landing_page
        .as_ref()
        .and_then(|v| serde_json::to_string(v).ok());
    let vb_json = body
        .variant_b
        .as_ref()
        .and_then(|v| serde_json::to_string(v).ok());

    let id = repository::insert_campaign(
        pool,
        &body,
        &slug,
        fc_json.as_deref(),
        lp_json.as_deref(),
        vb_json.as_deref(),
        user_id,
    )
    .await?;

    let id_str = id.to_string();
    let after = json!({ "kind": body.kind, "channel": body.channel });
    repository::record_audit(
        pool,
        user_id,
        "marketing.campaign.created",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        None,
        Some(&after),
    )
    .await;

    let campaign = repository::fetch_campaign(pool, id).await?;
    Ok(json!({ "data": present_campaign(campaign) }))
}

pub async fn marketing_campaigns_update(
    pool: &MySqlPool,
    user_id: u64,
    campaign_id: u64,
    body: CampaignInput,
) -> Result<Value, ApiError> {
    let existing = repository::fetch_campaign(pool, campaign_id).await?;
    if !matches!(existing.status.as_str(), "draft" | "rejected") {
        return Err(ApiError::Conflict(
            "Only draft or rejected campaigns can be edited.",
        ));
    }
    validate_campaign_input(pool, user_id, &body).await?;

    let fc_json = body
        .featured_content
        .as_ref()
        .and_then(|v| serde_json::to_string(v).ok());
    let lp_json = body
        .landing_page
        .as_ref()
        .and_then(|v| serde_json::to_string(v).ok());
    let vb_json = body
        .variant_b
        .as_ref()
        .and_then(|v| serde_json::to_string(v).ok());

    repository::update_campaign(
        pool,
        campaign_id,
        &body,
        fc_json.as_deref(),
        lp_json.as_deref(),
        vb_json.as_deref(),
    )
    .await?;

    let id_str = campaign_id.to_string();
    let before = json!({ "name": existing.name, "kind": existing.kind, "channel": existing.channel, "status": existing.status });
    let after = json!({ "name": body.name, "kind": body.kind, "channel": body.channel, "status": existing.status });
    repository::record_audit(
        pool,
        user_id,
        "marketing.campaign.updated",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    let updated = repository::fetch_campaign(pool, campaign_id).await?;
    Ok(json!({ "data": present_campaign(updated) }))
}

async fn assert_campaign_eligible(
    pool: &MySqlPool,
    campaign: &CampaignFullRow,
) -> Result<(), ApiError> {
    if campaign.kind == "promotion" {
        let coupon_ok =
            repository::count_eligible_coupon(pool, campaign.coupon_id.unwrap_or(0)).await?;
        if coupon_ok == 0 {
            return Err(ApiError::BadRequest(
                "The linked coupon is not currently eligible for publication.",
            ));
        }
    }
    if campaign.kind == "featured_collection" {
        let count = campaign
            .featured_content
            .as_deref()
            .and_then(|s| serde_json::from_str::<Vec<Value>>(s).ok())
            .map(|v| v.len())
            .unwrap_or(0);
        if count == 0 {
            return Err(ApiError::BadRequest("featured_content is required"));
        }
    }
    if campaign.kind == "notification"
        && (!matches!(campaign.channel.as_deref(), Some("email" | "push"))
            || campaign.body.trim().is_empty())
    {
        return Err(ApiError::BadRequest(
            "notification campaign requires channel and body",
        ));
    }
    Ok(())
}

pub async fn marketing_campaigns_submit(
    pool: &MySqlPool,
    user_id: u64,
    campaign_id: u64,
) -> Result<Value, ApiError> {
    let campaign = repository::fetch_campaign(pool, campaign_id).await?;
    if !matches!(campaign.status.as_str(), "draft" | "rejected") {
        return Err(ApiError::Conflict("Campaign cannot be submitted."));
    }
    repository::set_campaign_status(pool, campaign_id, "pending_approval").await?;
    let id_str = campaign_id.to_string();
    let after = json!({ "status": "pending_approval" });
    repository::record_audit(
        pool,
        user_id,
        "marketing.campaign.submitted",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        None,
        Some(&after),
    )
    .await;
    let updated = repository::fetch_campaign(pool, campaign_id).await?;
    Ok(json!({ "data": present_campaign(updated) }))
}

pub async fn marketing_campaigns_approve(
    pool: &MySqlPool,
    user_id: u64,
    campaign_id: u64,
) -> Result<Value, ApiError> {
    let campaign = repository::fetch_campaign(pool, campaign_id).await?;
    if campaign.status != "pending_approval" {
        return Err(ApiError::Conflict("Campaign is not pending approval."));
    }
    if campaign.created_by == user_id {
        return Err(ApiError::Forbidden);
    }
    assert_campaign_eligible(pool, &campaign).await?;

    repository::approve_campaign(pool, campaign_id, user_id).await?;

    let id_str = campaign_id.to_string();
    let before = json!({ "status": "pending_approval" });
    let after = json!({ "status": "approved" });
    repository::record_audit(
        pool,
        user_id,
        "marketing.campaign.approved",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    let updated = repository::fetch_campaign(pool, campaign_id).await?;
    Ok(json!({ "data": present_campaign(updated) }))
}

pub async fn marketing_campaigns_reject(
    pool: &MySqlPool,
    user_id: u64,
    campaign_id: u64,
    body: RejectCampaignBody,
) -> Result<Value, ApiError> {
    let campaign = repository::fetch_campaign(pool, campaign_id).await?;
    if campaign.status != "pending_approval" {
        return Err(ApiError::Conflict("Campaign is not pending approval."));
    }
    if campaign.created_by == user_id {
        return Err(ApiError::Forbidden);
    }
    if body.review_note.trim().len() < 5 || body.review_note.len() > 2000 {
        return Err(ApiError::BadRequest(
            "review_note must be between 5 and 2000 characters",
        ));
    }

    repository::set_campaign_status(pool, campaign_id, "rejected").await?;

    let id_str = campaign_id.to_string();
    let before = json!({ "status": "pending_approval" });
    let after = json!({ "status": "rejected", "review_note": body.review_note });
    repository::record_audit(
        pool,
        user_id,
        "marketing.campaign.rejected",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    let updated = repository::fetch_campaign(pool, campaign_id).await?;
    Ok(json!({ "data": present_campaign(updated) }))
}

pub async fn marketing_campaigns_schedule(
    pool: &MySqlPool,
    user_id: u64,
    campaign_id: u64,
    body: ScheduleCampaignBody,
) -> Result<Value, ApiError> {
    let campaign = repository::fetch_campaign(pool, campaign_id).await?;
    if campaign.status != "approved" {
        return Err(ApiError::Conflict(
            "Campaign approval is required before scheduling.",
        ));
    }
    assert_campaign_eligible(pool, &campaign).await?;

    let sched = chrono::DateTime::parse_from_rfc3339(&body.scheduled_at)
        .map(|dt| dt.naive_utc())
        .or_else(|_| NaiveDateTime::parse_from_str(&body.scheduled_at, "%Y-%m-%d %H:%M:%S"))
        .map_err(|_| ApiError::BadRequest("invalid scheduled_at"))?;
    let exp = match body.expires_at.as_deref() {
        Some(s) if !s.trim().is_empty() => Some(
            chrono::DateTime::parse_from_rfc3339(s)
                .map(|dt| dt.naive_utc())
                .or_else(|_| NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S"))
                .map_err(|_| ApiError::BadRequest("invalid expires_at"))?,
        ),
        _ => None,
    };

    repository::schedule_campaign(pool, campaign_id, sched, exp).await?;

    let id_str = campaign_id.to_string();
    let after =
        json!({ "scheduled_at": sched.to_string(), "expires_at": exp.map(|d| d.to_string()) });
    repository::record_audit(
        pool,
        user_id,
        "marketing.campaign.scheduled",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        None,
        Some(&after),
    )
    .await;

    let updated = repository::fetch_campaign(pool, campaign_id).await?;
    Ok(json!({ "data": present_campaign(updated) }))
}

pub async fn marketing_campaigns_pause(
    pool: &MySqlPool,
    user_id: u64,
    campaign_id: u64,
) -> Result<Value, ApiError> {
    let campaign = repository::fetch_campaign(pool, campaign_id).await?;
    if !matches!(campaign.status.as_str(), "scheduled" | "published") {
        return Err(ApiError::Conflict("Campaign cannot be paused."));
    }
    repository::pause_campaign(pool, campaign_id).await?;

    let id_str = campaign_id.to_string();
    let before = json!({ "status": campaign.status });
    let after = json!({ "status": "paused" });
    repository::record_audit(
        pool,
        user_id,
        "marketing.campaign.deactivated",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    let updated = repository::fetch_campaign(pool, campaign_id).await?;
    Ok(json!({ "data": present_campaign(updated) }))
}

pub async fn marketing_campaigns_analytics(
    pool: &MySqlPool,
    campaign_id: u64,
) -> Result<Value, ApiError> {
    let campaign = repository::fetch_campaign(pool, campaign_id).await?;
    let rows = repository::fetch_campaign_delivery_agg(pool, campaign_id).await?;

    let perf: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            json!({
                "channel": r.channel,
                "variant": r.variant,
                "status": r.status,
                "count": r.count,
                "opens": r.opens.unwrap_or(0),
                "clicks": r.clicks.unwrap_or(0),
            })
        })
        .collect();

    Ok(json!({
        "data": {
            "campaign": {
                "id": campaign.id,
                "name": campaign.name,
                "status": campaign.status,
                "published_at": campaign.published_at.map(|d| d.and_utc().to_rfc3339()),
                "expires_at": campaign.expires_at.map(|d| d.and_utc().to_rfc3339()),
            },
            "performance": perf,
        }
    }))
}

pub async fn marketing_segments(pool: &MySqlPool) -> Result<Value, ApiError> {
    let (email_consented, push_consented, subscribers, registered) =
        repository::fetch_marketing_segments(pool).await?;

    Ok(json!({
        "data": {
            "all_consented": { "email": email_consented, "push": push_consented },
            "email_consented": { "email": email_consented },
            "push_consented": { "push": push_consented },
            "subscribers": subscribers,
            "registered": registered,
        }
    }))
}

fn present_banner(b: &BannerRow) -> Value {
    json!({
        "id": b.id,
        "title": b.title,
        "banner_for": b.banner_for,
        "type": b.r#type,
        "type_id": b.type_id,
        "type_name": b.type_name,
        "type_name_bn": b.type_name_bn,
        "file_url": b.file_url,
        "poster_url": b.poster_url,
        "description": b.description,
        "description_bn": b.description_bn,
        "click_url": b.click_url,
        "status": b.status != 0,
        "starts_at": b.starts_at.map(|d| d.and_utc().to_rfc3339()),
        "ends_at": b.ends_at.map(|d| d.and_utc().to_rfc3339()),
        "created_by": b.created_by,
        "created_at": b.created_at.map(|d| d.and_utc().to_rfc3339()),
        "updated_at": b.updated_at.map(|d| d.and_utc().to_rfc3339()),
    })
}

pub async fn marketing_banners_index(
    pool: &MySqlPool,
    query: PageQuery,
) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 50);
    let (total, rows) = repository::list_banners_paginated(pool, per_page, offset).await?;

    let data: Vec<Value> = rows.iter().map(present_banner).collect();
    let last_page = ((total as u64).max(1)).div_ceil(per_page);
    Ok(json!({
        "data": data,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    }))
}

pub async fn marketing_banner_content_types(pool: &MySqlPool) -> Result<Value, ApiError> {
    let mut content_types = vec![json!({ "value": "", "label": "Promotional / custom" })];

    let checks: [(&str, &str, &str); 4] = [
        (
            "movie",
            "Movies",
            "SELECT COUNT(*) FROM entertainments WHERE type = 'movie' AND status = 1 AND deleted_at IS NULL",
        ),
        (
            "tvshow",
            "TV shows",
            "SELECT COUNT(*) FROM entertainments WHERE type = 'tvshow' AND status = 1 AND deleted_at IS NULL",
        ),
        (
            "livetv",
            "Live TV",
            "SELECT COUNT(*) FROM live_tv_channel WHERE status = 1 AND deleted_at IS NULL",
        ),
        (
            "video",
            "Videos",
            "SELECT COUNT(*) FROM videos WHERE status = 1 AND deleted_at IS NULL",
        ),
    ];

    for (val, label, sql) in checks {
        let count = repository::count_by_query_scalar(pool, sql).await;
        if count > 0 {
            content_types.push(json!({ "value": val, "label": label }));
        }
    }

    Ok(json!({ "data": { "content_types": content_types } }))
}

pub fn save_banner_artwork(bytes: Vec<u8>, ext: &str) -> Result<Value, ApiError> {
    let root = laravel_root().unwrap_or_else(|| PathBuf::from("."));
    let rel_dir = "marketing/banners";
    let dir = root.join("storage/app/public").join(rel_dir);
    std::fs::create_dir_all(&dir).map_err(|_| ApiError::BadRequest("storage unavailable"))?;
    let filename = format!("{}.{ext}", uuid::Uuid::new_v4());
    let dest = dir.join(&filename);
    std::fs::write(&dest, bytes).map_err(|_| ApiError::BadRequest("failed to save image"))?;

    let url = format!("/storage/{rel_dir}/{filename}");
    Ok(json!({ "data": { "url": url } }))
}

fn validate_banner_input(
    body: &BannerInput,
) -> Result<(Option<NaiveDateTime>, Option<NaiveDateTime>), ApiError> {
    if body.title.trim().is_empty() || body.title.len() > 120 {
        return Err(ApiError::BadRequest("invalid banner title"));
    }
    if !matches!(
        body.banner_for.as_str(),
        "home" | "movie" | "tv_show" | "livetv" | "video" | "promotional"
    ) {
        return Err(ApiError::BadRequest("invalid banner_for"));
    }
    if let Some(t) = body.r#type.as_deref().filter(|s| !s.is_empty()) {
        if !matches!(t, "movie" | "tvshow" | "livetv" | "video") {
            return Err(ApiError::BadRequest("invalid banner type"));
        }
    }
    let parse_opt_dt = |raw: Option<&str>| -> Result<Option<NaiveDateTime>, ApiError> {
        match raw.filter(|s| !s.trim().is_empty()) {
            None => Ok(None),
            Some(s) => chrono::DateTime::parse_from_rfc3339(s)
                .map(|dt| Some(dt.naive_utc()))
                .or_else(|_| NaiveDateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S").map(Some))
                .map_err(|_| ApiError::BadRequest("invalid timestamp")),
        }
    };
    let starts = parse_opt_dt(body.starts_at.as_deref())?;
    let ends = parse_opt_dt(body.ends_at.as_deref())?;
    if let (Some(s), Some(e)) = (starts, ends) {
        if e <= s {
            return Err(ApiError::BadRequest("ends_at must be after starts_at"));
        }
    }
    Ok((starts, ends))
}

pub async fn marketing_banners_create(
    pool: &MySqlPool,
    user_id: u64,
    body: BannerInput,
) -> Result<Value, ApiError> {
    let (starts_at, ends_at) = validate_banner_input(&body)?;
    let row = repository::insert_banner(pool, &body, starts_at, ends_at, user_id).await?;

    let id_str = row.id.to_string();
    let presented = present_banner(&row);
    repository::record_audit(
        pool,
        user_id,
        "marketing.banner.created",
        Some("Modules\\Banner\\Models\\Banner"),
        Some(&id_str),
        None,
        Some(&presented),
    )
    .await;

    Ok(json!({ "data": presented }))
}

pub async fn marketing_banners_update(
    pool: &MySqlPool,
    user_id: u64,
    banner_id: u64,
    body: BannerInput,
) -> Result<Value, ApiError> {
    let existing = repository::find_active_banner(pool, banner_id)
        .await?
        .ok_or(ApiError::NotFound)?;

    let (starts_at, ends_at) = validate_banner_input(&body)?;
    let updated =
        repository::update_banner(pool, banner_id, &body, starts_at, ends_at, user_id).await?;

    let id_str = banner_id.to_string();
    let before = present_banner(&existing);
    let after = present_banner(&updated);
    repository::record_audit(
        pool,
        user_id,
        "marketing.banner.updated",
        Some("Modules\\Banner\\Models\\Banner"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    Ok(json!({ "data": after }))
}

pub async fn marketing_banners_delete(
    pool: &MySqlPool,
    user_id: u64,
    banner_id: u64,
) -> Result<Value, ApiError> {
    let existing = repository::find_active_banner(pool, banner_id)
        .await?
        .ok_or(ApiError::NotFound)?;

    repository::soft_delete_banner(pool, banner_id, user_id).await?;

    let id_str = banner_id.to_string();
    let before = present_banner(&existing);
    let after = json!({ "deleted": true });
    repository::record_audit(
        pool,
        user_id,
        "marketing.banner.deleted",
        Some("Modules\\Banner\\Models\\Banner"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    Ok(json!({ "data": { "deleted": true, "id": banner_id } }))
}

fn default_homepage_config() -> Value {
    let sections: Vec<Value> = HOMEPAGE_SECTIONS
        .iter()
        .map(|(key, title, title_bn)| {
            json!({
                "key": key,
                "enabled": true,
                "title": title,
                "title_bn": title_bn,
                "content_ids": Value::Null,
            })
        })
        .collect();
    json!({
        "sections": sections,
        "premium_card": {
            "enabled": true,
            "title": "Go Premium",
            "description": "Unlock exclusive content, ad-free experience and more.",
            "image_url": "",
            "cta": "Upgrade Now",
            "url": "/pricing",
        }
    })
}

async fn read_homepage_config(pool: &MySqlPool) -> Result<Value, ApiError> {
    let raw = repository::fetch_homepage_config_raw(pool).await?;

    let defaults = default_homepage_config();
    let Some(raw_str) = raw else {
        return Ok(defaults);
    };
    let Ok(parsed) = serde_json::from_str::<Value>(&raw_str) else {
        return Ok(defaults);
    };
    let Some(sections) = parsed.get("sections").and_then(Value::as_array) else {
        return Ok(defaults);
    };
    let Some(premium) = parsed.get("premium_card").and_then(Value::as_object) else {
        return Ok(defaults);
    };

    let mut by_key = HashMap::new();
    let mut ordered = Vec::new();
    let valid_keys: HashSet<&str> = HOMEPAGE_SECTIONS.iter().map(|(k, _, _)| *k).collect();
    for s in sections {
        if let Some(k) = s.get("key").and_then(Value::as_str) {
            if valid_keys.contains(k) && !by_key.contains_key(k) {
                ordered.push(k.to_owned());
                by_key.insert(k.to_owned(), s.clone());
            }
        }
    }
    for (k, _, _) in HOMEPAGE_SECTIONS {
        if !by_key.contains_key(k) {
            ordered.push(k.to_owned());
        }
    }

    let normalized_sections: Vec<Value> = ordered
        .into_iter()
        .map(|k| {
            let s = by_key.get(&k).cloned().unwrap_or_else(|| json!({}));
            let content_ids = if k == "latest-movies" {
                s.get("content_ids")
                    .and_then(Value::as_array)
                    .cloned()
                    .map(Value::Array)
                    .unwrap_or(Value::Null)
            } else {
                Value::Null
            };
            json!({
                "key": k,
                "enabled": s.get("enabled").and_then(Value::as_bool).unwrap_or(true),
                "title": s.get("title").and_then(Value::as_str).unwrap_or(""),
                "title_bn": s.get("title_bn").and_then(Value::as_str).unwrap_or(""),
                "content_ids": content_ids,
            })
        })
        .collect();

    let mut merged_premium = defaults["premium_card"]
        .as_object()
        .cloned()
        .unwrap_or_default();
    for (k, v) in premium {
        if merged_premium.contains_key(k) {
            merged_premium.insert(k.clone(), v.clone());
        }
    }

    Ok(json!({
        "sections": normalized_sections,
        "premium_card": Value::Object(merged_premium),
    }))
}

async fn resolve_homepage_movies(pool: &MySqlPool, config: &Value) -> Result<Vec<Value>, ApiError> {
    let mut ids: Vec<String> = config
        .get("sections")
        .and_then(Value::as_array)
        .and_then(|arr| {
            arr.iter()
                .find(|s| s.get("key").and_then(Value::as_str) == Some("latest-movies"))
        })
        .and_then(|s| s.get("content_ids"))
        .and_then(Value::as_array)
        .map(|arr| {
            arr.iter()
                .filter_map(|v| {
                    v.as_str()
                        .map(str::to_owned)
                        .or_else(|| v.as_u64().map(|n| n.to_string()))
                })
                .collect()
        })
        .unwrap_or_default();

    if ids.is_empty() {
        let legacy = repository::fetch_legacy_latest_movies_setting(pool).await?;
        if let Some(Some(raw)) = legacy {
            if let Ok(parsed) = serde_json::from_str::<Vec<Value>>(&raw) {
                ids = parsed
                    .into_iter()
                    .filter_map(|v| {
                        v.as_str()
                            .map(str::to_owned)
                            .or_else(|| v.as_u64().map(|n| n.to_string()))
                    })
                    .collect();
            }
        }
    }

    if ids.is_empty() {
        return Ok(Vec::new());
    }

    let rows = repository::fetch_homepage_movies_by_ids(pool, &ids).await?;
    let by_id: HashMap<String, _> = rows.into_iter().map(|r| (r.id.to_string(), r)).collect();

    let mut out = Vec::new();
    for id in ids {
        if let Some(m) = by_id.get(&id) {
            let poster = m
                .poster_url
                .clone()
                .or_else(|| m.thumbnail_url.clone())
                .or_else(|| m.poster_tv_url.clone());
            out.push(json!({
                "id": m.id.to_string(),
                "name": m.name,
                "name_bn": m.name_bn,
                "title": m.name,
                "type": "movie",
                "slug": m.slug,
                "poster_image": poster,
                "poster_url": m.poster_url,
                "thumbnail_url": m.thumbnail_url,
                "release_date": m.release_date,
                "imdb_rating": m.imdb_rating,
                "access": m.movie_access,
            }));
        }
    }
    Ok(out)
}

pub async fn public_homepage_config(pool: &MySqlPool) -> Result<Value, ApiError> {
    let mut config = read_homepage_config(pool).await?;
    let latest_movies = resolve_homepage_movies(pool, &config).await?;
    if let Some(sections) = config.get_mut("sections").and_then(Value::as_array_mut) {
        for sec in sections {
            let key = sec
                .get("key")
                .and_then(Value::as_str)
                .unwrap_or("")
                .to_owned();
            let enabled = sec.get("enabled").and_then(Value::as_bool).unwrap_or(true);
            let items = if !enabled {
                Vec::new()
            } else if key == "latest-movies" {
                latest_movies.clone()
            } else {
                Vec::new()
            };
            let more_href = match key.as_str() {
                "popular-tvshows" => "/tv-shows",
                "live-now" => "/live-tv",
                _ => "/movies",
            };
            if let Some(obj) = sec.as_object_mut() {
                obj.insert("items".to_owned(), Value::Array(items));
                obj.insert("more_href".to_owned(), json!(more_href));
                obj.insert("ranked".to_owned(), json!(key == "top-10"));
            }
        }
    }
    if let Some(obj) = config.as_object_mut() {
        obj.insert("latest_movies".to_owned(), Value::Array(latest_movies));
    }
    Ok(json!({ "data": config }))
}

pub async fn marketing_homepage_get(pool: &MySqlPool) -> Result<Value, ApiError> {
    let mut config = read_homepage_config(pool).await?;
    let latest_movies = resolve_homepage_movies(pool, &config).await?;
    if let Some(obj) = config.as_object_mut() {
        obj.insert("latest_movies".to_owned(), Value::Array(latest_movies));
    }
    Ok(json!({ "data": config }))
}

pub async fn marketing_homepage_catalog(
    pool: &MySqlPool,
    query: HomepageCatalogQuery,
) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, Some(20), 20);
    let (total, rows) = repository::list_homepage_catalog_paginated(
        pool,
        query.search.as_deref(),
        per_page,
        offset,
    )
    .await?;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|m| {
            let poster = m.poster_url.or(m.thumbnail_url).or(m.poster_tv_url);
            json!({
                "id": m.id.to_string(),
                "name": m.name,
                "name_bn": m.name_bn,
                "poster_image": poster,
                "release_date": m.release_date,
            })
        })
        .collect();
    let last_page = ((total as u64).max(1)).div_ceil(per_page);

    Ok(json!({
        "data": {
            "data": items,
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

pub async fn marketing_homepage_update(
    pool: &MySqlPool,
    user_id: u64,
    body: Value,
) -> Result<Value, ApiError> {
    let sections = body
        .get("sections")
        .and_then(Value::as_array)
        .ok_or(ApiError::BadRequest("sections array is required"))?;
    let valid_keys: HashSet<&str> = HOMEPAGE_SECTIONS.iter().map(|(k, _, _)| *k).collect();
    let seen: HashSet<&str> = sections
        .iter()
        .filter_map(|s| s.get("key").and_then(Value::as_str))
        .filter(|k| valid_keys.contains(*k))
        .collect();
    if sections.len() != HOMEPAGE_SECTIONS.len() || seen.len() != HOMEPAGE_SECTIONS.len() {
        return Err(ApiError::BadRequest(
            "Homepage sections must contain every supported section exactly once.",
        ));
    }
    if body
        .get("premium_card")
        .and_then(Value::as_object)
        .is_none()
    {
        return Err(ApiError::BadRequest("premium_card is required"));
    }

    let mut tx = pool.begin().await?;
    repository::lock_homepage_config_tx(&mut tx).await?;

    let before = read_homepage_config(pool).await?;
    let before_json =
        serde_json::to_string(&before).map_err(|_| ApiError::BadRequest("invalid config"))?;
    let new_json =
        serde_json::to_string(&body).map_err(|_| ApiError::BadRequest("invalid config"))?;

    repository::save_homepage_revision_and_config_tx(
        &mut tx,
        &before_json,
        &new_json,
        "published",
        user_id,
    )
    .await?;
    tx.commit().await?;

    repository::record_audit(
        pool,
        user_id,
        "marketing.homepage.updated",
        Some("homepage"),
        Some("1"),
        Some(&before),
        Some(&body),
    )
    .await;

    Ok(json!({ "data": body }))
}

pub async fn marketing_homepage_revisions(
    pool: &MySqlPool,
    query: PageQuery,
) -> Result<Value, ApiError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 20);
    let (total, rows) =
        repository::list_homepage_revisions_paginated(pool, per_page, offset).await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            json!({
                "id": r.id,
                "change_type": r.change_type,
                "created_at": r.created_at.map(|d| d.and_utc().to_rfc3339()),
                "first_name": r.first_name,
                "last_name": r.last_name,
            })
        })
        .collect();
    let last_page = ((total as u64).max(1)).div_ceil(per_page);

    Ok(json!({
        "data": data,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    }))
}

pub async fn marketing_homepage_rollback(
    pool: &MySqlPool,
    user_id: u64,
    revision: u64,
) -> Result<Value, ApiError> {
    let target_str = repository::find_homepage_revision_config(pool, revision)
        .await?
        .ok_or(ApiError::NotFound)?;
    let target_val: Value = serde_json::from_str(&target_str)
        .map_err(|_| ApiError::Conflict("This saved layout revision is invalid."))?;
    if target_val
        .get("sections")
        .and_then(Value::as_array)
        .is_none()
        || target_val
            .get("premium_card")
            .and_then(Value::as_object)
            .is_none()
    {
        return Err(ApiError::Conflict("This saved layout revision is invalid."));
    }

    let mut tx = pool.begin().await?;
    repository::lock_homepage_config_tx(&mut tx).await?;
    let current = read_homepage_config(pool).await?;
    let current_json =
        serde_json::to_string(&current).map_err(|_| ApiError::BadRequest("invalid config"))?;

    repository::save_homepage_revision_and_config_tx(
        &mut tx,
        &current_json,
        &target_str,
        "before_rollback",
        user_id,
    )
    .await?;
    tx.commit().await?;

    let before = json!({ "revision_id": revision, "config": current });
    let after = json!({ "revision_id": revision, "config": target_val });
    repository::record_audit(
        pool,
        user_id,
        "marketing.homepage.rolled_back",
        Some("homepage"),
        Some("1"),
        Some(&before),
        Some(&after),
    )
    .await;

    Ok(json!({ "data": target_val, "previous": current }))
}

fn laravel_root() -> Option<PathBuf> {
    let candidates = [
        std::env::var_os("LARAVEL_APP_ROOT").map(PathBuf::from),
        Some(PathBuf::from("../api")),
        Some(PathBuf::from("apps/api")),
    ];
    candidates.into_iter().flatten().find(|root| root.is_dir())
}

fn read_short_drama_status(root: &FsPath) -> (bool, bool, bool) {
    let statuses_path = root.join("modules_statuses.json");
    let registered = std::fs::read_to_string(statuses_path)
        .ok()
        .and_then(|raw| serde_json::from_str::<Value>(&raw).ok())
        .and_then(|v| v.get("ShortDrama").cloned())
        .is_some_and(|v| match v {
            Value::Bool(b) => b,
            Value::Number(n) => n.as_i64().is_some_and(|i| i != 0),
            Value::String(s) => !s.is_empty() && s != "0",
            _ => false,
        });
    let module_dir = root.join("Modules/ShortDrama");
    let has_files = module_dir.is_dir() && module_dir.join("module.json").is_file();
    (registered && has_files, registered, has_files)
}

pub fn short_drama_installer_status() -> Result<Value, ApiError> {
    let root = laravel_root().ok_or(ApiError::BadRequest("Laravel root not found"))?;
    let (installed, registered, module_dir_exists) = read_short_drama_status(&root);
    Ok(json!({
        "installed": installed,
        "registered": registered,
        "module_dir_exists": module_dir_exists,
    }))
}

pub fn short_drama_installer_uninstall(body: UninstallBody) -> Result<Value, ApiError> {
    if body.confirm.as_deref() != Some("REMOVE_SHORT_DRAMA") {
        return Err(ApiError::BadRequest(
            "Pass confirm=REMOVE_SHORT_DRAMA in the request body to proceed.",
        ));
    }
    let root = laravel_root().ok_or(ApiError::BadRequest("Laravel root not found"))?;
    let statuses_path = root.join("modules_statuses.json");
    if let Ok(raw) = std::fs::read_to_string(&statuses_path) {
        if let Ok(mut map) = serde_json::from_str::<Map<String, Value>>(&raw) {
            map.insert("ShortDrama".to_owned(), Value::Bool(false));
            if let Ok(updated) = serde_json::to_string_pretty(&map) {
                let _ = std::fs::write(&statuses_path, updated);
            }
        }
    }
    Ok(json!({ "success": true, "message": "ShortDrama add-on deregistered." }))
}
