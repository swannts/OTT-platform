use std::{
    collections::{HashMap, HashSet},
    path::{Path as FsPath, PathBuf},
};

use axum::{
    body::Body,
    extract::{Multipart, Path, Query, State},
    http::{header, HeaderMap, StatusCode},
    response::{Html, IntoResponse, Redirect, Response},
    routing::{delete, get, post, put},
    Json, Router,
};
use base64::Engine;
use chrono::{NaiveDate, NaiveDateTime, Utc};
use rand::{distributions::Alphanumeric, Rng};
use serde::Deserialize;
use serde_json::{json, Map, Value};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, MySql, MySqlPool, QueryBuilder};

use crate::{
    shared::{
        authenticate, has_permission, ok_response, pagination_bounds, require_admin_permission,
        storage_url, AuthUser,
    },
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/homepage-config", get(public_homepage_config))
        .route("/api/v3/cast-details", get(cast_details_v3))
        .route("/api/marketing/click/{token}", get(track_click))
        .route("/api/marketing/open/{token}", get(track_open))
        .route(
            "/api/marketing/unsubscribe/{token}",
            get(unsubscribe_prompt).post(unsubscribe),
        )
        .route(
            "/api/me/marketing-consents",
            get(marketing_consents_show).put(marketing_consents_update),
        )
        .route("/api/admin/audit-logs", get(audit_logs_index))
        .route("/api/admin/audit-logs/export", get(audit_logs_export))
        .route("/api/admin/analytics/overview", get(analytics_overview))
        .route("/api/admin/analytics/realtime", get(analytics_realtime))
        .route("/api/admin/analytics/export", get(analytics_export))
        .route(
            "/api/admin/analytics/reports",
            get(analytics_reports_index).post(analytics_reports_schedule),
        )
        .route(
            "/api/admin/analytics/reports/{report}",
            get(analytics_report_show),
        )
        .route("/api/admin/marketing/overview", get(marketing_overview))
        .route("/api/admin/marketing/dashboard", get(marketing_dashboard))
        .route(
            "/api/admin/marketing/campaigns",
            get(marketing_campaigns_index).post(marketing_campaigns_create),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}",
            put(marketing_campaigns_update),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/submit",
            post(marketing_campaigns_submit),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/approve",
            post(marketing_campaigns_approve),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/reject",
            post(marketing_campaigns_reject),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/schedule",
            post(marketing_campaigns_schedule),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/pause",
            post(marketing_campaigns_pause),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/analytics",
            get(marketing_campaigns_analytics),
        )
        .route("/api/admin/marketing/segments", get(marketing_segments))
        .route(
            "/api/admin/marketing/banners",
            get(marketing_banners_index).post(marketing_banners_create),
        )
        .route(
            "/api/admin/marketing/banners/content-types",
            get(marketing_banner_content_types),
        )
        .route(
            "/api/admin/marketing/banners/artwork",
            post(marketing_banner_artwork),
        )
        .route(
            "/api/admin/marketing/banners/{banner}",
            put(marketing_banners_update).delete(marketing_banners_delete),
        )
        .route(
            "/api/admin/marketing/homepage",
            get(marketing_homepage_get).put(marketing_homepage_update),
        )
        .route(
            "/api/admin/marketing/homepage/catalog",
            get(marketing_homepage_catalog),
        )
        .route(
            "/api/admin/marketing/homepage/revisions",
            get(marketing_homepage_revisions),
        )
        .route(
            "/api/admin/marketing/homepage/revisions/{revision}/rollback",
            post(marketing_homepage_rollback),
        )
        .route(
            "/api/admin/short-drama/installer/status",
            get(short_drama_installer_status),
        )
        .route(
            "/api/admin/short-drama/installer/install",
            post(short_drama_installer_install),
        )
        .route(
            "/api/admin/short-drama/installer/uninstall",
            delete(short_drama_installer_uninstall),
        )
}

// ---------------------------------------------------------------------------
// Audit Logging Helper
// ---------------------------------------------------------------------------

async fn record_audit(
    pool: &MySqlPool,
    actor: &AuthUser,
    action: &str,
    resource_type: Option<&str>,
    resource_id: Option<&str>,
    before: Option<&Value>,
    after: Option<&Value>,
) {
    let before_str = before.and_then(|v| serde_json::to_string(v).ok());
    let after_str = after.and_then(|v| serde_json::to_string(v).ok());
    let _ = sqlx::query(
        "INSERT INTO admin_audit_logs \
         (actor_id, action, resource_type, resource_id, before_values, after_values, outcome, created_at) \
         VALUES (?, ?, ?, ?, ?, ?, 'success', UTC_TIMESTAMP())",
    )
    .bind(actor.id)
    .bind(action)
    .bind(resource_type)
    .bind(resource_id)
    .bind(before_str)
    .bind(after_str)
    .execute(pool)
    .await;
}

// ---------------------------------------------------------------------------
// Cast Details V3
// ---------------------------------------------------------------------------

#[derive(Default, Deserialize)]
struct CastDetailsQuery {
    id: Option<u64>,
    r#type: Option<String>,
}

#[derive(FromRow)]
struct CastCrewDetailRow {
    name: Option<String>,
    r#type: Option<String>,
    bio: Option<String>,
    place_of_birth: Option<String>,
    dob: Option<String>,
    file_url: Option<String>,
}

async fn cast_details_v3(
    State(state): State<AppState>,
    Query(query): Query<CastDetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let castcrew_id = query.id.ok_or(ApiError::NotFound)?;
    let cast_type = query
        .r#type
        .as_deref()
        .filter(|s| !s.trim().is_empty())
        .ok_or(ApiError::NotFound)?;

    let row: CastCrewDetailRow = sqlx::query_as(
        "SELECT name, type, bio, place_of_birth, DATE_FORMAT(dob, '%Y-%m-%d') AS dob, file_url \
         FROM cast_crew WHERE id = ? AND type = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(castcrew_id)
    .bind(cast_type)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    let movie_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM entertainments e \
         WHERE e.type = 'movie' AND e.status = 1 AND e.deleted_at IS NULL \
         AND (e.release_date IS NULL OR DATE(e.release_date) <= CURRENT_DATE()) \
         AND EXISTS (SELECT 1 FROM entertainment_talent_mapping m \
                     WHERE m.entertainment_id = e.id AND m.talent_id = ? AND m.deleted_at IS NULL)",
    )
    .bind(castcrew_id)
    .fetch_one(&state.pool)
    .await?;

    let tvshow_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM entertainments e \
         WHERE e.type = 'tvshow' AND e.status = 1 AND e.deleted_at IS NULL \
         AND (e.release_date IS NULL OR DATE(e.release_date) <= CURRENT_DATE()) \
         AND EXISTS (SELECT 1 FROM entertainment_talent_mapping m \
                     WHERE m.entertainment_id = e.id AND m.talent_id = ? AND m.deleted_at IS NULL) \
         AND EXISTS (SELECT 1 FROM seasons s \
                     WHERE s.entertainment_id = e.id AND s.status = 1 AND s.deleted_at IS NULL \
                     AND EXISTS (SELECT 1 FROM episodes ep \
                                 WHERE ep.season_id = s.id AND ep.status = 1 AND ep.deleted_at IS NULL))",
    )
    .bind(castcrew_id)
    .fetch_one(&state.pool)
    .await?;

    let avg_rating: Option<f64> = sqlx::query_scalar(
        "SELECT AVG(r.rating) FROM reviews r \
         JOIN entertainments e ON e.id = r.entertainment_id \
         WHERE r.deleted_at IS NULL AND e.status = 1 AND e.deleted_at IS NULL \
         AND (e.release_date IS NULL OR DATE(e.release_date) <= CURRENT_DATE()) \
         AND EXISTS (SELECT 1 FROM entertainment_talent_mapping m \
                     WHERE m.entertainment_id = e.id AND m.talent_id = ? AND m.deleted_at IS NULL)",
    )
    .bind(castcrew_id)
    .fetch_optional(&state.pool)
    .await?
    .flatten();

    let top_genre: Option<String> = sqlx::query_scalar(
        "SELECT g.name FROM genres g \
         JOIN entertainment_gener_mapping gm ON gm.genre_id = g.id \
         JOIN entertainments e ON e.id = gm.entertainment_id \
         WHERE e.status = 1 AND e.deleted_at IS NULL AND g.deleted_at IS NULL AND gm.deleted_at IS NULL \
         AND (e.release_date IS NULL OR DATE(e.release_date) <= CURRENT_DATE()) \
         AND EXISTS (SELECT 1 FROM entertainment_talent_mapping m \
                     WHERE m.entertainment_id = e.id AND m.talent_id = ? AND m.deleted_at IS NULL) \
         GROUP BY g.id, g.name ORDER BY COUNT(*) DESC LIMIT 1",
    )
    .bind(castcrew_id)
    .fetch_optional(&state.pool)
    .await?;

    let rounded_rating = avg_rating.map(|r| (r * 10.0).round() / 10.0).unwrap_or(0.0);
    let profile_image = storage_url(row.file_url.as_deref(), "image", "castcrew");

    Ok(ok_response(
        "",
        json!({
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
        }),
    ))
}

