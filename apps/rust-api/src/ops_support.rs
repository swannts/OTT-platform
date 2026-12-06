//! Operations, Technical Operations, Visitor Analytics, and Customer Support endpoints.

use std::collections::HashMap;

use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::{get, patch, post},
    Json, Router,
};
use chrono::{DateTime, NaiveDateTime, Utc};
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, MySql, QueryBuilder};
use uuid::Uuid;

use crate::{
    shared::{has_permission, pagination_bounds, require_admin_permission, USER_MORPH},
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/analytics/events", post(record_visitor_event))
        .route("/api/admin/operations/overview", get(operations_overview))
        .route("/api/admin/operations/health", get(operations_health))
        .route("/api/admin/operations/playback", get(operations_playback))
        .route("/api/admin/operations/logs", get(operations_logs))
        .route("/api/admin/operations/jobs", get(operations_jobs))
        .route("/api/admin/operations/jobs/{job}/retry", post(retry_job))
        .route(
            "/api/admin/operations/incidents",
            get(list_incidents).post(create_incident),
        )
        .route(
            "/api/admin/operations/incidents/{incident}",
            patch(update_incident),
        )
        .route("/api/admin/support/overview", get(support_overview))
        .route("/api/admin/support/customers", get(support_customers))
        .route(
            "/api/admin/support/customers/{customer}",
            get(support_customer_detail),
        )
        .route(
            "/api/admin/support/customers/{customer}/payments",
            get(support_customer_payments),
        )
        .route(
            "/api/admin/support/customers/{customer}/devices",
            get(support_customer_devices),
        )
        .route(
            "/api/admin/support/customers/{customer}/playback",
            get(support_customer_playback),
        )
        .route(
            "/api/admin/support/customers/{customer}/playback-sessions/{session}/revoke",
            post(revoke_playback_session),
        )
        .route(
            "/api/admin/support/customers/{customer}/devices/{device}/revoke",
            post(revoke_device_session),
        )
        .route(
            "/api/admin/support/tickets",
            get(support_tickets).post(create_support_ticket),
        )
        .route("/api/admin/support/assignees", get(support_assignees))
        .route(
            "/api/admin/support/tickets/{ticket}",
            get(show_support_ticket).patch(update_support_ticket),
        )
        .route(
            "/api/admin/support/tickets/{ticket}/notes",
            post(add_ticket_note),
        )
        .route(
            "/api/admin/support/tickets/{ticket}/escalate",
            post(escalate_ticket),
        )
}

// ---------------------------------------------------------------------------
// Shared helpers
// ---------------------------------------------------------------------------

fn request_id_from_headers(headers: &HeaderMap) -> String {
    if let Some(raw) = headers.get("x-request-id").and_then(|v| v.to_str().ok()) {
        let valid = !raw.is_empty()
            && raw.len() <= 64
            && raw
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_' | b':' | b'-'));
        if valid {
            return raw.to_owned();
        }
    }
    Uuid::new_v4().to_string()
}

async fn record_audit(
    executor: &mut sqlx::MySqlConnection,
    actor_id: u64,
    action: &str,
    resource_type: Option<&str>,
    resource_id: Option<&str>,
    request_id: &str,
    before: Option<Value>,
    after: Option<Value>,
) -> Result<(), ApiError> {
    let before_str = before.map(|v| v.to_string());
    let after_str = after.map(|v| v.to_string());
    sqlx::query(
        "INSERT INTO admin_audit_logs \
         (actor_id, action, resource_type, resource_id, request_id, before_values, after_values, outcome, created_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, 'success', UTC_TIMESTAMP())",
    )
    .bind(actor_id)
    .bind(action)
    .bind(resource_type)
    .bind(resource_id)
    .bind(request_id)
    .bind(before_str)
    .bind(after_str)
    .execute(executor)
    .await?;
    Ok(())
}

async fn table_exists(pool: &sqlx::MySqlPool, table: &str) -> bool {
    sqlx::query_scalar::<_, i64>(
        "SELECT COUNT(*) FROM information_schema.tables \
         WHERE table_schema = DATABASE() AND table_name = ?",
    )
    .bind(table)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
        > 0
}

fn fmt_dt(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).to_rfc3339())
}

fn mask_reference(reference: &str) -> String {
    let len = reference.len();
    if len <= 4 {
        return "*".repeat(len);
    }
    let stars = (len - 4).min(12);
    format!(
        "{}{}{}",
        &reference[..2],
        "*".repeat(stars),
        &reference[len - 2..]
    )
}

fn median_i64(mut values: Vec<i64>) -> Option<i64> {
    if values.is_empty() {
        return None;
    }
    values.sort_unstable();
    let mid = values.len() / 2;
    if values.len() % 2 == 1 {
        Some(values[mid])
    } else {
        Some(((values[mid - 1] + values[mid]) as f64 / 2.0).round() as i64)
    }
}

// ---------------------------------------------------------------------------
// Visitor Analytics
// ---------------------------------------------------------------------------

#[derive(Deserialize)]
struct VisitorEventInput {
    event_id: String,
    visitor_id: String,
    event_name: String,
    path: Option<String>,
    content_type: Option<String>,
    content_id: Option<String>,
    playback_session_id: Option<String>,
    progress_percent: Option<i32>,
}

const VISITOR_EVENTS: &[&str] = &[
    "page_view",
    "content_view",
    "playback_started",
    "playback_progress",
    "playback_completed",
    "registration_completed",
    "subscription_completed",
];

async fn record_visitor_event(
    State(state): State<AppState>,
    Json(input): Json<VisitorEventInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    if Uuid::parse_str(&input.event_id).is_err() || Uuid::parse_str(&input.visitor_id).is_err() {
        return Err(ApiError::BadRequest("Invalid event_id or visitor_id UUID."));
    }
    if !VISITOR_EVENTS.contains(&input.event_name.as_str()) {
        return Err(ApiError::BadRequest("Unsupported event_name."));
    }
    if let Some(ref p) = input.path {
        if p.len() > 255 || !p.starts_with('/') {
            return Err(ApiError::BadRequest("Invalid path."));
        }
    }
    let is_playback = matches!(
        input.event_name.as_str(),
        "playback_started" | "playback_progress" | "playback_completed"
    );
    if is_playback {
        let ct = input.content_type.as_deref().unwrap_or("");
        if !matches!(ct, "movie" | "tvshow" | "episode" | "video" | "livetv") {
            return Err(ApiError::BadRequest(
                "Invalid content_type for playback event.",
            ));
        }
        let cid = input.content_id.as_deref().unwrap_or("");
        if cid.is_empty() || cid.len() > 64 {
            return Err(ApiError::BadRequest(
                "Invalid content_id for playback event.",
            ));
        }
        let psid = input.playback_session_id.as_deref().unwrap_or("");
        if Uuid::parse_str(psid).is_err() {
            return Err(ApiError::BadRequest("Invalid playback_session_id."));
        }
    }
    if matches!(
        input.event_name.as_str(),
        "playback_progress" | "playback_completed"
    ) {
        let pct = input
            .progress_percent
            .ok_or(ApiError::BadRequest("progress_percent is required."))?;
        if !(0..=100).contains(&pct) {
            return Err(ApiError::BadRequest("progress_percent must be 0..=100."));
        }
        if input.event_name == "playback_progress" && !matches!(pct, 25 | 50 | 75) {
            return Err(ApiError::BadRequest(
                "Playback progress must be a supported milestone.",
            ));
        }
        if input.event_name == "playback_completed" && pct < 90 {
            return Err(ApiError::BadRequest(
                "Playback completion requires at least 90 percent progress.",
            ));
        }
    }

    if let Some(ref psid) = input.playback_session_id {
        if Uuid::parse_str(psid).is_err() {
            return Err(ApiError::BadRequest("Invalid playback_session_id."));
        }
        let session: Option<(String, String)> = sqlx::query_as(
            "SELECT CAST(content_id AS CHAR), content_type FROM playback_sessions WHERE session_id = ? LIMIT 1",
        )
        .bind(psid)
        .fetch_optional(&state.pool)
        .await?;
        let Some((scid, sct)) = session else {
            return Err(ApiError::BadRequest(
                "The playback event does not match an authorized playback session.",
            ));
        };
        if input.content_id.as_deref() != Some(scid.as_str())
            || input.content_type.as_deref() != Some(sct.as_str())
        {
            return Err(ApiError::BadRequest(
                "The playback event does not match an authorized playback session.",
            ));
        }
    }

    sqlx::query(
        "INSERT IGNORE INTO visitor_analytics_events \
         (event_id, visitor_id, event_name, path, content_type, content_id, playback_session_id, progress_percent, occurred_at, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&input.event_id)
    .bind(&input.visitor_id)
    .bind(&input.event_name)
    .bind(&input.path)
    .bind(&input.content_type)
    .bind(&input.content_id)
    .bind(&input.playback_session_id)
    .bind(input.progress_percent)
    .execute(&state.pool)
    .await?;

    Ok((
        StatusCode::ACCEPTED,
        Json(json!({ "data": { "recorded": true } })),
    ))
}

// ---------------------------------------------------------------------------
// Operations Overview & Technical Operations
// ---------------------------------------------------------------------------

async fn operations_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.health.view")).await?;
    let db_ok = sqlx::query_scalar::<_, i32>("SELECT 1")
        .fetch_one(&state.pool)
        .await
        .is_ok();
    let failed_jobs = if table_exists(&state.pool, "failed_jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM failed_jobs")
                .fetch_one(&state.pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    };
    let queued_jobs = if table_exists(&state.pool, "jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM jobs")
                .fetch_one(&state.pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    };

    Ok(Json(json!({
        "data": {
            "application": "ok",
            "database": if db_ok { "ok" } else { "unavailable" },
            "failed_jobs": failed_jobs,
            "queued_jobs": queued_jobs,
        }
    })))
}