// ---------------------------------------------------------------------------
// Marketing Tracking & Consents
// ---------------------------------------------------------------------------

fn validate_hex_token(token: &str) -> Result<String, ApiError> {
    if token.len() != 64 || !token.chars().all(|c| c.is_ascii_hexdigit()) {
        return Err(ApiError::NotFound);
    }
    Ok(hex::encode(Sha256::digest(token.as_bytes())))
}

#[derive(FromRow)]
struct TrackClickRow {
    id: u64,
    variant: String,
    destination_url: Option<String>,
    variant_b: Option<String>,
}

async fn track_click(
    State(state): State<AppState>,
    Path(token): Path<String>,
) -> Result<Redirect, ApiError> {
    let token_hash = validate_hex_token(&token)?;
    let row: TrackClickRow = sqlx::query_as(
        "SELECT d.id, d.variant, c.destination_url, CAST(c.variant_b AS CHAR) AS variant_b \
         FROM marketing_campaign_deliveries d \
         JOIN marketing_campaigns c ON c.id = d.campaign_id \
         WHERE d.tracking_token_hash = ? AND d.status = 'sent' AND c.status = 'published' \
         AND (c.expires_at IS NULL OR c.expires_at > NOW()) LIMIT 1",
    )
    .bind(&token_hash)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    sqlx::query(
        "UPDATE marketing_campaign_deliveries SET clicked_at = COALESCE(clicked_at, NOW()) WHERE id = ?",
    )
    .bind(row.id)
    .execute(&state.pool)
    .await?;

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
    Ok(Redirect::temporary(&dest))
}

async fn track_open(
    State(state): State<AppState>,
    Path(token): Path<String>,
) -> Result<Response, ApiError> {
    let token_hash = validate_hex_token(&token)?;
    let _ = sqlx::query(
        "UPDATE marketing_campaign_deliveries d \
         JOIN marketing_campaigns c ON c.id = d.campaign_id \
         SET d.opened_at = COALESCE(d.opened_at, NOW()) \
         WHERE d.tracking_token_hash = ? AND d.status = 'sent' AND c.status = 'published' \
         AND (c.expires_at IS NULL OR c.expires_at > NOW())",
    )
    .bind(&token_hash)
    .execute(&state.pool)
    .await;

    let gif = base64::engine::general_purpose::STANDARD
        .decode("R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=")
        .unwrap_or_default();
    Ok((
        [
            (header::CONTENT_TYPE, "image/gif"),
            (
                header::CACHE_CONTROL,
                "no-store, no-cache, must-revalidate, max-age=0",
            ),
        ],
        gif,
    )
        .into_response())
}

async fn unsubscribe_prompt(
    State(state): State<AppState>,
    Path(token): Path<String>,
) -> Result<Html<String>, ApiError> {
    let token_hash = validate_hex_token(&token)?;
    let exists: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_campaign_deliveries \
         WHERE channel = 'email' AND unsubscribe_token_hash = ?",
    )
    .bind(&token_hash)
    .fetch_one(&state.pool)
    .await?;
    if exists == 0 {
        return Err(ApiError::NotFound);
    }

    let action = format!("/api/marketing/unsubscribe/{token}");
    Ok(Html(format!(
        "<!doctype html><html><head><meta charset=\"utf-8\"><title>Email preferences</title></head>\
         <body><main><h1>Email preferences</h1><p>Confirm that you want to stop marketing email.</p>\
         <form method=\"post\" action=\"{action}\"><button type=\"submit\">Unsubscribe</button></form>\
         </main></body></html>"
    )))
}

#[derive(FromRow)]
struct UnsubscribeDeliveryRow {
    id: u64,
    user_id: u64,
}