async fn operations_health(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.health.view")).await?;
    let db_ok = sqlx::query_scalar::<_, i32>("SELECT 1")
        .fetch_one(&state.pool)
        .await
        .is_ok();

    let mut media_counts = HashMap::new();
    let mut media_status = "not_configured";
    if table_exists(&state.pool, "media_processing_jobs").await {
        let rows: Vec<(String, i64)> =
            sqlx::query_as("SELECT status, COUNT(*) FROM media_processing_jobs GROUP BY status")
                .fetch_all(&state.pool)
                .await?;
        for (st, cnt) in rows {
            media_counts.insert(st, cnt);
        }
        let stale: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM media_processing_jobs \
             WHERE status = 'processing' AND started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)",
        )
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);
        media_counts.insert("stale_processing".to_owned(), stale);
        media_status = if stale > 0 { "degraded" } else { "ok" };
    }

    let queued = if table_exists(&state.pool, "jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM jobs WHERE reserved_at IS NULL")
                .fetch_one(&state.pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    };
    let reserved = if table_exists(&state.pool, "jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM jobs WHERE reserved_at IS NOT NULL")
                .fetch_one(&state.pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    };
    let failed = if table_exists(&state.pool, "failed_jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM failed_jobs")
                .fetch_one(&state.pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    };

    let worker_url = std::env::var("GO_WORKER_HEALTH_URL").unwrap_or_default();
    let go_worker = if worker_url.trim().is_empty() {
        json!({ "status": "not_configured" })
    } else {
        match reqwest::Client::builder()
            .timeout(std::time::Duration::from_secs(2))
            .build()
        {
            Ok(client) => match client.get(worker_url.trim()).send().await {
                Ok(resp) if resp.status().is_success() => {
                    let body: Value = resp.json().await.unwrap_or(json!({}));
                    let ok = body.get("status").and_then(|s| s.as_str()) == Some("ok");
                    json!({
                        "status": if ok { "ok" } else { "degraded" },
                        "checks": body.get("checks").cloned().unwrap_or(json!([])),
                    })
                }
                Ok(_) => json!({ "status": "degraded" }),
                Err(_) => json!({ "status": "unavailable" }),
            },
            Err(_) => json!({ "status": "unavailable" }),
        }
    };

    let overall_ok =
        db_ok && (go_worker["status"] == "ok" || go_worker["status"] == "not_configured");

    Ok(Json(json!({
        "data": {
            "status": if overall_ok { "ok" } else { "degraded" },
            "checked_at": Utc::now().to_rfc3339(),
            "deployment": {
                "release_id": std::env::var("APP_RELEASE_ID").ok().filter(|s| !s.is_empty()),
                "released_at": std::env::var("APP_RELEASED_AT").ok().filter(|s| !s.is_empty()),
            },
            "services": {
                "application": { "status": "ok" },
                "database": { "status": if db_ok { "ok" } else { "unavailable" } },
                "media_processing": { "status": media_status },
                "go_worker": go_worker,
            },
            "queue": {
                "connection": std::env::var("QUEUE_CONNECTION").unwrap_or_else(|_| "database".to_owned()),
                "queued": queued,
                "reserved": reserved,
                "failed": failed,
            },
            "media_processing": {
                "status": media_status,
                "queued": media_counts.get("queued").copied().unwrap_or(0),
                "processing": media_counts.get("processing").copied().unwrap_or(0),
                "failed": media_counts.get("failed").copied().unwrap_or(0),
                "stale_processing": media_counts.get("stale_processing").copied().unwrap_or(0),
            },
        }
    })))
}

async fn operations_playback(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("analytics.playback.view")).await?;
    if !table_exists(&state.pool, "playback_diagnostic_events").await {
        return Ok(Json(
            json!({ "data": { "window_hours": 24, "events": [] } }),
        ));
    }
    let rows: Vec<(String, i64)> = sqlx::query_as(
        "SELECT event_code, COUNT(*) AS event_count \
         FROM playback_diagnostic_events \
         WHERE occurred_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) \
         GROUP BY event_code ORDER BY event_count DESC LIMIT 30",
    )
    .fetch_all(&state.pool)
    .await?;
    let events: Vec<Value> = rows
        .into_iter()
        .map(|(event_code, event_count)| json!({ "event_code": event_code, "event_count": event_count }))
        .collect();
    Ok(Json(
        json!({ "data": { "window_hours": 24, "events": events } }),
    ))
}

#[derive(Deserialize)]
struct LogsQuery {
    page: Option<u64>,
    per_page: Option<u64>,
    severity: Option<String>,
}

#[derive(FromRow)]
struct OperationsEventRow {
    id: u64,
    event_code: String,
    service: String,
    severity: String,
    summary: String,
    occurrence_count: i64,
    created_at: Option<NaiveDateTime>,
}

async fn operations_logs(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<LogsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.logs.view")).await?;
    if !table_exists(&state.pool, "operations_events").await {
        return Err(ApiError::BadRequest(
            "Sanitized operations event storage is not configured.",
        ));
    }
    if let Some(ref sev) = query.severity {
        if !matches!(sev.as_str(), "warning" | "error" | "critical") {
            return Err(ApiError::BadRequest("Invalid severity filter."));
        }
    }
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 50);

    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM operations_events WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, event_code, service, severity, summary, occurrence_count, created_at \
         FROM operations_events WHERE 1=1",
    );
    if let Some(ref sev) = query.severity {
        count_qb.push(" AND severity = ").push_bind(sev);
        data_qb.push(" AND severity = ").push_bind(sev);
    }
    data_qb
        .push(" ORDER BY created_at DESC, id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<OperationsEventRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            json!({
                "id": r.id,
                "event_code": r.event_code,
                "service": r.service,
                "severity": r.severity,
                "summary": r.summary,
                "occurrence_count": r.occurrence_count,
                "created_at": fmt_dt(r.created_at),
            })
        })
        .collect();

    Ok(Json(json!({
        "data": data,
        "meta": { "current_page": page, "last_page": last_page, "total": total }
    })))
}