async fn unsubscribe(
    State(state): State<AppState>,
    Path(token): Path<String>,
) -> Result<Html<String>, ApiError> {
    let token_hash = validate_hex_token(&token)?;
    let mut tx = state.pool.begin().await?;
    let delivery: UnsubscribeDeliveryRow = sqlx::query_as(
        "SELECT id, user_id FROM marketing_campaign_deliveries \
         WHERE channel = 'email' AND unsubscribe_token_hash = ? LIMIT 1 FOR UPDATE",
    )
    .bind(&token_hash)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    sqlx::query(
        "UPDATE marketing_consents \
         SET consented = 0, consented_at = NULL, source = 'unsubscribe_link', updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND channel = 'email'",
    )
    .bind(delivery.user_id)
    .execute(&mut *tx)
    .await?;

    sqlx::query(
        "UPDATE marketing_campaign_deliveries SET unsubscribe_token_hash = NULL WHERE id = ?",
    )
    .bind(delivery.id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok(Html(
        "<!doctype html><html><head><meta charset=\"utf-8\"><title>Email preferences</title></head>\
         <body><main><h1>Email preferences updated</h1><p>You have been unsubscribed from marketing email.</p>\
         </main></body></html>"
            .to_owned(),
    ))
}

#[derive(FromRow)]
struct ConsentRow {
    channel: String,
    consented: i8,
    consented_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

async fn marketing_consents_show(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let rows: Vec<ConsentRow> = sqlx::query_as(
        "SELECT channel, consented, consented_at, updated_at \
         FROM marketing_consents WHERE user_id = ?",
    )
    .bind(user.id)
    .fetch_all(&state.pool)
    .await?;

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
    Ok(Json(json!({ "data": data })))
}

#[derive(Deserialize)]
struct ConsentUpdateBody {
    channel: String,
    consented: bool,
}

async fn marketing_consents_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<ConsentUpdateBody>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    if !matches!(body.channel.as_str(), "email" | "push") {
        return Err(ApiError::BadRequest("channel must be email or push"));
    }

    let mut tx = state.pool.begin().await?;
    sqlx::query(
        "INSERT INTO marketing_consents (user_id, channel, consented, consented_at, source, created_at, updated_at) \
         VALUES (?, ?, ?, IF(? = 1, UTC_TIMESTAMP(), NULL), 'account', UTC_TIMESTAMP(), UTC_TIMESTAMP()) \
         ON DUPLICATE KEY UPDATE consented = VALUES(consented), consented_at = VALUES(consented_at), \
         source = 'account', updated_at = UTC_TIMESTAMP()",
    )
    .bind(user.id)
    .bind(&body.channel)
    .bind(i8::from(body.consented))
    .bind(i8::from(body.consented))
    .execute(&mut *tx)
    .await?;

    let updated: ConsentRow = sqlx::query_as(
        "SELECT channel, consented, consented_at, updated_at \
         FROM marketing_consents WHERE user_id = ? AND channel = ? LIMIT 1",
    )
    .bind(user.id)
    .bind(&body.channel)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok(Json(json!({
        "data": {
            "channel": updated.channel,
            "consented": updated.consented != 0,
            "consented_at": updated.consented_at.map(|d| d.and_utc().to_rfc3339()),
        }
    })))
}

// ---------------------------------------------------------------------------
// Admin Audit Logs
// ---------------------------------------------------------------------------

#[derive(Default, Deserialize)]
struct AuditQuery {
    actor_id: Option<u64>,
    action: Option<String>,
    resource_type: Option<String>,
    resource_id: Option<String>,
    outcome: Option<String>,
    from: Option<String>,
    to: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct AuditLogRow {
    id: u64,
    actor_id: Option<u64>,
    actor_first_name: Option<String>,
    actor_last_name: Option<String>,
    actor_email: Option<String>,
    action: String,
    resource_type: Option<String>,
    resource_id: Option<String>,
    request_id: Option<String>,
    before_values: Option<String>,
    after_values: Option<String>,
    outcome: String,
    created_at: Option<NaiveDateTime>,
}

fn push_audit_filters(builder: &mut QueryBuilder<'_, MySql>, query: &AuditQuery) {
    if let Some(actor_id) = query.actor_id {
        builder.push(" AND l.actor_id = ").push_bind(actor_id);
    }
    if let Some(action) = query.action.as_deref().filter(|s| !s.is_empty()) {
        builder
            .push(" AND l.action = ")
            .push_bind(action.to_owned());
    }
    if let Some(rt) = query.resource_type.as_deref().filter(|s| !s.is_empty()) {
        builder
            .push(" AND l.resource_type = ")
            .push_bind(rt.to_owned());
    }
    if let Some(rid) = query.resource_id.as_deref().filter(|s| !s.is_empty()) {
        builder
            .push(" AND l.resource_id = ")
            .push_bind(rid.to_owned());
    }
    if let Some(outcome) = query.outcome.as_deref().filter(|s| !s.is_empty()) {
        builder
            .push(" AND l.outcome = ")
            .push_bind(outcome.to_owned());
    }
    if let Some(from) = query.from.as_deref().filter(|s| !s.is_empty()) {
        builder
            .push(" AND DATE(l.created_at) >= ")
            .push_bind(from.to_owned());
    }
    if let Some(to) = query.to.as_deref().filter(|s| !s.is_empty()) {
        builder
            .push(" AND DATE(l.created_at) <= ")
            .push_bind(to.to_owned());
    }
}

async fn audit_logs_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AuditQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("audit.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let mut count_qb =
        QueryBuilder::<MySql>::new("SELECT COUNT(*) FROM admin_audit_logs l WHERE 1=1");
    push_audit_filters(&mut count_qb, &query);
    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;

    let mut list_qb = QueryBuilder::<MySql>::new(
        "SELECT l.id, l.actor_id, u.first_name AS actor_first_name, u.last_name AS actor_last_name, \
         u.email AS actor_email, l.action, l.resource_type, l.resource_id, l.request_id, \
         CAST(l.before_values AS CHAR) AS before_values, CAST(l.after_values AS CHAR) AS after_values, \
         l.outcome, l.created_at \
         FROM admin_audit_logs l LEFT JOIN users u ON u.id = l.actor_id WHERE 1=1",
    );
    push_audit_filters(&mut list_qb, &query);
    list_qb
        .push(" ORDER BY l.created_at DESC, l.id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<AuditLogRow> = list_qb.build_query_as().fetch_all(&state.pool).await?;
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
    Ok(Json(json!({
        "data": data,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    })))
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

async fn audit_logs_export(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AuditQuery>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("audit.export")).await?;

    let mut list_qb = QueryBuilder::<MySql>::new(
        "SELECT l.id, l.actor_id, NULL AS actor_first_name, NULL AS actor_last_name, NULL AS actor_email, \
         l.action, l.resource_type, l.resource_id, l.request_id, \
         CAST(l.before_values AS CHAR) AS before_values, CAST(l.after_values AS CHAR) AS after_values, \
         l.outcome, l.created_at \
         FROM admin_audit_logs l WHERE 1=1",
    );
    push_audit_filters(&mut list_qb, &query);
    list_qb.push(" ORDER BY l.id ASC LIMIT 5000");

    let rows: Vec<AuditLogRow> = list_qb.build_query_as().fetch_all(&state.pool).await?;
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
    Ok((
        [
            (header::CONTENT_TYPE, "text/csv; charset=UTF-8".to_owned()),
            (
                header::CONTENT_DISPOSITION,
                format!("attachment; filename=\"{filename}\""),
            ),
        ],
        Body::from(csv),
    )
        .into_response())
}

// ---------------------------------------------------------------------------
// Admin Analytics
// ---------------------------------------------------------------------------

const ANALYTICS_GROUP_PERMISSIONS: [(&str, &str); 5] = [
    ("audience", "analytics.audience.view"),
    ("subscriptions", "analytics.subscriptions.view"),
    ("content", "analytics.content.view"),
    ("revenue", "analytics.revenue.view"),
    ("playback", "analytics.playback.view"),
];

fn group_permission(group: &str) -> Option<&'static str> {
    ANALYTICS_GROUP_PERMISSIONS
        .iter()
        .find(|(g, _)| *g == group)
        .map(|(_, p)| *p)
}

#[derive(Default, Deserialize)]
struct AnalyticsQuery {
    from: Option<String>,
    to: Option<String>,
    content_type: Option<String>,
    content_id: Option<String>,
    platform: Option<String>,
    group: Option<String>,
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
            let new_accounts: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM users WHERE user_type = 'user' AND deleted_at IS NULL \
                 AND created_at BETWEEN ? AND ?",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_one(pool)
            .await?;
            let new_subscribers: i64 = sqlx::query_scalar(
                "SELECT COUNT(DISTINCT s.user_id) FROM subscriptions s \
                 JOIN users u ON u.id = s.user_id AND u.user_type = 'user' \
                 WHERE s.deleted_at IS NULL AND s.is_trial = 0 AND s.start_date BETWEEN ? AND ?",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_one(pool)
            .await?;
            let active_accounts: i64 = sqlx::query_scalar(
                "SELECT COUNT(DISTINCT user_id) FROM entertainment_views \
                 WHERE user_id IS NOT NULL AND created_at BETWEEN ? AND ?",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_one(pool)
            .await
            .unwrap_or(0);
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
            let acquired: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM subscriptions s \
                 JOIN users u ON u.id = s.user_id AND u.user_type = 'user' \
                 WHERE s.deleted_at IS NULL AND s.start_date BETWEEN ? AND ?",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_one(pool)
            .await?;
            let active: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM subscriptions s \
                 JOIN users u ON u.id = s.user_id AND u.user_type = 'user' \
                 WHERE s.deleted_at IS NULL AND s.status = 'active' \
                 AND (s.end_date IS NULL OR s.end_date >= NOW())",
            )
            .fetch_one(pool)
            .await?;
            let churned: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM subscriptions s \
                 JOIN users u ON u.id = s.user_id AND u.user_type = 'user' \
                 WHERE s.deleted_at IS NULL AND s.is_trial = 0 \
                 AND s.status IN ('expired', 'cancelled', 'canceled') \
                 AND s.end_date BETWEEN ? AND ?",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_one(pool)
            .await?;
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
            #[derive(FromRow)]
            struct PopularRow {
                id: u64,
                name: Option<String>,
                r#type: Option<String>,
                view_count: i64,
            }
            let popular: Vec<PopularRow> = sqlx::query_as(
                "SELECT e.id, e.name, e.type, COUNT(*) AS view_count \
                 FROM entertainment_views v \
                 JOIN entertainments e ON e.id = v.entertainment_id \
                 WHERE v.deleted_at IS NULL AND e.deleted_at IS NULL \
                 AND v.created_at BETWEEN ? AND ? \
                 GROUP BY e.id, e.name, e.type ORDER BY view_count DESC LIMIT 10",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_all(pool)
            .await
            .unwrap_or_default();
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
            let paid_count: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM subscriptions_transactions t \
                 JOIN users u ON u.id = t.user_id AND u.user_type = 'user' \
                 WHERE t.deleted_at IS NULL AND t.payment_status = 'paid' \
                 AND t.created_at BETWEEN ? AND ?",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_one(pool)
            .await
            .unwrap_or(0);
            Ok(json!({
                "payment_series": [],
                "paid_payment_count": paid_count,
            }))
        }
        "playback" => {
            let startup_failures: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM playback_diagnostic_events \
                 WHERE event_code IN ('playback.startup_failed', 'playback.client_error.manifest_error', 'playback.client_error.license_error') \
                 AND occurred_at BETWEEN ? AND ?",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_one(pool)
            .await
            .unwrap_or(0);
            let rebuffer_events: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM playback_diagnostic_events \
                 WHERE event_code = 'playback.rebuffered' AND occurred_at BETWEEN ? AND ?",
            )
            .bind(&from_dt)
            .bind(&to_dt)
            .fetch_one(pool)
            .await
            .unwrap_or(0);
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

async fn analytics_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AnalyticsQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    let mut allowed_groups = Vec::new();
    for (group, perm) in ANALYTICS_GROUP_PERMISSIONS {
        if has_permission(&state.pool, user.id, perm).await? {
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
        let group_val = compute_analytics_group(&state.pool, group, from, to).await?;
        data.insert(group.to_owned(), group_val);
    }

    Ok(Json(json!({ "data": Value::Object(data) })))
}

async fn analytics_realtime(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    let can_audience = has_permission(&state.pool, user.id, "analytics.audience.view").await?;
    let can_playback = has_permission(&state.pool, user.id, "analytics.playback.view").await?;
    if !can_audience && !can_playback {
        return Err(ApiError::Forbidden);
    }

    let active_viewers: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM playback_sessions ps \
         JOIN users u ON u.id = ps.user_id AND u.user_type = 'user' \
         WHERE ps.ended_at IS NULL AND ps.expires_at > NOW() \
         AND ps.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    let active_visitors: i64 = sqlx::query_scalar(
        "SELECT COUNT(DISTINCT visitor_id) FROM visitor_analytics_events \
         WHERE event_name = 'page_view' AND occurred_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    Ok(Json(json!({
        "data": {
            "active_viewers": active_viewers,
            "active_visitor_sessions": active_visitors,
            "measured_at": Utc::now().to_rfc3339(),
            "viewer_window_seconds": 120,
            "visitor_window_seconds": 300,
            "alerts": [],
        }
    })))
}

async fn analytics_export(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AnalyticsQuery>,
) -> Result<Response, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("analytics.export")).await?;
    let group = query
        .group
        .as_deref()
        .ok_or(ApiError::BadRequest("group is required"))?;
    let perm = group_permission(group).ok_or(ApiError::BadRequest("invalid analytics group"))?;
    if !has_permission(&state.pool, user.id, perm).await? {
        return Err(ApiError::Forbidden);
    }
    let (from, to) = parse_date_range(query.from.as_deref(), query.to.as_deref())?;
    let metrics = compute_analytics_group(&state.pool, group, from, to).await?;
    let meta = json!({ "group": group, "from": from.to_string(), "to": to.to_string() });
    record_audit(
        &state.pool,
        &user,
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
    Ok((
        [
            (header::CONTENT_TYPE, "text/csv; charset=UTF-8".to_owned()),
            (
                header::CONTENT_DISPOSITION,
                format!("attachment; filename=\"{filename}\""),
            ),
        ],
        Body::from(csv),
    )
        .into_response())
}

#[derive(FromRow)]
struct ReportRunRow {
    id: u64,
    metric_group: String,
    date_from: Option<NaiveDate>,
    date_to: Option<NaiveDate>,
    scheduled_at: Option<NaiveDateTime>,
    status: String,
    error_code: Option<String>,
    generated_at: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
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

#[derive(Default, Deserialize)]
struct PageQuery {
    page: Option<u64>,
    per_page: Option<u64>,
}

async fn analytics_reports_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("analytics.export")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let total: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM analytics_report_runs WHERE requested_by = ?")
            .bind(user.id)
            .fetch_one(&state.pool)
            .await?;

    let rows: Vec<ReportRunRow> = sqlx::query_as(
        "SELECT id, metric_group, date_from, date_to, scheduled_at, status, error_code, generated_at, created_at \
         FROM analytics_report_runs WHERE requested_by = ? ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(user.id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let data: Vec<Value> = rows.iter().map(present_report_run).collect();
    let last_page = ((total as u64).max(1)).div_ceil(per_page);
    Ok(Json(json!({
        "data": data,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    })))
}

#[derive(Deserialize)]
struct ScheduleReportBody {
    group: String,
    from: String,
    to: String,
    scheduled_at: String,
}

async fn analytics_reports_schedule(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<ScheduleReportBody>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = require_admin_permission(&state, &headers, Some("analytics.export")).await?;
    let perm =
        group_permission(&body.group).ok_or(ApiError::BadRequest("invalid analytics group"))?;
    if !has_permission(&state.pool, user.id, perm).await? {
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

    let res = sqlx::query(
        "INSERT INTO analytics_report_runs \
         (requested_by, metric_group, date_from, date_to, scheduled_at, status, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, 'queued', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user.id)
    .bind(&body.group)
    .bind(from.to_string())
    .bind(to.to_string())
    .bind(sched)
    .execute(&state.pool)
    .await?;

    let id = res.last_insert_id();
    let item: ReportRunRow = sqlx::query_as(
        "SELECT id, metric_group, date_from, date_to, scheduled_at, status, error_code, generated_at, created_at \
         FROM analytics_report_runs WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_one(&state.pool)
    .await?;

    let id_str = id.to_string();
    let after = json!({ "group": body.group, "scheduled_at": body.scheduled_at });
    record_audit(
        &state.pool,
        &user,
        "analytics.report.scheduled",
        Some("analytics_report"),
        Some(&id_str),
        None,
        Some(&after),
    )
    .await;

    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": present_report_run(&item) })),
    ))
}

async fn analytics_report_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(report): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("analytics.export")).await?;
    let item: ReportRunRow = sqlx::query_as(
        "SELECT id, metric_group, date_from, date_to, scheduled_at, status, error_code, generated_at, created_at \
         FROM analytics_report_runs WHERE id = ? AND requested_by = ? LIMIT 1",
    )
    .bind(report)
    .bind(user.id)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    let perm = group_permission(&item.metric_group).ok_or(ApiError::Forbidden)?;
    if !has_permission(&state.pool, user.id, perm).await? {
        return Err(ApiError::Forbidden);
    }

    Ok(Json(json!({ "data": present_report_run(&item) })))
}

// ---------------------------------------------------------------------------
// Admin Marketing: Overview, Dashboard, Campaigns, Segments
// ---------------------------------------------------------------------------

async fn marketing_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    let banners: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM banners WHERE deleted_at IS NULL")
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);
    let templates: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM notification_templates")
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);
    Ok(Json(json!({
        "data": {
            "banners": banners,
            "notification_templates": templates,
        }
    })))
}

async fn marketing_dashboard(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    let campaigns: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM marketing_campaigns")
        .fetch_one(&state.pool)
        .await?;
    let scheduled: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status = 'scheduled'")
            .fetch_one(&state.pool)
            .await?;
    let active: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status = 'published'")
            .fetch_one(&state.pool)
            .await?;
    let expired: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status = 'expired'")
            .fetch_one(&state.pool)
            .await?;
    let banners: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM banners WHERE deleted_at IS NULL")
        .fetch_one(&state.pool)
        .await?;
    let email_consents: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_consents WHERE channel = 'email' AND consented = 1",
    )
    .fetch_one(&state.pool)
    .await?;
    let push_consents: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_consents WHERE channel = 'push' AND consented = 1",
    )
    .fetch_one(&state.pool)
    .await?;

    Ok(Json(json!({
        "data": {
            "campaigns": campaigns,
            "scheduled": scheduled,
            "active": active,
            "expired": expired,
            "banners": banners,
            "email_consents": email_consents,
            "push_consents": push_consents,
        }
    })))
}