#[derive(Deserialize)]
struct JobsQuery {
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct FailedJobRow {
    id: u64,
    uuid: Option<String>,
    connection: String,
    queue: String,
    payload: String,
    failed_at: Option<NaiveDateTime>,
}

const RETRYABLE_JOBS: &[&str] = &[
    "App\\Jobs\\DispatchMarketingCampaign",
    "App\\Jobs\\SendMarketingCampaignDelivery",
];

fn class_basename(fqcn: &str) -> &str {
    fqcn.rsplit('\\').next().unwrap_or(fqcn)
}

async fn operations_jobs(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<JobsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.jobs.view")).await?;
    if !table_exists(&state.pool, "failed_jobs").await {
        return Err(ApiError::BadRequest(
            "Failed job storage is not configured.",
        ));
    }
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM failed_jobs")
        .fetch_one(&state.pool)
        .await?;
    let rows: Vec<FailedJobRow> = sqlx::query_as(
        "SELECT id, uuid, connection, queue, payload, failed_at \
         FROM failed_jobs ORDER BY failed_at DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|job| {
            let payload: Value = serde_json::from_str(&job.payload).unwrap_or(Value::Null);
            let cmd_name = payload
                .pointer("/data/commandName")
                .and_then(|v| v.as_str())
                .unwrap_or("");
            let id_str = job.uuid.unwrap_or_else(|| job.id.to_string());
            json!({
                "id": id_str,
                "queue": job.queue,
                "connection": job.connection,
                "job_type": if cmd_name.is_empty() { "Unknown job" } else { class_basename(cmd_name) },
                "failed_at": fmt_dt(job.failed_at),
                "retry_allowed": RETRYABLE_JOBS.contains(&cmd_name),
            })
        })
        .collect();
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(Json(json!({
        "data": items,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    })))
}

async fn retry_job(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(job): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("operations.jobs.retry")).await?;
    if !table_exists(&state.pool, "failed_jobs").await {
        return Err(ApiError::BadRequest(
            "Failed job storage is not configured.",
        ));
    }
    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;

    let mut row: Option<FailedJobRow> = sqlx::query_as(
        "SELECT id, uuid, connection, queue, payload, failed_at FROM failed_jobs WHERE uuid = ? LIMIT 1 FOR UPDATE",
    )
    .bind(&job)
    .fetch_optional(&mut *tx)
    .await?;
    if row.is_none() {
        if let Ok(num_id) = job.parse::<u64>() {
            row = sqlx::query_as(
                "SELECT id, uuid, connection, queue, payload, failed_at FROM failed_jobs WHERE id = ? LIMIT 1 FOR UPDATE",
            )
            .bind(num_id)
            .fetch_optional(&mut *tx)
            .await?;
        }
    }
    let record = row.ok_or(ApiError::NotFound)?;
    let payload: Value = serde_json::from_str(&record.payload).unwrap_or(Value::Null);
    let cmd_name = payload
        .pointer("/data/commandName")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    if !RETRYABLE_JOBS.contains(&cmd_name) {
        return Err(ApiError::Conflict(
            "This job type is not approved for operations retry.",
        ));
    }

    let id_str = record.uuid.clone().unwrap_or_else(|| record.id.to_string());
    // Re-queue into database `jobs` table and remove from `failed_jobs`
    if table_exists(&state.pool, "jobs").await {
        let now_ts = Utc::now().timestamp();
        sqlx::query(
            "INSERT INTO jobs (queue, payload, attempts, reserved_at, available_at, created_at) \
             VALUES (?, ?, 0, NULL, ?, ?)",
        )
        .bind(&record.queue)
        .bind(&record.payload)
        .bind(now_ts)
        .bind(now_ts)
        .execute(&mut *tx)
        .await?;
    }
    sqlx::query("DELETE FROM failed_jobs WHERE id = ?")
        .bind(record.id)
        .execute(&mut *tx)
        .await?;

    let job_type = class_basename(cmd_name).to_owned();
    record_audit(
        &mut tx,
        admin.id,
        "operations.job.retry_requested",
        Some("failed_job"),
        Some(&id_str),
        &req_id,
        Some(json!({ "job_type": job_type })),
        Some(json!({ "status": "queued" })),
    )
    .await?;
    tx.commit().await?;

    Ok(Json(json!({
        "data": { "id": id_str, "job_type": job_type, "status": "queued" }
    })))
}

#[derive(Deserialize)]
struct IncidentsQuery {
    status: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct IncidentRow {
    id: u64,
    title: String,
    summary: String,
    severity: String,
    status: String,
    affected_services: Option<String>,
    opened_by: Option<u64>,
    assigned_to: Option<u64>,
    resolved_by: Option<u64>,
    acknowledged_at: Option<NaiveDateTime>,
    resolved_at: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

impl IncidentRow {
    fn into_json(self) -> Value {
        let services: Value = self
            .affected_services
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!([]));
        json!({
            "id": self.id,
            "title": self.title,
            "summary": self.summary,
            "severity": self.severity,
            "status": self.status,
            "affected_services": services,
            "opened_by": self.opened_by,
            "assigned_to": self.assigned_to,
            "resolved_by": self.resolved_by,
            "acknowledged_at": fmt_dt(self.acknowledged_at),
            "resolved_at": fmt_dt(self.resolved_at),
            "created_at": fmt_dt(self.created_at),
            "updated_at": fmt_dt(self.updated_at),
        })
    }
}

async fn list_incidents(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<IncidentsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.incidents.manage")).await?;
    if let Some(ref st) = query.status {
        if !matches!(st.as_str(), "open" | "acknowledged" | "resolved") {
            return Err(ApiError::BadRequest("Invalid incident status."));
        }
    }
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM operations_incidents WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at \
         FROM operations_incidents WHERE 1=1",
    );
    if let Some(ref st) = query.status {
        count_qb.push(" AND status = ").push_bind(st);
        data_qb.push(" AND status = ").push_bind(st);
    }
    data_qb
        .push(" ORDER BY created_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<IncidentRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(Json(json!({
        "data": rows.into_iter().map(IncidentRow::into_json).collect::<Vec<_>>(),
        "meta": { "current_page": page, "last_page": last_page, "total": total }
    })))
}

#[derive(Deserialize)]
struct CreateIncidentInput {
    title: String,
    summary: String,
    severity: String,
    affected_services: Option<Vec<String>>,
}

const ALLOWED_SERVICES: &[&str] = &[
    "api",
    "database",
    "redis",
    "rabbitmq",
    "go_worker",
    "playback",
    "media_processing",
    "cdn",
    "drm",
];

async fn create_incident(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<CreateIncidentInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.incidents.manage")).await?;
    if input.title.trim().is_empty() || input.title.len() > 180 {
        return Err(ApiError::BadRequest("Invalid title."));
    }
    if input.summary.trim().is_empty() || input.summary.len() > 3000 {
        return Err(ApiError::BadRequest("Invalid summary."));
    }
    if !matches!(
        input.severity.as_str(),
        "low" | "medium" | "high" | "critical"
    ) {
        return Err(ApiError::BadRequest("Invalid severity."));
    }
    let mut services = Vec::new();
    if let Some(ref list) = input.affected_services {
        if list.len() > 10 {
            return Err(ApiError::BadRequest("Too many affected_services."));
        }
        for s in list {
            if !ALLOWED_SERVICES.contains(&s.as_str()) {
                return Err(ApiError::BadRequest(
                    "Unsupported service in affected_services.",
                ));
            }
            if !services.contains(s) {
                services.push(s.clone());
            }
        }
    }
    let services_json = serde_json::to_string(&services).unwrap_or_else(|_| "[]".to_owned());
    let req_id = request_id_from_headers(&headers);

    let mut tx = state.pool.begin().await?;
    let res = sqlx::query(
        "INSERT INTO operations_incidents \
         (title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at) \
         VALUES (?, ?, ?, 'open', ?, ?, NULL, NULL, NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&input.title)
    .bind(&input.summary)
    .bind(&input.severity)
    .bind(&services_json)
    .bind(admin.id)
    .execute(&mut *tx)
    .await?;
    let id = res.last_insert_id();
    record_audit(
        &mut tx,
        admin.id,
        "operations.incident.created",
        Some("operations_incident"),
        Some(&id.to_string()),
        &req_id,
        None,
        Some(json!({ "severity": input.severity, "status": "open" })),
    )
    .await?;
    let row: IncidentRow = sqlx::query_as(
        "SELECT id, title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at \
         FROM operations_incidents WHERE id = ?",
    )
    .bind(id)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": row.into_json() })),
    ))
}