#[derive(Default, Deserialize)]
struct CampaignsQuery {
    status: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct CampaignFullRow {
    id: u64,
    name: String,
    slug: Option<String>,
    kind: String,
    channel: Option<String>,
    status: String,
    audience_segment: String,
    subject: Option<String>,
    body: String,
    call_to_action: Option<String>,
    destination_url: Option<String>,
    coupon_id: Option<u64>,
    featured_content: Option<String>,
    landing_page: Option<String>,
    variant_b: Option<String>,
    variant_b_percent: u8,
    scheduled_at: Option<NaiveDateTime>,
    expires_at: Option<NaiveDateTime>,
    created_by: u64,
    approved_by: Option<u64>,
    approved_at: Option<NaiveDateTime>,
    published_at: Option<NaiveDateTime>,
    deactivated_at: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
    recipients_count: i64,
    sent_count: i64,
    failed_count: i64,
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

const CAMPAIGN_SELECT: &str =
    "SELECT c.id, c.name, c.slug, c.kind, c.channel, c.status, c.audience_segment, c.subject, \
     c.body, c.call_to_action, c.destination_url, c.coupon_id, \
     CAST(c.featured_content AS CHAR) AS featured_content, \
     CAST(c.landing_page AS CHAR) AS landing_page, \
     CAST(c.variant_b AS CHAR) AS variant_b, \
     c.variant_b_percent, c.scheduled_at, c.expires_at, c.created_by, c.approved_by, \
     c.approved_at, c.published_at, c.deactivated_at, c.created_at, c.updated_at, \
     (SELECT COUNT(*) FROM marketing_campaign_deliveries d WHERE d.campaign_id = c.id) AS recipients_count, \
     (SELECT COUNT(*) FROM marketing_campaign_deliveries d WHERE d.campaign_id = c.id AND d.status = 'sent') AS sent_count, \
     (SELECT COUNT(*) FROM marketing_campaign_deliveries d WHERE d.campaign_id = c.id AND d.status = 'failed') AS failed_count \
     FROM marketing_campaigns c";

async fn fetch_campaign(pool: &MySqlPool, id: u64) -> Result<CampaignFullRow, ApiError> {
    let sql = format!("{CAMPAIGN_SELECT} WHERE c.id = ? LIMIT 1");
    sqlx::query_as(&sql)
        .bind(id)
        .fetch_optional(pool)
        .await?
        .ok_or(ApiError::NotFound)
}

async fn marketing_campaigns_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<CampaignsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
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

    let mut count_qb =
        QueryBuilder::<MySql>::new("SELECT COUNT(*) FROM marketing_campaigns WHERE 1=1");
    if let Some(status) = query.status.as_deref().filter(|s| !s.is_empty()) {
        count_qb.push(" AND status = ").push_bind(status.to_owned());
    }
    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;

    let mut list_qb = QueryBuilder::<MySql>::new(CAMPAIGN_SELECT);
    list_qb.push(" WHERE 1=1");
    if let Some(status) = query.status.as_deref().filter(|s| !s.is_empty()) {
        list_qb
            .push(" AND c.status = ")
            .push_bind(status.to_owned());
    }
    list_qb
        .push(" ORDER BY c.created_at DESC, c.id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<CampaignFullRow> = list_qb.build_query_as().fetch_all(&state.pool).await?;
    let data: Vec<Value> = rows.into_iter().map(present_campaign).collect();
    let last_page = ((total as u64).max(1)).div_ceil(per_page);

    Ok(Json(json!({
        "data": data,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    })))
}

#[derive(Deserialize)]
struct CampaignInput {
    name: String,
    slug: Option<String>,
    kind: String,
    channel: Option<String>,
    audience_segment: String,
    subject: Option<String>,
    body: String,
    call_to_action: Option<String>,
    destination_url: Option<String>,
    coupon_id: Option<u64>,
    featured_content: Option<Vec<u64>>,
    landing_page: Option<Value>,
    variant_b: Option<Value>,
    variant_b_percent: Option<u8>,
}

async fn validate_campaign_input(
    pool: &MySqlPool,
    user: &AuthUser,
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
        if !has_permission(pool, user.id, "marketing.notifications.manage").await? {
            return Err(ApiError::Forbidden);
        }
        if !matches!(input.channel.as_deref(), Some("email" | "push")) {
            return Err(ApiError::BadRequest(
                "Notification campaigns require an email or push channel.",
            ));
        }
    }
    if input.kind == "promotion" {
        if !has_permission(pool, user.id, "marketing.promotions.manage").await? {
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

async fn marketing_campaigns_create(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<CampaignInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    validate_campaign_input(&state.pool, &user, &body).await?;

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

    let res = sqlx::query(
        "INSERT INTO marketing_campaigns \
         (name, slug, kind, channel, status, audience_segment, subject, body, call_to_action, \
          destination_url, coupon_id, featured_content, landing_page, variant_b, variant_b_percent, \
          created_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&body.name)
    .bind(&slug)
    .bind(&body.kind)
    .bind(&body.channel)
    .bind(&body.audience_segment)
    .bind(&body.subject)
    .bind(&body.body)
    .bind(&body.call_to_action)
    .bind(&body.destination_url)
    .bind(body.coupon_id)
    .bind(fc_json)
    .bind(lp_json)
    .bind(vb_json)
    .bind(body.variant_b_percent.unwrap_or(0))
    .bind(user.id)
    .execute(&state.pool)
    .await?;

    let id = res.last_insert_id();
    let id_str = id.to_string();
    let after = json!({ "kind": body.kind, "channel": body.channel });
    record_audit(
        &state.pool,
        &user,
        "marketing.campaign.created",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        None,
        Some(&after),
    )
    .await;

    let campaign = fetch_campaign(&state.pool, id).await?;
    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": present_campaign(campaign) })),
    ))
}

async fn marketing_campaigns_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
    Json(body): Json<CampaignInput>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    let existing = fetch_campaign(&state.pool, campaign_id).await?;
    if !matches!(existing.status.as_str(), "draft" | "rejected") {
        return Err(ApiError::Conflict(
            "Only draft or rejected campaigns can be edited.",
        ));
    }
    validate_campaign_input(&state.pool, &user, &body).await?;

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

    sqlx::query(
        "UPDATE marketing_campaigns \
         SET name = ?, slug = COALESCE(?, slug), kind = ?, channel = ?, audience_segment = ?, \
             subject = ?, body = ?, call_to_action = ?, destination_url = ?, coupon_id = ?, \
             featured_content = ?, landing_page = ?, variant_b = ?, variant_b_percent = ?, \
             updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&body.name)
    .bind(&body.slug)
    .bind(&body.kind)
    .bind(&body.channel)
    .bind(&body.audience_segment)
    .bind(&body.subject)
    .bind(&body.body)
    .bind(&body.call_to_action)
    .bind(&body.destination_url)
    .bind(body.coupon_id)
    .bind(fc_json)
    .bind(lp_json)
    .bind(vb_json)
    .bind(body.variant_b_percent.unwrap_or(0))
    .bind(campaign_id)
    .execute(&state.pool)
    .await?;

    let id_str = campaign_id.to_string();
    let before = json!({ "name": existing.name, "kind": existing.kind, "channel": existing.channel, "status": existing.status });
    let after = json!({ "name": body.name, "kind": body.kind, "channel": body.channel, "status": existing.status });
    record_audit(
        &state.pool,
        &user,
        "marketing.campaign.updated",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    let updated = fetch_campaign(&state.pool, campaign_id).await?;
    Ok(Json(json!({ "data": present_campaign(updated) })))
}

async fn assert_campaign_eligible(
    pool: &MySqlPool,
    campaign: &CampaignFullRow,
) -> Result<(), ApiError> {
    if campaign.kind == "promotion" {
        let coupon_ok: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM coupons WHERE id = ? AND status = 1 AND deleted_at IS NULL \
             AND (start_date IS NULL OR DATE(start_date) <= CURRENT_DATE()) \
             AND (expire_date IS NULL OR DATE(expire_date) >= CURRENT_DATE())",
        )
        .bind(campaign.coupon_id.unwrap_or(0))
        .fetch_one(pool)
        .await?;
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
    if campaign.kind == "notification" {
        if !matches!(campaign.channel.as_deref(), Some("email" | "push"))
            || campaign.body.trim().is_empty()
        {
            return Err(ApiError::BadRequest(
                "notification campaign requires channel and body",
            ));
        }
    }
    Ok(())
}

async fn marketing_campaigns_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    let campaign = fetch_campaign(&state.pool, campaign_id).await?;
    if !matches!(campaign.status.as_str(), "draft" | "rejected") {
        return Err(ApiError::Conflict("Campaign cannot be submitted."));
    }
    sqlx::query("UPDATE marketing_campaigns SET status = 'pending_approval', updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(campaign_id)
        .execute(&state.pool)
        .await?;
    let id_str = campaign_id.to_string();
    let after = json!({ "status": "pending_approval" });
    record_audit(
        &state.pool,
        &user,
        "marketing.campaign.submitted",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        None,
        Some(&after),
    )
    .await;
    let updated = fetch_campaign(&state.pool, campaign_id).await?;
    Ok(Json(json!({ "data": present_campaign(updated) })))
}

async fn marketing_campaigns_approve(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.approve")).await?;
    let campaign = fetch_campaign(&state.pool, campaign_id).await?;
    if campaign.status != "pending_approval" {
        return Err(ApiError::Conflict("Campaign is not pending approval."));
    }
    if campaign.created_by == user.id {
        return Err(ApiError::Forbidden);
    }
    assert_campaign_eligible(&state.pool, &campaign).await?;

    sqlx::query(
        "UPDATE marketing_campaigns \
         SET status = 'approved', approved_by = ?, approved_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(user.id)
    .bind(campaign_id)
    .execute(&state.pool)
    .await?;

    let id_str = campaign_id.to_string();
    let before = json!({ "status": "pending_approval" });
    let after = json!({ "status": "approved" });
    record_audit(
        &state.pool,
        &user,
        "marketing.campaign.approved",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    let updated = fetch_campaign(&state.pool, campaign_id).await?;
    Ok(Json(json!({ "data": present_campaign(updated) })))
}

#[derive(Deserialize)]
struct RejectCampaignBody {
    review_note: String,
}

async fn marketing_campaigns_reject(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
    Json(body): Json<RejectCampaignBody>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.approve")).await?;
    let campaign = fetch_campaign(&state.pool, campaign_id).await?;
    if campaign.status != "pending_approval" {
        return Err(ApiError::Conflict("Campaign is not pending approval."));
    }
    if campaign.created_by == user.id {
        return Err(ApiError::Forbidden);
    }
    if body.review_note.trim().len() < 5 || body.review_note.len() > 2000 {
        return Err(ApiError::BadRequest(
            "review_note must be between 5 and 2000 characters",
        ));
    }

    sqlx::query("UPDATE marketing_campaigns SET status = 'rejected', updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(campaign_id)
        .execute(&state.pool)
        .await?;

    let id_str = campaign_id.to_string();
    let before = json!({ "status": "pending_approval" });
    let after = json!({ "status": "rejected", "review_note": body.review_note });
    record_audit(
        &state.pool,
        &user,
        "marketing.campaign.rejected",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    let updated = fetch_campaign(&state.pool, campaign_id).await?;
    Ok(Json(json!({ "data": present_campaign(updated) })))
}

#[derive(Deserialize)]
struct ScheduleCampaignBody {
    scheduled_at: String,
    expires_at: Option<String>,
}

async fn marketing_campaigns_schedule(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
    Json(body): Json<ScheduleCampaignBody>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    let campaign = fetch_campaign(&state.pool, campaign_id).await?;
    if campaign.status != "approved" {
        return Err(ApiError::Conflict(
            "Campaign approval is required before scheduling.",
        ));
    }
    assert_campaign_eligible(&state.pool, &campaign).await?;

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

    sqlx::query(
        "UPDATE marketing_campaigns \
         SET status = 'scheduled', scheduled_at = ?, expires_at = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(sched)
    .bind(exp)
    .bind(campaign_id)
    .execute(&state.pool)
    .await?;

    let id_str = campaign_id.to_string();
    let after =
        json!({ "scheduled_at": sched.to_string(), "expires_at": exp.map(|d| d.to_string()) });
    record_audit(
        &state.pool,
        &user,
        "marketing.campaign.scheduled",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        None,
        Some(&after),
    )
    .await;

    let updated = fetch_campaign(&state.pool, campaign_id).await?;
    Ok(Json(json!({ "data": present_campaign(updated) })))
}

async fn marketing_campaigns_pause(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    let campaign = fetch_campaign(&state.pool, campaign_id).await?;
    if !matches!(campaign.status.as_str(), "scheduled" | "published") {
        return Err(ApiError::Conflict("Campaign cannot be paused."));
    }
    sqlx::query(
        "UPDATE marketing_campaigns \
         SET status = 'paused', deactivated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(campaign_id)
    .execute(&state.pool)
    .await?;

    let id_str = campaign_id.to_string();
    let before = json!({ "status": campaign.status });
    let after = json!({ "status": "paused" });
    record_audit(
        &state.pool,
        &user,
        "marketing.campaign.deactivated",
        Some("App\\Models\\MarketingCampaign"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    let updated = fetch_campaign(&state.pool, campaign_id).await?;
    Ok(Json(json!({ "data": present_campaign(updated) })))
}

#[derive(FromRow)]
struct CampaignDeliveryAgg {
    channel: String,
    variant: String,
    status: String,
    count: i64,
    opens: Option<i64>,
    clicks: Option<i64>,
}

async fn marketing_campaigns_analytics(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    let campaign = fetch_campaign(&state.pool, campaign_id).await?;
    let rows: Vec<CampaignDeliveryAgg> = sqlx::query_as(
        "SELECT channel, variant, status, COUNT(*) AS count, \
                CAST(SUM(opened_at IS NOT NULL) AS SIGNED) AS opens, \
                CAST(SUM(clicked_at IS NOT NULL) AS SIGNED) AS clicks \
         FROM marketing_campaign_deliveries WHERE campaign_id = ? \
         GROUP BY channel, variant, status",
    )
    .bind(campaign_id)
    .fetch_all(&state.pool)
    .await?;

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

    Ok(Json(json!({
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
    })))
}

async fn marketing_segments(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    let email_consented: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_consents WHERE channel = 'email' AND consented = 1",
    )
    .fetch_one(&state.pool)
    .await?;
    let push_consented: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_consents WHERE channel = 'push' AND consented = 1",
    )
    .fetch_one(&state.pool)
    .await?;
    let subscribers: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users u \
         JOIN marketing_consents mc ON mc.user_id = u.id \
         WHERE mc.channel = 'email' AND mc.consented = 1 AND u.is_subscribe = 1 AND u.deleted_at IS NULL",
    )
    .fetch_one(&state.pool)
    .await?;
    let registered: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users u \
         JOIN marketing_consents mc ON mc.user_id = u.id \
         WHERE mc.channel = 'email' AND mc.consented = 1 AND u.is_subscribe = 0 AND u.deleted_at IS NULL",
    )
    .fetch_one(&state.pool)
    .await?;

    Ok(Json(json!({
        "data": {
            "all_consented": { "email": email_consented, "push": push_consented },
            "email_consented": { "email": email_consented },
            "push_consented": { "push": push_consented },
            "subscribers": subscribers,
            "registered": registered,
        }
    })))
}

// ---------------------------------------------------------------------------
// Admin Marketing: Banners & Artwork
// ---------------------------------------------------------------------------

#[derive(FromRow)]
struct BannerRow {
    id: u64,
    title: Option<String>,
    banner_for: Option<String>,
    r#type: Option<String>,
    type_id: Option<String>,
    type_name: Option<String>,
    type_name_bn: Option<String>,
    file_url: Option<String>,
    poster_url: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    click_url: Option<String>,
    status: i8,
    starts_at: Option<NaiveDateTime>,
    ends_at: Option<NaiveDateTime>,
    created_by: Option<u64>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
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

async fn marketing_banners_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 50);

    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM banners WHERE deleted_at IS NULL")
        .fetch_one(&state.pool)
        .await?;

    let rows: Vec<BannerRow> = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let data: Vec<Value> = rows.iter().map(present_banner).collect();
    let last_page = ((total as u64).max(1)).div_ceil(per_page);
    Ok(Json(json!({
        "data": data,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    })))
}

async fn marketing_banner_content_types(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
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
        let count: i64 = sqlx::query_scalar(sql)
            .fetch_one(&state.pool)
            .await
            .unwrap_or(0);
        if count > 0 {
            content_types.push(json!({ "value": val, "label": label }));
        }
    }

    Ok(Json(json!({ "data": { "content_types": content_types } })))
}

async fn marketing_banner_artwork(
    State(state): State<AppState>,
    headers: HeaderMap,
    mut multipart: Multipart,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;

    let mut file_bytes: Option<Vec<u8>> = None;
    let mut ext = "png".to_owned();
    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("invalid multipart payload"))?
    {
        if field.name() == Some("image") {
            let content_type = field.content_type().unwrap_or("").to_ascii_lowercase();
            ext = match content_type.as_str() {
                "image/jpeg" | "image/jpg" => "jpg".to_owned(),
                "image/png" => "png".to_owned(),
                "image/webp" => "webp".to_owned(),
                _ => return Err(ApiError::BadRequest("image must be jpg, png, or webp")),
            };
            let bytes = field
                .bytes()
                .await
                .map_err(|_| ApiError::BadRequest("failed to read image"))?;
            if bytes.is_empty() || bytes.len() > 10 * 1024 * 1024 {
                return Err(ApiError::BadRequest("image must be <= 10MB"));
            }
            file_bytes = Some(bytes.to_vec());
            break;
        }
    }

    let bytes = file_bytes.ok_or(ApiError::BadRequest("image field is required"))?;
    let root = laravel_root().unwrap_or_else(|| PathBuf::from("."));
    let rel_dir = "marketing/banners";
    let dir = root.join("storage/app/public").join(rel_dir);
    std::fs::create_dir_all(&dir).map_err(|_| ApiError::BadRequest("storage unavailable"))?;
    let filename = format!("{}.{ext}", uuid::Uuid::new_v4());
    let dest = dir.join(&filename);
    std::fs::write(&dest, bytes).map_err(|_| ApiError::BadRequest("failed to save image"))?;

    let url = format!("/storage/{rel_dir}/{filename}");
    Ok((StatusCode::CREATED, Json(json!({ "data": { "url": url } }))))
}

#[derive(Deserialize)]
struct BannerInput {
    title: String,
    banner_for: String,
    r#type: Option<String>,
    type_id: Option<String>,
    type_name: Option<String>,
    type_name_bn: Option<String>,
    file_url: Option<String>,
    poster_url: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    click_url: Option<String>,
    status: bool,
    starts_at: Option<String>,
    ends_at: Option<String>,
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

async fn marketing_banners_create(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<BannerInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    let (starts_at, ends_at) = validate_banner_input(&body)?;

    let res = sqlx::query(
        "INSERT INTO banners \
         (title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
          description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&body.title)
    .bind(&body.banner_for)
    .bind(&body.r#type)
    .bind(&body.type_id)
    .bind(&body.type_name)
    .bind(&body.type_name_bn)
    .bind(&body.file_url)
    .bind(&body.poster_url)
    .bind(&body.description)
    .bind(&body.description_bn)
    .bind(&body.click_url)
    .bind(i8::from(body.status))
    .bind(starts_at)
    .bind(ends_at)
    .bind(user.id)
    .execute(&state.pool)
    .await?;

    let id = res.last_insert_id();
    let row: BannerRow = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_one(&state.pool)
    .await?;

    let id_str = id.to_string();
    let presented = present_banner(&row);
    record_audit(
        &state.pool,
        &user,
        "marketing.banner.created",
        Some("Modules\\Banner\\Models\\Banner"),
        Some(&id_str),
        None,
        Some(&presented),
    )
    .await;

    Ok((StatusCode::CREATED, Json(json!({ "data": presented }))))
}

async fn marketing_banners_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(banner_id): Path<u64>,
    Json(body): Json<BannerInput>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    let existing: BannerRow = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(banner_id)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    let (starts_at, ends_at) = validate_banner_input(&body)?;
    sqlx::query(
        "UPDATE banners \
         SET title = ?, banner_for = ?, type = ?, type_id = ?, type_name = ?, type_name_bn = ?, \
             file_url = ?, poster_url = ?, description = ?, description_bn = ?, click_url = ?, \
             status = ?, starts_at = ?, ends_at = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&body.title)
    .bind(&body.banner_for)
    .bind(&body.r#type)
    .bind(&body.type_id)
    .bind(&body.type_name)
    .bind(&body.type_name_bn)
    .bind(&body.file_url)
    .bind(&body.poster_url)
    .bind(&body.description)
    .bind(&body.description_bn)
    .bind(&body.click_url)
    .bind(i8::from(body.status))
    .bind(starts_at)
    .bind(ends_at)
    .bind(user.id)
    .bind(banner_id)
    .execute(&state.pool)
    .await?;

    let updated: BannerRow = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE id = ? LIMIT 1",
    )
    .bind(banner_id)
    .fetch_one(&state.pool)
    .await?;

    let id_str = banner_id.to_string();
    let before = present_banner(&existing);
    let after = present_banner(&updated);
    record_audit(
        &state.pool,
        &user,
        "marketing.banner.updated",
        Some("Modules\\Banner\\Models\\Banner"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    Ok(Json(json!({ "data": after })))
}

async fn marketing_banners_delete(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(banner_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    let existing: BannerRow = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(banner_id)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    sqlx::query("UPDATE banners SET deleted_at = UTC_TIMESTAMP(), deleted_by = ? WHERE id = ?")
        .bind(user.id)
        .bind(banner_id)
        .execute(&state.pool)
        .await?;

    let id_str = banner_id.to_string();
    let before = present_banner(&existing);
    let after = json!({ "deleted": true });
    record_audit(
        &state.pool,
        &user,
        "marketing.banner.deleted",
        Some("Modules\\Banner\\Models\\Banner"),
        Some(&id_str),
        Some(&before),
        Some(&after),
    )
    .await;

    Ok(Json(
        json!({ "data": { "deleted": true, "id": banner_id } }),
    ))
}

// ---------------------------------------------------------------------------
// Homepage Config (Public + Admin + Revisions + Rollback)
// ---------------------------------------------------------------------------

const HOMEPAGE_SECTIONS: [(&str, &str, &str); 6] = [
    ("latest-movies", "Trending Now", "এখন ট্রেন্ডিং"),
    ("live-now", "Live Now", "সরাসরি সম্প্রচার"),
    ("top-10", "Top 10 Today", "আজকের শীর্ষ ১০"),
    (
        "popular-tvshows",
        "Popular TV Shows & Series",
        "জনপ্রিয় টিভি শো ও সিরিজ",
    ),
    ("popular-movies", "Popular Movies", "জনপ্রিয় সিনেমা"),
    (
        "pay-per-view",
        "Pay-Per-View Exclusives",
        "পে-পার-ভিউ এক্সক্লুসিভ",
    ),
];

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
    let raw: Option<String> = sqlx::query_scalar(
        "SELECT CAST(config AS CHAR) FROM web_homepage_configs WHERE id = 1 LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;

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

#[derive(FromRow)]
struct HomepageMovieRow {
    id: u64,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    poster_url: Option<String>,
    thumbnail_url: Option<String>,
    poster_tv_url: Option<String>,
    release_date: Option<String>,
    imdb_rating: Option<String>,
    movie_access: Option<String>,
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
        let legacy: Option<Option<String>> = sqlx::query_scalar(
            "SELECT value FROM mobile_settings WHERE slug = 'latest-movies' AND deleted_at IS NULL LIMIT 1",
        )
        .fetch_optional(pool)
        .await?;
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

    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT id, name, name_bn, slug, poster_url, thumbnail_url, poster_tv_url, \
         DATE_FORMAT(release_date, '%Y-%m-%d') AS release_date, imdb_rating, movie_access \
         FROM entertainments WHERE type = 'movie' AND status = 1 AND deleted_at IS NULL \
         AND (release_date IS NULL OR DATE(release_date) <= CURRENT_DATE()) AND id IN (",
    );
    let mut sep = qb.separated(", ");
    for id in &ids {
        sep.push_bind(id);
    }
    sep.push_unseparated(")");

    let rows: Vec<HomepageMovieRow> = qb.build_query_as().fetch_all(pool).await?;
    let by_id: HashMap<String, HomepageMovieRow> =
        rows.into_iter().map(|r| (r.id.to_string(), r)).collect();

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

async fn public_homepage_config(State(state): State<AppState>) -> Result<Json<Value>, ApiError> {
    let mut config = read_homepage_config(&state.pool).await?;
    let latest_movies = resolve_homepage_movies(&state.pool, &config).await?;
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
    Ok(Json(json!({ "data": config })))
}

async fn marketing_homepage_get(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    let mut config = read_homepage_config(&state.pool).await?;
    let latest_movies = resolve_homepage_movies(&state.pool, &config).await?;
    if let Some(obj) = config.as_object_mut() {
        obj.insert("latest_movies".to_owned(), Value::Array(latest_movies));
    }
    Ok(Json(json!({ "data": config })))
}

#[derive(Default, Deserialize)]
struct HomepageCatalogQuery {
    search: Option<String>,
    page: Option<u64>,
}

async fn marketing_homepage_catalog(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<HomepageCatalogQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, Some(20), 20);

    let mut count_qb = QueryBuilder::<MySql>::new(
        "SELECT COUNT(*) FROM entertainments WHERE type = 'movie' AND status = 1 AND deleted_at IS NULL \
         AND DATE(release_date) <= CURRENT_DATE()",
    );
    let mut list_qb = QueryBuilder::<MySql>::new(
        "SELECT id, name, name_bn, slug, poster_url, thumbnail_url, poster_tv_url, \
         DATE_FORMAT(release_date, '%Y-%m-%d') AS release_date, imdb_rating, movie_access \
         FROM entertainments WHERE type = 'movie' AND status = 1 AND deleted_at IS NULL \
         AND DATE(release_date) <= CURRENT_DATE()",
    );
    if let Some(s) = query.search.as_deref().filter(|s| !s.trim().is_empty()) {
        let term = format!("%{s}%");
        count_qb
            .push(" AND (name LIKE ")
            .push_bind(term.clone())
            .push(" OR name_bn LIKE ")
            .push_bind(term.clone())
            .push(" OR slug LIKE ")
            .push_bind(term.clone())
            .push(")");
        list_qb
            .push(" AND (name LIKE ")
            .push_bind(term.clone())
            .push(" OR name_bn LIKE ")
            .push_bind(term.clone())
            .push(" OR slug LIKE ")
            .push_bind(term)
            .push(")");
    }

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    list_qb
        .push(" ORDER BY release_date DESC, id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<HomepageMovieRow> = list_qb.build_query_as().fetch_all(&state.pool).await?;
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

    Ok(Json(json!({
        "data": {
            "data": items,
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    })))
}

async fn marketing_homepage_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<Value>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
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

    let mut tx = state.pool.begin().await?;
    let _: Option<u64> =
        sqlx::query_scalar("SELECT id FROM web_homepage_configs WHERE id = 1 LIMIT 1 FOR UPDATE")
            .fetch_optional(&mut *tx)
            .await?;

    let before = read_homepage_config(&state.pool).await?;
    let before_json =
        serde_json::to_string(&before).map_err(|_| ApiError::BadRequest("invalid config"))?;
    let new_json =
        serde_json::to_string(&body).map_err(|_| ApiError::BadRequest("invalid config"))?;

    sqlx::query(
        "INSERT INTO web_homepage_config_revisions (config, created_by, change_type, created_at, updated_at) \
         VALUES (?, ?, 'published', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&before_json)
    .bind(user.id)
    .execute(&mut *tx)
    .await?;

    sqlx::query(
        "INSERT INTO web_homepage_configs (id, config, updated_by, created_at, updated_at) \
         VALUES (1, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()) \
         ON DUPLICATE KEY UPDATE config = VALUES(config), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()",
    )
    .bind(&new_json)
    .bind(user.id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    record_audit(
        &state.pool,
        &user,
        "marketing.homepage.updated",
        Some("homepage"),
        Some("1"),
        Some(&before),
        Some(&body),
    )
    .await;

    Ok(Json(json!({ "data": body })))
}

#[derive(FromRow)]
struct HomepageRevisionRow {
    id: u64,
    change_type: String,
    created_at: Option<NaiveDateTime>,
    first_name: Option<String>,
    last_name: Option<String>,
}

async fn marketing_homepage_revisions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 20);
    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM web_homepage_config_revisions")
        .fetch_one(&state.pool)
        .await?;

    let rows: Vec<HomepageRevisionRow> = sqlx::query_as(
        "SELECT r.id, r.change_type, r.created_at, u.first_name, u.last_name \
         FROM web_homepage_config_revisions r LEFT JOIN users u ON u.id = r.created_by \
         ORDER BY r.id DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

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

    Ok(Json(json!({
        "data": data,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    })))
}

async fn marketing_homepage_rollback(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(revision): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    let target_raw: Option<String> = sqlx::query_scalar(
        "SELECT CAST(config AS CHAR) FROM web_homepage_config_revisions WHERE id = ? LIMIT 1",
    )
    .bind(revision)
    .fetch_optional(&state.pool)
    .await?;
    let target_str = target_raw.ok_or(ApiError::NotFound)?;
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

    let mut tx = state.pool.begin().await?;
    let _: Option<u64> =
        sqlx::query_scalar("SELECT id FROM web_homepage_configs WHERE id = 1 LIMIT 1 FOR UPDATE")
            .fetch_optional(&mut *tx)
            .await?;
    let current = read_homepage_config(&state.pool).await?;
    let current_json =
        serde_json::to_string(&current).map_err(|_| ApiError::BadRequest("invalid config"))?;

    sqlx::query(
        "INSERT INTO web_homepage_config_revisions (config, created_by, change_type, created_at, updated_at) \
         VALUES (?, ?, 'before_rollback', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&current_json)
    .bind(user.id)
    .execute(&mut *tx)
    .await?;

    sqlx::query(
        "INSERT INTO web_homepage_configs (id, config, updated_by, created_at, updated_at) \
         VALUES (1, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()) \
         ON DUPLICATE KEY UPDATE config = VALUES(config), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()",
    )
    .bind(&target_str)
    .bind(user.id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    let before = json!({ "revision_id": revision, "config": current });
    let after = json!({ "revision_id": revision, "config": target_val });
    record_audit(
        &state.pool,
        &user,
        "marketing.homepage.rolled_back",
        Some("homepage"),
        Some("1"),
        Some(&before),
        Some(&after),
    )
    .await;

    Ok(Json(json!({ "data": target_val, "previous": current })))
}

// ---------------------------------------------------------------------------
// Short Drama Plugin Installer
// ---------------------------------------------------------------------------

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

async fn short_drama_installer_status(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("short_drama.manage")).await?;
    let root = laravel_root().ok_or(ApiError::BadRequest("Laravel root not found"))?;
    let (installed, registered, module_dir_exists) = read_short_drama_status(&root);
    Ok(ok_response(
        "Installer status",
        json!({
            "installed": installed,
            "registered": registered,
            "module_dir_exists": module_dir_exists,
        }),
    ))
}

async fn short_drama_installer_install(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("short_drama.manage")).await?;
    Err(ApiError::BadRequest(
        "ShortDrama ZIP installation requires the Laravel PHP artisan installer.",
    ))
}

#[derive(Deserialize)]
struct UninstallBody {
    confirm: Option<String>,
}

async fn short_drama_installer_uninstall(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<UninstallBody>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("short_drama.manage")).await?;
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
    Ok(ok_response(
        "ShortDrama add-on deregistered.",
        json!({ "success": true, "message": "ShortDrama add-on deregistered." }),
    ))
}