#[derive(Deserialize)]
struct UpdateIncidentInput {
    status: Option<String>,
    assigned_to: Option<Option<u64>>,
    summary: Option<String>,
}

async fn update_incident(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(incident): Path<u64>,
    Json(input): Json<UpdateIncidentInput>,
) -> Result<Json<Value>, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.incidents.manage")).await?;
    if let Some(ref st) = input.status {
        if !matches!(st.as_str(), "acknowledged" | "resolved" | "open") {
            return Err(ApiError::BadRequest("Invalid status."));
        }
    }
    if let Some(ref sum) = input.summary {
        if sum.len() > 3000 {
            return Err(ApiError::BadRequest("Summary too long."));
        }
    }
    if let Some(Some(assignee_id)) = input.assigned_to {
        let exists: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM users WHERE id = ? AND status = 1 AND deleted_at IS NULL",
        )
        .bind(assignee_id)
        .fetch_one(&state.pool)
        .await?;
        if exists == 0 || !has_permission(&state.pool, assignee_id, "admin.access").await? {
            return Err(ApiError::BadRequest(
                "Incidents can only be assigned to active administrative accounts.",
            ));
        }
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let row: IncidentRow = sqlx::query_as(
        "SELECT id, title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at \
         FROM operations_incidents WHERE id = ? FOR UPDATE",
    )
    .bind(incident)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    if input.status.as_deref() == Some("acknowledged") && row.status == "resolved" {
        return Err(ApiError::Conflict(
            "Reopen a resolved incident before acknowledging it again.",
        ));
    }

    let new_status = input.status.clone().unwrap_or_else(|| row.status.clone());
    let new_assigned_to = match input.assigned_to {
        Some(v) => v,
        None => row.assigned_to,
    };
    let new_summary = input.summary.unwrap_or_else(|| row.summary.clone());

    let mut ack_at = row.acknowledged_at;
    let mut res_at = row.resolved_at;
    let mut res_by = row.resolved_by;
    let now = Utc::now().naive_utc();
    if input.status.as_deref() == Some("acknowledged") && ack_at.is_none() {
        ack_at = Some(now);
    }
    if input.status.as_deref() == Some("resolved") {
        res_at = Some(now);
        res_by = Some(admin.id);
    } else if input.status.as_deref() == Some("open") {
        res_at = None;
        res_by = None;
    }

    sqlx::query(
        "UPDATE operations_incidents \
         SET status = ?, assigned_to = ?, summary = ?, acknowledged_at = ?, resolved_at = ?, resolved_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&new_status)
    .bind(new_assigned_to)
    .bind(&new_summary)
    .bind(ack_at)
    .bind(res_at)
    .bind(res_by)
    .bind(incident)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "operations.incident.updated",
        Some("operations_incident"),
        Some(&incident.to_string()),
        &req_id,
        Some(json!({ "status": row.status, "assigned_to": row.assigned_to })),
        Some(json!({ "status": new_status, "assigned_to": new_assigned_to })),
    )
    .await?;

    let updated: IncidentRow = sqlx::query_as(
        "SELECT id, title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at \
         FROM operations_incidents WHERE id = ?",
    )
    .bind(incident)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "data": updated.into_json() })))
}

// ---------------------------------------------------------------------------
// Customer Support
// ---------------------------------------------------------------------------

async fn support_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    let open: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM support_tickets WHERE status NOT IN ('resolved', 'closed')",
    )
    .fetch_one(&state.pool)
    .await?;
    let unassigned: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM support_tickets WHERE assigned_to IS NULL AND status NOT IN ('resolved', 'closed')",
    )
    .fetch_one(&state.pool)
    .await?;
    let escalated: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM support_tickets WHERE status = 'escalated'")
            .fetch_one(&state.pool)
            .await?;
    let resolved_7d: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM support_tickets WHERE status = 'resolved' AND resolved_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)",
    )
    .fetch_one(&state.pool)
    .await?;
    let resolved_durations: Vec<i64> = sqlx::query_scalar(
        "SELECT TIMESTAMPDIFF(SECOND, created_at, resolved_at) FROM support_tickets WHERE resolved_at IS NOT NULL",
    )
    .fetch_all(&state.pool)
    .await?
    .into_iter()
    .filter(|&v| v > 0)
    .collect();
    let response_durations: Vec<i64> = sqlx::query_scalar(
        "SELECT TIMESTAMPDIFF(SECOND, created_at, first_response_at) FROM support_tickets WHERE first_response_at IS NOT NULL",
    )
    .fetch_all(&state.pool)
    .await?
    .into_iter()
    .filter(|&v| v > 0)
    .collect();

    Ok(Json(json!({
        "data": {
            "open_tickets": open,
            "unassigned_tickets": unassigned,
            "escalated_tickets": escalated,
            "resolved_last_7_days": resolved_7d,
            "median_resolution_seconds": median_i64(resolved_durations),
            "median_first_response_seconds": median_i64(response_durations),
        }
    })))
}

#[derive(Deserialize)]
struct CustomerSearchQuery {
    search: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct CustomerRow {
    id: u64,
    first_name: Option<String>,
    last_name: Option<String>,
    username: Option<String>,
    email: String,
    status: i8,
    is_banned: i8,
    created_at: Option<NaiveDateTime>,
    email_verified_at: Option<NaiveDateTime>,
    last_notification_seen: Option<NaiveDateTime>,
}

impl CustomerRow {
    fn display_name(&self) -> String {
        let full = format!(
            "{} {}",
            self.first_name.as_deref().unwrap_or(""),
            self.last_name.as_deref().unwrap_or("")
        )
        .trim()
        .to_owned();
        if !full.is_empty() {
            full
        } else if let Some(ref u) = self.username {
            u.clone()
        } else {
            self.email.clone()
        }
    }

    fn summary_json(&self) -> Value {
        json!({
            "id": self.id,
            "name": self.display_name(),
            "email": self.email,
            "status": self.status,
            "banned": self.is_banned != 0,
            "created_at": fmt_dt(self.created_at),
        })
    }
}

async fn find_customer(pool: &sqlx::MySqlPool, customer_id: u64) -> Result<CustomerRow, ApiError> {
    sqlx::query_as::<_, CustomerRow>(
        "SELECT u.id, u.first_name, u.last_name, u.username, u.email, u.status, u.is_banned, \
                u.created_at, u.email_verified_at, u.last_notification_seen \
         FROM users u \
         WHERE u.id = ? AND u.deleted_at IS NULL \
           AND NOT EXISTS (SELECT 1 FROM model_has_roles mr WHERE mr.model_id = u.id AND mr.model_type = ?) \
         LIMIT 1",
    )
    .bind(customer_id)
    .bind(USER_MORPH)
    .fetch_optional(pool)
    .await?
    .ok_or(ApiError::NotFound)
}

async fn support_customers(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<CustomerSearchQuery>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.accounts.view")).await?;
    let term = query.search.as_deref().unwrap_or("").trim().to_owned();
    if term.len() < 2 || term.len() > 120 {
        return Err(ApiError::BadRequest(
            "search must be between 2 and 120 characters.",
        ));
    }
    let per_page = query.per_page.unwrap_or(25).clamp(1, 50);
    let (page, _, offset) = pagination_bounds(query.page, Some(per_page), 25);
    let like = format!("%{term}%");
    let numeric_id: Option<u64> = term.parse::<u64>().ok();

    let mut count_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT COUNT(*) FROM users u WHERE u.deleted_at IS NULL \
         AND NOT EXISTS (SELECT 1 FROM model_has_roles mr WHERE mr.model_id = u.id AND mr.model_type = ",
    );
    count_qb.push_bind(USER_MORPH).push(") AND (");

    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT u.id, u.first_name, u.last_name, u.username, u.email, u.status, u.is_banned, \
                u.created_at, u.email_verified_at, u.last_notification_seen \
         FROM users u WHERE u.deleted_at IS NULL \
         AND NOT EXISTS (SELECT 1 FROM model_has_roles mr WHERE mr.model_id = u.id AND mr.model_type = ",
    );
    data_qb.push_bind(USER_MORPH).push(") AND (");

    if let Some(id_val) = numeric_id {
        count_qb.push("u.id = ").push_bind(id_val).push(" OR ");
        data_qb.push("u.id = ").push_bind(id_val).push(" OR ");
    }
    count_qb
        .push("u.email LIKE ")
        .push_bind(&like)
        .push(" OR u.username LIKE ")
        .push_bind(&like)
        .push(" OR u.first_name LIKE ")
        .push_bind(&like)
        .push(" OR u.last_name LIKE ")
        .push_bind(&like)
        .push(")");

    data_qb
        .push("u.email LIKE ")
        .push_bind(&like)
        .push(" OR u.username LIKE ")
        .push_bind(&like)
        .push(" OR u.first_name LIKE ")
        .push_bind(&like)
        .push(" OR u.last_name LIKE ")
        .push_bind(&like)
        .push(") ORDER BY u.id ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<CustomerRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let items: Vec<Value> = rows.iter().map(CustomerRow::summary_json).collect();

    let req_id = request_id_from_headers(&headers);
    let qhash = hex::encode(Sha256::digest(term.to_lowercase().as_bytes()));
    let mut conn = state.pool.acquire().await?;
    let _ = record_audit(
        &mut conn,
        admin.id,
        "support.customer.search",
        Some("customer_search"),
        None,
        &req_id,
        None,
        Some(json!({ "query_hash": qhash, "result_count": items.len() })),
    )
    .await;

    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;
    Ok(Json(json!({
        "data": items,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    })))
}

#[derive(FromRow)]
struct SubscriptionRow {
    id: u64,
    name: Option<String>,
    identifier: Option<String>,
    status: Option<String>,
    start_date: Option<NaiveDateTime>,
    end_date: Option<NaiveDateTime>,
    amount: Option<f64>,
    level: Option<i64>,
}

async fn support_customer_detail(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(customer): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.accounts.view")).await?;
    let user = find_customer(&state.pool, customer).await?;

    let mut customer_obj = user.summary_json();
    if let Some(map) = customer_obj.as_object_mut() {
        map.insert(
            "email_verified_at".to_owned(),
            json!(fmt_dt(user.email_verified_at)),
        );
        map.insert(
            "last_notification_seen".to_owned(),
            json!(fmt_dt(user.last_notification_seen)),
        );
    }

    let mut data = json!({ "customer": customer_obj });
    let include_subs = has_permission(&state.pool, admin.id, "subscriptions.view").await?;
    if include_subs {
        let subs: Vec<SubscriptionRow> = sqlx::query_as(
            "SELECT id, name, identifier, status, start_date, end_date, amount, level \
             FROM subscriptions WHERE user_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 20",
        )
        .bind(customer)
        .fetch_all(&state.pool)
        .await?;
        let subs_json: Vec<Value> = subs
            .into_iter()
            .map(|s| {
                json!({
                    "id": s.id,
                    "name": s.name,
                    "identifier": s.identifier,
                    "status": s.status,
                    "start_date": fmt_dt(s.start_date),
                    "end_date": fmt_dt(s.end_date),
                    "amount": s.amount,
                    "level": s.level,
                })
            })
            .collect();
        data.as_object_mut()
            .unwrap()
            .insert("subscriptions".to_owned(), json!(subs_json));
    }

    let req_id = request_id_from_headers(&headers);
    let mut conn = state.pool.acquire().await?;
    let _ = record_audit(
        &mut conn,
        admin.id,
        "support.customer.viewed",
        Some("customer"),
        Some(&customer.to_string()),
        &req_id,
        None,
        Some(json!({ "subscriptions_included": include_subs })),
    )
    .await;

    Ok(Json(json!({ "data": data })))
}

#[derive(FromRow)]
struct VerifiedPaymentRow {
    id: u64,
    gateway: String,
    provider_reference: String,
    purchase_type: String,
    purchase_id: u64,
    amount_minor: i64,
    currency: String,
    fulfilled_at: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
struct LegacySubTxRow {
    id: u64,
    subscriptions_id: Option<u64>,
    payment_type: Option<String>,
    transaction_id: Option<String>,
    amount: Option<f64>,
    currency_code: Option<String>,
    payment_status: Option<String>,
    created_at: Option<NaiveDateTime>,
}

async fn support_customer_payments(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(customer): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.payments.view")).await?;
    find_customer(&state.pool, customer).await?;

    let verified: Vec<VerifiedPaymentRow> = sqlx::query_as(
        "SELECT id, gateway, provider_reference, purchase_type, purchase_id, amount_minor, currency, fulfilled_at, created_at \
         FROM verified_payments WHERE user_id = ? ORDER BY id DESC LIMIT 50",
    )
    .bind(customer)
    .fetch_all(&state.pool)
    .await?;

    let mut payments: Vec<(Option<NaiveDateTime>, Value)> = verified
        .into_iter()
        .map(|p| {
            let created = p.created_at;
            let val = json!({
                "id": p.id,
                "source": "verified_payment",
                "gateway": p.gateway,
                "reference": mask_reference(&p.provider_reference),
                "purchase_type": p.purchase_type,
                "purchase_id": p.purchase_id,
                "amount_minor": p.amount_minor,
                "currency": p.currency,
                "status": if p.fulfilled_at.is_some() { "fulfilled" } else { "verified" },
                "created_at": fmt_dt(created),
            });
            (created, val)
        })
        .collect();

    if has_permission(&state.pool, admin.id, "subscriptions.view").await? {
        let legacy: Vec<LegacySubTxRow> = sqlx::query_as(
            "SELECT id, subscriptions_id, payment_type, transaction_id, amount, currency_code, payment_status, created_at \
             FROM subscriptions_transactions WHERE user_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 50",
        )
        .bind(customer)
        .fetch_all(&state.pool)
        .await?;
        for p in legacy {
            let created = p.created_at;
            let val = json!({
                "id": p.id,
                "source": "subscription_transaction",
                "gateway": p.payment_type.filter(|s| !s.is_empty()).unwrap_or_else(|| "unknown".to_owned()),
                "reference": p.transaction_id.map(|t| mask_reference(&t)),
                "purchase_type": "subscription",
                "purchase_id": p.subscriptions_id,
                "amount_minor": (p.amount.unwrap_or(0.0) * 100.0).round() as i64,
                "currency": p.currency_code.filter(|s| !s.is_empty()).unwrap_or_else(|| "USD".to_owned()),
                "status": p.payment_status.filter(|s| !s.is_empty()).unwrap_or_else(|| "unknown".to_owned()),
                "created_at": fmt_dt(created),
            });
            payments.push((created, val));
        }
        payments.sort_by(|a, b| b.0.cmp(&a.0));
    }

    let items: Vec<Value> = payments.into_iter().map(|(_, v)| v).collect();
    let req_id = request_id_from_headers(&headers);
    let mut conn = state.pool.acquire().await?;
    let _ = record_audit(
        &mut conn,
        admin.id,
        "support.customer.payments_viewed",
        Some("customer"),
        Some(&customer.to_string()),
        &req_id,
        None,
        Some(json!({ "payment_count": items.len(), "masked": true })),
    )
    .await;

    Ok(Json(json!({ "data": items })))
}

#[derive(FromRow)]
struct DeviceRow {
    id: u64,
    device_name: Option<String>,
    platform: Option<String>,
    active_profile: Option<String>,
    session_id: Option<String>,
    last_activity: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
}

async fn support_customer_devices(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(customer): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.devices.view")).await?;
    find_customer(&state.pool, customer).await?;

    let rows: Vec<DeviceRow> = sqlx::query_as(
        "SELECT id, device_name, platform, active_profile, session_id, last_activity, created_at \
         FROM devices WHERE user_id = ? AND deleted_at IS NULL ORDER BY last_activity DESC LIMIT 100",
    )
    .bind(customer)
    .fetch_all(&state.pool)
    .await?;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|d| {
            json!({
                "id": d.id,
                "device_name": d.device_name,
                "platform": d.platform,
                "active_profile": d.active_profile,
                "session_active": d.session_id.as_ref().is_some_and(|s| !s.is_empty()),
                "last_activity": fmt_dt(d.last_activity),
                "created_at": fmt_dt(d.created_at),
            })
        })
        .collect();

    let req_id = request_id_from_headers(&headers);
    let mut conn = state.pool.acquire().await?;
    let _ = record_audit(
        &mut conn,
        admin.id,
        "support.customer.devices_viewed",
        Some("customer"),
        Some(&customer.to_string()),
        &req_id,
        None,
        Some(json!({ "device_count": items.len() })),
    )
    .await;

    Ok(Json(json!({ "data": items })))
}

#[derive(FromRow)]
struct PlaybackSessionRow {
    id: u64,
    session_id: String,
    profile_id: Option<u64>,
    content_id: Option<String>,
    content_type: Option<String>,
    last_heartbeat_at: Option<NaiveDateTime>,
    expires_at: Option<NaiveDateTime>,
    ended_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
struct PlaybackDiagRow {
    id: u64,
    session_id: Option<String>,
    event_code: String,
    content_type: Option<String>,
    content_id: Option<String>,
    occurred_at: Option<NaiveDateTime>,
}

async fn support_customer_playback(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(customer): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.playback.view")).await?;
    find_customer(&state.pool, customer).await?;

    let sessions: Vec<PlaybackSessionRow> = sqlx::query_as(
        "SELECT id, session_id, profile_id, CAST(content_id AS CHAR) AS content_id, content_type, last_heartbeat_at, expires_at, ended_at \
         FROM playback_sessions WHERE user_id = ? ORDER BY updated_at DESC LIMIT 50",
    )
    .bind(customer)
    .fetch_all(&state.pool)
    .await?;

    let events: Vec<PlaybackDiagRow> = sqlx::query_as(
        "SELECT id, session_id, event_code, content_type, CAST(content_id AS CHAR) AS content_id, occurred_at \
         FROM playback_diagnostic_events WHERE user_id = ? ORDER BY occurred_at DESC LIMIT 100",
    )
    .bind(customer)
    .fetch_all(&state.pool)
    .await?;

    let sessions_json: Vec<Value> = sessions
        .iter()
        .map(|s| {
            json!({
                "id": s.id,
                "session_reference": s.session_id.chars().take(8).collect::<String>(),
                "profile_id": s.profile_id,
                "content_id": s.content_id,
                "content_type": s.content_type,
                "last_heartbeat_at": fmt_dt(s.last_heartbeat_at),
                "expires_at": fmt_dt(s.expires_at),
                "ended_at": fmt_dt(s.ended_at),
            })
        })
        .collect();

    let events_json: Vec<Value> = events
        .iter()
        .map(|e| {
            json!({
                "id": e.id,
                "session_reference": e.session_id.as_ref().map(|s| s.chars().take(8).collect::<String>()),
                "event_code": e.event_code,
                "content_type": e.content_type,
                "content_id": e.content_id,
                "occurred_at": fmt_dt(e.occurred_at),
            })
        })
        .collect();

    let req_id = request_id_from_headers(&headers);
    let mut conn = state.pool.acquire().await?;
    let _ = record_audit(
        &mut conn,
        admin.id,
        "support.customer.playback_viewed",
        Some("customer"),
        Some(&customer.to_string()),
        &req_id,
        None,
        Some(json!({ "session_count": sessions.len(), "event_count": events.len() })),
    )
    .await;

    Ok(Json(
        json!({ "data": { "sessions": sessions_json, "events": events_json } }),
    ))
}

async fn revoke_playback_session(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((customer, session)): Path<(u64, u64)>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.sessions.revoke")).await?;
    find_customer(&state.pool, customer).await?;

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let ended_at: Option<Option<NaiveDateTime>> = sqlx::query_scalar(
        "SELECT ended_at FROM playback_sessions WHERE user_id = ? AND id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(customer)
    .bind(session)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(ended_opt) = ended_at else {
        return Err(ApiError::NotFound);
    };
    let was_active = ended_opt.is_none();
    if was_active {
        sqlx::query(
            "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(session)
        .execute(&mut *tx)
        .await?;
    }
    record_audit(
        &mut tx,
        admin.id,
        "support.playback_session.revoked",
        Some("playback_session"),
        Some(&session.to_string()),
        &req_id,
        Some(json!({ "ended": !was_active })),
        Some(json!({ "ended": true, "customer_id": customer })),
    )
    .await?;
    tx.commit().await?;

    Ok(Json(
        json!({ "data": { "session_id": session, "revoked": was_active } }),
    ))
}

async fn revoke_device_session(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((customer, device)): Path<(u64, u64)>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.sessions.revoke")).await?;
    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;

    let row: Option<(Option<u64>, Option<String>)> = sqlx::query_as(
        "SELECT sanctum_token_id, session_id FROM devices WHERE user_id = ? AND id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
    )
    .bind(customer)
    .bind(device)
    .fetch_optional(&mut *tx)
    .await?;

    let Some((token_id, session_id)) = row else {
        return Err(ApiError::NotFound);
    };

    if let Some(tid) = token_id {
        sqlx::query(
            "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
             WHERE user_id = ? AND device_token_id = ? AND ended_at IS NULL",
        )
        .bind(customer)
        .bind(tid)
        .execute(&mut *tx)
        .await?;
        sqlx::query("DELETE FROM personal_access_tokens WHERE id = ?")
            .bind(tid)
            .execute(&mut *tx)
            .await?;
    }
    sqlx::query("UPDATE devices SET sanctum_token_id = NULL, session_id = NULL WHERE id = ?")
        .bind(device)
        .execute(&mut *tx)
        .await?;

    record_audit(
        &mut tx,
        admin.id,
        "support.device_session.revoked",
        Some("device"),
        Some(&device.to_string()),
        &req_id,
        Some(json!({ "session_active": session_id.is_some() })),
        Some(json!({ "session_active": false })),
    )
    .await?;
    tx.commit().await?;

    Ok(Json(
        json!({ "data": { "device_id": device, "revoked": token_id.is_some() } }),
    ))
}

#[derive(Deserialize)]
struct TicketsQuery {
    search: Option<String>,
    status: Option<String>,
    priority: Option<String>,
    category: Option<String>,
    assigned_to: Option<String>,
    escalated: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct TicketListRow {
    id: u64,
    public_id: String,
    customer_id: u64,
    subject: String,
    category: String,
    priority: String,
    status: String,
    escalation_target: Option<String>,
    assigned_to: Option<u64>,
    created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
struct TicketFullRow {
    id: u64,
    public_id: String,
    customer_id: u64,
    created_by: Option<u64>,
    assigned_to: Option<u64>,
    subject: String,
    description: String,
    category: String,
    priority: String,
    status: String,
    escalation_target: Option<String>,
    first_response_at: Option<NaiveDateTime>,
    resolved_at: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

impl TicketFullRow {
    fn into_json(self) -> Value {
        json!({
            "id": self.id,
            "public_id": self.public_id,
            "customer_id": self.customer_id,
            "created_by": self.created_by,
            "assigned_to": self.assigned_to,
            "subject": self.subject,
            "description": self.description,
            "category": self.category,
            "priority": self.priority,
            "status": self.status,
            "escalation_target": self.escalation_target,
            "first_response_at": fmt_dt(self.first_response_at),
            "resolved_at": fmt_dt(self.resolved_at),
            "created_at": fmt_dt(self.created_at),
            "updated_at": fmt_dt(self.updated_at),
        })
    }
}

async fn support_tickets(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<TicketsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    if let Some(ref st) = query.status {
        if !matches!(
            st.as_str(),
            "open" | "in_progress" | "waiting_customer" | "escalated" | "resolved" | "closed"
        ) {
            return Err(ApiError::BadRequest("Invalid ticket status."));
        }
    }
    if let Some(ref pr) = query.priority {
        if !matches!(pr.as_str(), "low" | "normal" | "high" | "urgent") {
            return Err(ApiError::BadRequest("Invalid priority."));
        }
    }
    if let Some(ref cat) = query.category {
        if !matches!(
            cat.as_str(),
            "account" | "billing" | "playback" | "device" | "subscription" | "general"
        ) {
            return Err(ApiError::BadRequest("Invalid category."));
        }
    }

    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM support_tickets WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, public_id, customer_id, subject, category, priority, status, escalation_target, assigned_to, created_at \
         FROM support_tickets WHERE 1=1",
    );

    if let Some(ref s) = query.search {
        let term = s.trim();
        if !term.is_empty() {
            let like = format!("%{term}%");
            count_qb.push(" AND (");
            data_qb.push(" AND (");
            if let Ok(num) = term.parse::<u64>() {
                count_qb
                    .push("id = ")
                    .push_bind(num)
                    .push(" OR customer_id = ")
                    .push_bind(num)
                    .push(" OR ");
                data_qb
                    .push("id = ")
                    .push_bind(num)
                    .push(" OR customer_id = ")
                    .push_bind(num)
                    .push(" OR ");
            }
            count_qb
                .push("subject LIKE ")
                .push_bind(like.clone())
                .push(" OR public_id LIKE ")
                .push_bind(like.clone())
                .push(")");
            data_qb
                .push("subject LIKE ")
                .push_bind(like.clone())
                .push(" OR public_id LIKE ")
                .push_bind(like)
                .push(")");
        }
    }
    if let Some(ref st) = query.status {
        count_qb.push(" AND status = ").push_bind(st);
        data_qb.push(" AND status = ").push_bind(st);
    }
    if let Some(ref pr) = query.priority {
        count_qb.push(" AND priority = ").push_bind(pr);
        data_qb.push(" AND priority = ").push_bind(pr);
    }
    if let Some(ref cat) = query.category {
        count_qb.push(" AND category = ").push_bind(cat);
        data_qb.push(" AND category = ").push_bind(cat);
    }
    if let Some(ref a) = query.assigned_to {
        if a == "unassigned" {
            count_qb.push(" AND assigned_to IS NULL");
            data_qb.push(" AND assigned_to IS NULL");
        } else if let Ok(uid) = a.parse::<u64>() {
            count_qb.push(" AND assigned_to = ").push_bind(uid);
            data_qb.push(" AND assigned_to = ").push_bind(uid);
        } else {
            return Err(ApiError::BadRequest("Invalid assigned_to filter."));
        }
    }
    if let Some(ref esc) = query.escalated {
        if esc == "1" {
            count_qb.push(" AND escalation_target IS NOT NULL");
            data_qb.push(" AND escalation_target IS NOT NULL");
        } else if esc == "0" {
            count_qb.push(" AND escalation_target IS NULL");
            data_qb.push(" AND escalation_target IS NULL");
        } else {
            return Err(ApiError::BadRequest("Invalid escalated filter."));
        }
    }

    data_qb
        .push(" ORDER BY created_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(&state.pool).await?;
    let rows: Vec<TicketListRow> = data_qb.build_query_as().fetch_all(&state.pool).await?;
    let items: Vec<Value> = rows
        .into_iter()
        .map(|t| {
            json!({
                "id": t.id,
                "public_id": t.public_id,
                "customer_id": t.customer_id,
                "subject": t.subject,
                "category": t.category,
                "priority": t.priority,
                "status": t.status,
                "escalation_target": t.escalation_target,
                "assigned_to": t.assigned_to,
                "created_at": fmt_dt(t.created_at),
            })
        })
        .collect();
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(Json(json!({
        "data": items,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    })))
}

#[derive(FromRow)]
struct AssigneeRow {
    id: u64,
    first_name: Option<String>,
    last_name: Option<String>,
    username: Option<String>,
    email: String,
}

async fn support_assignees(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    let rows: Vec<AssigneeRow> = sqlx::query_as(
        "SELECT DISTINCT u.id, u.first_name, u.last_name, u.username, u.email \
         FROM users u \
         WHERE u.status = 1 AND u.deleted_at IS NULL \
           AND ( \
             EXISTS ( \
               SELECT 1 FROM model_has_permissions mp \
               JOIN permissions p ON p.id = mp.permission_id \
               WHERE mp.model_id = u.id AND mp.model_type = ? AND p.name = 'support.tickets.manage' AND p.guard_name = 'web' \
             ) \
             OR EXISTS ( \
               SELECT 1 FROM model_has_roles mr \
               JOIN roles r ON r.id = mr.role_id AND r.is_active = 1 \
               JOIN role_has_permissions rp ON rp.role_id = r.id \
               JOIN permissions p ON p.id = rp.permission_id \
               WHERE mr.model_id = u.id AND mr.model_type = ? AND p.name = 'support.tickets.manage' AND p.guard_name = 'web' \
             ) \
           ) \
         ORDER BY u.id ASC",
    )
    .bind(USER_MORPH)
    .bind(USER_MORPH)
    .fetch_all(&state.pool)
    .await?;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|u| {
            let full = format!(
                "{} {}",
                u.first_name.as_deref().unwrap_or(""),
                u.last_name.as_deref().unwrap_or("")
            )
            .trim()
            .to_owned();
            let name = if !full.is_empty() {
                full
            } else {
                u.username.unwrap_or_else(|| u.email.clone())
            };
            json!({ "id": u.id, "name": name, "email": u.email })
        })
        .collect();

    Ok(Json(json!({ "data": items })))
}

#[derive(Deserialize)]
struct CreateTicketInput {
    customer_id: u64,
    subject: String,
    description: String,
    category: Option<String>,
    priority: Option<String>,
    assigned_to: Option<u64>,
}

async fn create_support_ticket(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<CreateTicketInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    if input.subject.trim().is_empty() || input.subject.len() > 180 {
        return Err(ApiError::BadRequest("Invalid subject."));
    }
    if input.description.trim().is_empty() || input.description.len() > 10000 {
        return Err(ApiError::BadRequest("Invalid description."));
    }
    let category = input.category.unwrap_or_else(|| "general".to_owned());
    if !matches!(
        category.as_str(),
        "account" | "billing" | "playback" | "device" | "subscription" | "general"
    ) {
        return Err(ApiError::BadRequest("Invalid category."));
    }
    let priority = input.priority.unwrap_or_else(|| "normal".to_owned());
    if !matches!(priority.as_str(), "low" | "normal" | "high" | "urgent") {
        return Err(ApiError::BadRequest("Invalid priority."));
    }

    find_customer(&state.pool, input.customer_id).await?;
    if let Some(assignee_id) = input.assigned_to {
        if !has_permission(&state.pool, assignee_id, "support.tickets.manage").await? {
            return Err(ApiError::BadRequest(
                "Assignee must have support ticket access.",
            ));
        }
    }

    let req_id = request_id_from_headers(&headers);
    let public_id = Uuid::new_v4().to_string();
    let mut tx = state.pool.begin().await?;
    let res = sqlx::query(
        "INSERT INTO support_tickets \
         (public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&public_id)
    .bind(input.customer_id)
    .bind(admin.id)
    .bind(input.assigned_to)
    .bind(input.subject.trim())
    .bind(input.description.trim())
    .bind(&category)
    .bind(&priority)
    .execute(&mut *tx)
    .await?;
    let id = res.last_insert_id();

    record_audit(
        &mut tx,
        admin.id,
        "support.ticket.created",
        Some("support_ticket"),
        Some(&id.to_string()),
        &req_id,
        None,
        Some(json!({ "customer_id": input.customer_id, "status": "open" })),
    )
    .await?;

    let row: TicketFullRow = sqlx::query_as(
        "SELECT id, public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, escalation_target, first_response_at, resolved_at, created_at, updated_at \
         FROM support_tickets WHERE id = ?",
    )
    .bind(id)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": row.into_json() })),
    ))
}

#[derive(FromRow)]
struct TicketNoteRow {
    id: u64,
    author_id: Option<u64>,
    note: String,
    is_internal: i8,
    created_at: Option<NaiveDateTime>,
}

async fn show_support_ticket(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(ticket): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    let row: TicketFullRow = sqlx::query_as(
        "SELECT id, public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, escalation_target, first_response_at, resolved_at, created_at, updated_at \
         FROM support_tickets WHERE id = ? LIMIT 1",
    )
    .bind(ticket)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    let notes: Vec<TicketNoteRow> = sqlx::query_as(
        "SELECT id, author_id, note, is_internal, created_at FROM support_ticket_notes WHERE ticket_id = ? ORDER BY id ASC",
    )
    .bind(ticket)
    .fetch_all(&state.pool)
    .await?;

    let notes_json: Vec<Value> = notes
        .into_iter()
        .map(|n| {
            json!({
                "id": n.id,
                "author_id": n.author_id,
                "note": n.note,
                "is_internal": n.is_internal != 0,
                "created_at": fmt_dt(n.created_at),
            })
        })
        .collect();

    let req_id = request_id_from_headers(&headers);
    let mut conn = state.pool.acquire().await?;
    let _ = record_audit(
        &mut conn,
        admin.id,
        "support.ticket.viewed",
        Some("support_ticket"),
        Some(&ticket.to_string()),
        &req_id,
        None,
        Some(json!({ "note_count": notes_json.len() })),
    )
    .await;

    let mut payload = row.into_json();
    payload
        .as_object_mut()
        .unwrap()
        .insert("notes".to_owned(), json!(notes_json));

    Ok(Json(json!({ "data": payload })))
}

#[derive(Deserialize)]
struct UpdateTicketInput {
    status: Option<String>,
    priority: Option<String>,
    assigned_to: Option<Option<u64>>,
}

async fn update_support_ticket(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(ticket): Path<u64>,
    Json(input): Json<UpdateTicketInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    if input.status.is_none() && input.priority.is_none() && input.assigned_to.is_none() {
        return Err(ApiError::BadRequest("No fields provided for update."));
    }
    if let Some(ref st) = input.status {
        if !matches!(
            st.as_str(),
            "open" | "in_progress" | "waiting_customer" | "escalated" | "resolved" | "closed"
        ) {
            return Err(ApiError::BadRequest("Invalid status."));
        }
    }
    if let Some(ref pr) = input.priority {
        if !matches!(pr.as_str(), "low" | "normal" | "high" | "urgent") {
            return Err(ApiError::BadRequest("Invalid priority."));
        }
    }
    if let Some(Some(assignee_id)) = input.assigned_to {
        if !has_permission(&state.pool, assignee_id, "support.tickets.manage").await? {
            return Err(ApiError::BadRequest(
                "Assignee must have support ticket access.",
            ));
        }
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let row: TicketFullRow = sqlx::query_as(
        "SELECT id, public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, escalation_target, first_response_at, resolved_at, created_at, updated_at \
         FROM support_tickets WHERE id = ? FOR UPDATE",
    )
    .bind(ticket)
    .fetch_optional(&mut *tx)
    .await?
    .ok_or(ApiError::NotFound)?;

    let before =
        json!({ "status": row.status, "priority": row.priority, "assigned_to": row.assigned_to });
    let new_status = input.status.clone().unwrap_or(row.status);
    let new_priority = input.priority.unwrap_or(row.priority);
    let new_assigned_to = match input.assigned_to {
        Some(v) => v,
        None => row.assigned_to,
    };
    let resolved_at = if let Some(ref st) = input.status {
        if st == "resolved" {
            Some(Utc::now().naive_utc())
        } else {
            None
        }
    } else {
        row.resolved_at
    };

    sqlx::query(
        "UPDATE support_tickets SET status = ?, priority = ?, assigned_to = ?, resolved_at = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(&new_status)
    .bind(&new_priority)
    .bind(new_assigned_to)
    .bind(resolved_at)
    .bind(ticket)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "support.ticket.updated",
        Some("support_ticket"),
        Some(&ticket.to_string()),
        &req_id,
        Some(before),
        Some(json!({ "status": new_status, "priority": new_priority, "assigned_to": new_assigned_to })),
    )
    .await?;

    let updated: TicketFullRow = sqlx::query_as(
        "SELECT id, public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, escalation_target, first_response_at, resolved_at, created_at, updated_at \
         FROM support_tickets WHERE id = ?",
    )
    .bind(ticket)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "data": updated.into_json() })))
}

#[derive(Deserialize)]
struct AddNoteInput {
    note: String,
}

async fn add_ticket_note(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(ticket): Path<u64>,
    Json(input): Json<AddNoteInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    if input.note.trim().is_empty() || input.note.len() > 10000 {
        return Err(ApiError::BadRequest("Invalid note."));
    }
    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;

    let first_response_at: Option<Option<NaiveDateTime>> = sqlx::query_scalar(
        "SELECT first_response_at FROM support_tickets WHERE id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ticket)
    .fetch_optional(&mut *tx)
    .await?;
    let Some(first_resp) = first_response_at else {
        return Err(ApiError::NotFound);
    };

    let res = sqlx::query(
        "INSERT INTO support_ticket_notes (ticket_id, author_id, note, is_internal, created_at, updated_at) \
         VALUES (?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ticket)
    .bind(admin.id)
    .bind(input.note.trim())
    .execute(&mut *tx)
    .await?;
    let note_id = res.last_insert_id();

    if first_resp.is_none() {
        sqlx::query(
            "UPDATE support_tickets SET first_response_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(ticket)
        .execute(&mut *tx)
        .await?;
    }

    record_audit(
        &mut tx,
        admin.id,
        "support.ticket.note_added",
        Some("support_ticket"),
        Some(&ticket.to_string()),
        &req_id,
        None,
        Some(json!({ "note_id": note_id, "internal": true })),
    )
    .await?;

    let note: TicketNoteRow = sqlx::query_as(
        "SELECT id, author_id, note, is_internal, created_at FROM support_ticket_notes WHERE id = ?",
    )
    .bind(note_id)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": {
                "id": note.id,
                "author_id": note.author_id,
                "note": note.note,
                "is_internal": note.is_internal != 0,
                "created_at": fmt_dt(note.created_at),
            }
        })),
    ))
}

#[derive(Deserialize)]
struct EscalateInput {
    target: String,
    reason: String,
}

async fn escalate_ticket(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(ticket): Path<u64>,
    Json(input): Json<EscalateInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    if !matches!(input.target.as_str(), "finance" | "technical_operations") {
        return Err(ApiError::BadRequest("Invalid escalation target."));
    }
    if input.reason.trim().is_empty() || input.reason.len() > 2000 {
        return Err(ApiError::BadRequest("Invalid escalation reason."));
    }

    let req_id = request_id_from_headers(&headers);
    let mut tx = state.pool.begin().await?;
    let prev_target: Option<Option<String>> = sqlx::query_scalar(
        "SELECT escalation_target FROM support_tickets WHERE id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ticket)
    .fetch_optional(&mut *tx)
    .await?;
    let Some(prev_target) = prev_target else {
        return Err(ApiError::NotFound);
    };

    sqlx::query(
        "UPDATE support_tickets SET escalation_target = ?, status = 'escalated', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(&input.target)
    .bind(ticket)
    .execute(&mut *tx)
    .await?;

    let note_body = format!("[Escalation to {}] {}", input.target, input.reason.trim());
    sqlx::query(
        "INSERT INTO support_ticket_notes (ticket_id, author_id, note, is_internal, created_at, updated_at) \
         VALUES (?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ticket)
    .bind(admin.id)
    .bind(&note_body)
    .execute(&mut *tx)
    .await?;

    record_audit(
        &mut tx,
        admin.id,
        "support.ticket.escalated",
        Some("support_ticket"),
        Some(&ticket.to_string()),
        &req_id,
        Some(json!({ "target": prev_target })),
        Some(json!({ "target": input.target })),
    )
    .await?;

    let updated: TicketFullRow = sqlx::query_as(
        "SELECT id, public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, escalation_target, first_response_at, resolved_at, created_at, updated_at \
         FROM support_tickets WHERE id = ?",
    )
    .bind(ticket)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok(Json(json!({ "data": updated.into_json() })))
}
