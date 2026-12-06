use std::collections::HashMap;

use chrono::{NaiveDateTime, Utc};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::MySqlPool;
use uuid::Uuid;

use crate::{
    shared::{has_permission, pagination_bounds},
    ApiError,
};

use super::{
    models::{
        fmt_dt, AddNoteInput, CreateIncidentInput, CreateTicketInput, CustomerSearchQuery,
        EscalateInput, IncidentsQuery, JobsQuery, LogsQuery, TicketsQuery, UpdateIncidentInput,
        UpdateTicketInput, VisitorEventInput, ALLOWED_SERVICES, RETRYABLE_JOBS, VISITOR_EVENTS,
    },
    repository,
};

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

fn class_basename(fqcn: &str) -> &str {
    fqcn.rsplit('\\').next().unwrap_or(fqcn)
}

pub async fn record_visitor_event(
    pool: &MySqlPool,
    input: VisitorEventInput,
) -> Result<Value, ApiError> {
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
        let session = repository::find_playback_session_content(pool, psid).await?;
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

    repository::insert_visitor_event(pool, &input).await?;
    Ok(json!({ "data": { "recorded": true } }))
}

pub async fn operations_overview(pool: &MySqlPool) -> Result<Value, ApiError> {
    let db_ok = repository::check_db_ok(pool).await;
    let failed_jobs = repository::count_failed_jobs(pool).await;
    let queued_jobs = repository::count_queued_jobs(pool).await;

    Ok(json!({
        "data": {
            "application": "ok",
            "database": if db_ok { "ok" } else { "unavailable" },
            "failed_jobs": failed_jobs,
            "queued_jobs": queued_jobs,
        }
    }))
}

pub async fn operations_health(pool: &MySqlPool) -> Result<Value, ApiError> {
    let db_ok = repository::check_db_ok(pool).await;

    let mut media_counts = HashMap::new();
    let mut media_status = "not_configured";
    if let Some((rows, stale)) = repository::fetch_media_job_counts(pool).await? {
        for (st, cnt) in rows {
            media_counts.insert(st, cnt);
        }
        media_counts.insert("stale_processing".to_owned(), stale);
        media_status = if stale > 0 { "degraded" } else { "ok" };
    }

    let queued = repository::count_unreserved_jobs(pool).await;
    let reserved = repository::count_reserved_jobs(pool).await;
    let failed = repository::count_failed_jobs(pool).await;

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

    Ok(json!({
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
    }))
}

pub async fn operations_playback(pool: &MySqlPool) -> Result<Value, ApiError> {
    if !repository::table_exists(pool, "playback_diagnostic_events").await {
        return Ok(json!({ "data": { "window_hours": 24, "events": [] } }));
    }
    let rows = repository::fetch_playback_diag_counts_24h(pool).await?;
    let events: Vec<Value> = rows
        .into_iter()
        .map(|(event_code, event_count)| json!({ "event_code": event_code, "event_count": event_count }))
        .collect();
    Ok(json!({ "data": { "window_hours": 24, "events": events } }))
}

pub async fn operations_logs(pool: &MySqlPool, query: LogsQuery) -> Result<Value, ApiError> {
    if !repository::table_exists(pool, "operations_events").await {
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
    let (total, rows) = repository::list_operations_events_paginated(
        pool,
        query.severity.as_deref(),
        per_page,
        offset,
    )
    .await?;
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

    Ok(json!({
        "data": data,
        "meta": { "current_page": page, "last_page": last_page, "total": total }
    }))
}

pub async fn operations_jobs(pool: &MySqlPool, query: JobsQuery) -> Result<Value, ApiError> {
    if !repository::table_exists(pool, "failed_jobs").await {
        return Err(ApiError::BadRequest(
            "Failed job storage is not configured.",
        ));
    }
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let (total, rows) = repository::list_failed_jobs_paginated(pool, per_page, offset).await?;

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

    Ok(json!({
        "data": items,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

pub async fn retry_job(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    job: &str,
) -> Result<Value, ApiError> {
    if !repository::table_exists(pool, "failed_jobs").await {
        return Err(ApiError::BadRequest(
            "Failed job storage is not configured.",
        ));
    }
    let mut tx = pool.begin().await?;
    let record = repository::find_failed_job_for_update_tx(&mut tx, job)
        .await?
        .ok_or(ApiError::NotFound)?;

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
    if repository::table_exists(pool, "jobs").await {
        let now_ts = Utc::now().timestamp();
        repository::requeue_job_tx(&mut tx, &record.queue, &record.payload, now_ts).await?;
    }
    repository::delete_failed_job_tx(&mut tx, record.id).await?;

    let job_type = class_basename(cmd_name).to_owned();
    repository::record_audit(
        &mut tx,
        admin_id,
        "operations.job.retry_requested",
        Some("failed_job"),
        Some(&id_str),
        req_id,
        Some(json!({ "job_type": job_type })),
        Some(json!({ "status": "queued" })),
    )
    .await?;
    tx.commit().await?;

    Ok(json!({
        "data": { "id": id_str, "job_type": job_type, "status": "queued" }
    }))
}

pub async fn list_incidents(pool: &MySqlPool, query: IncidentsQuery) -> Result<Value, ApiError> {
    if let Some(ref st) = query.status {
        if !matches!(st.as_str(), "open" | "acknowledged" | "resolved") {
            return Err(ApiError::BadRequest("Invalid incident status."));
        }
    }
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let (total, rows) =
        repository::list_incidents_paginated(pool, query.status.as_deref(), per_page, offset)
            .await?;
    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;

    Ok(json!({
        "data": rows.into_iter().map(|r| r.into_json()).collect::<Vec<_>>(),
        "meta": { "current_page": page, "last_page": last_page, "total": total }
    }))
}

pub async fn create_incident(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    input: CreateIncidentInput,
) -> Result<Value, ApiError> {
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

    let mut tx = pool.begin().await?;
    let id = repository::insert_incident_tx(
        &mut tx,
        &input.title,
        &input.summary,
        &input.severity,
        &services_json,
        admin_id,
    )
    .await?;
    repository::record_audit(
        &mut tx,
        admin_id,
        "operations.incident.created",
        Some("operations_incident"),
        Some(&id.to_string()),
        req_id,
        None,
        Some(json!({ "severity": input.severity, "status": "open" })),
    )
    .await?;
    let row = repository::fetch_incident_by_id_tx(&mut tx, id).await?;
    tx.commit().await?;

    Ok(json!({ "data": row.into_json() }))
}

pub async fn update_incident(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    incident: u64,
    input: UpdateIncidentInput,
) -> Result<Value, ApiError> {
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
        let exists = repository::count_active_user(pool, assignee_id).await?;
        if exists == 0 || !has_permission(pool, assignee_id, "admin.access").await? {
            return Err(ApiError::BadRequest(
                "Incidents can only be assigned to active administrative accounts.",
            ));
        }
    }

    let mut tx = pool.begin().await?;
    let row = repository::lock_incident_tx(&mut tx, incident)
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
        res_by = Some(admin_id);
    } else if input.status.as_deref() == Some("open") {
        res_at = None;
        res_by = None;
    }

    repository::update_incident_tx(
        &mut tx,
        incident,
        &new_status,
        new_assigned_to,
        &new_summary,
        ack_at,
        res_at,
        res_by,
    )
    .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "operations.incident.updated",
        Some("operations_incident"),
        Some(&incident.to_string()),
        req_id,
        Some(json!({ "status": row.status, "assigned_to": row.assigned_to })),
        Some(json!({ "status": new_status, "assigned_to": new_assigned_to })),
    )
    .await?;

    let updated = repository::fetch_incident_by_id_tx(&mut tx, incident).await?;
    tx.commit().await?;

    Ok(json!({ "data": updated.into_json() }))
}

pub async fn support_overview(pool: &MySqlPool) -> Result<Value, ApiError> {
    let (open, unassigned, escalated, resolved_7d, raw_resolved, raw_response) =
        repository::fetch_support_overview_counts(pool).await?;
    let resolved_durations: Vec<i64> = raw_resolved.into_iter().filter(|&v| v > 0).collect();
    let response_durations: Vec<i64> = raw_response.into_iter().filter(|&v| v > 0).collect();

    Ok(json!({
        "data": {
            "open_tickets": open,
            "unassigned_tickets": unassigned,
            "escalated_tickets": escalated,
            "resolved_last_7_days": resolved_7d,
            "median_resolution_seconds": median_i64(resolved_durations),
            "median_first_response_seconds": median_i64(response_durations),
        }
    }))
}

pub async fn support_customers(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    query: CustomerSearchQuery,
) -> Result<Value, ApiError> {
    let term = query.search.as_deref().unwrap_or("").trim().to_owned();
    if term.len() < 2 || term.len() > 120 {
        return Err(ApiError::BadRequest(
            "search must be between 2 and 120 characters.",
        ));
    }
    let per_page = query.per_page.unwrap_or(25).clamp(1, 50);
    let (page, _, offset) = pagination_bounds(query.page, Some(per_page), 25);

    let (total, rows) =
        repository::search_customers_paginated(pool, &term, per_page, offset).await?;
    let items: Vec<Value> = rows.iter().map(|r| r.summary_json()).collect();

    let qhash = hex::encode(Sha256::digest(term.to_lowercase().as_bytes()));
    repository::record_audit_pool(
        pool,
        admin_id,
        "support.customer.search",
        Some("customer_search"),
        None,
        req_id,
        None,
        Some(json!({ "query_hash": qhash, "result_count": items.len() })),
    )
    .await;

    let last_page = ((total as u64).max(1) + per_page - 1) / per_page;
    Ok(json!({
        "data": items,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    }))
}

pub async fn support_customer_detail(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    customer: u64,
) -> Result<Value, ApiError> {
    let user = repository::find_customer(pool, customer).await?;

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
    let include_subs = has_permission(pool, admin_id, "subscriptions.view").await?;
    if include_subs {
        let subs = repository::fetch_customer_subscriptions(pool, customer).await?;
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

    repository::record_audit_pool(
        pool,
        admin_id,
        "support.customer.viewed",
        Some("customer"),
        Some(&customer.to_string()),
        req_id,
        None,
        Some(json!({ "subscriptions_included": include_subs })),
    )
    .await;

    Ok(json!({ "data": data }))
}

pub async fn support_customer_payments(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    customer: u64,
) -> Result<Value, ApiError> {
    repository::find_customer(pool, customer).await?;

    let verified = repository::fetch_customer_verified_payments(pool, customer).await?;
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

    if has_permission(pool, admin_id, "subscriptions.view").await? {
        let legacy = repository::fetch_customer_legacy_sub_txs(pool, customer).await?;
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
    repository::record_audit_pool(
        pool,
        admin_id,
        "support.customer.payments_viewed",
        Some("customer"),
        Some(&customer.to_string()),
        req_id,
        None,
        Some(json!({ "payment_count": items.len(), "masked": true })),
    )
    .await;

    Ok(json!({ "data": items }))
}

pub async fn support_customer_devices(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    customer: u64,
) -> Result<Value, ApiError> {
    repository::find_customer(pool, customer).await?;

    let rows = repository::fetch_customer_devices(pool, customer).await?;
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

    repository::record_audit_pool(
        pool,
        admin_id,
        "support.customer.devices_viewed",
        Some("customer"),
        Some(&customer.to_string()),
        req_id,
        None,
        Some(json!({ "device_count": items.len() })),
    )
    .await;

    Ok(json!({ "data": items }))
}

pub async fn support_customer_playback(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    customer: u64,
) -> Result<Value, ApiError> {
    repository::find_customer(pool, customer).await?;

    let sessions = repository::fetch_customer_playback_sessions(pool, customer).await?;
    let events = repository::fetch_customer_playback_diag_events(pool, customer).await?;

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

    repository::record_audit_pool(
        pool,
        admin_id,
        "support.customer.playback_viewed",
        Some("customer"),
        Some(&customer.to_string()),
        req_id,
        None,
        Some(json!({ "session_count": sessions.len(), "event_count": events.len() })),
    )
    .await;

    Ok(json!({ "data": { "sessions": sessions_json, "events": events_json } }))
}

pub async fn revoke_playback_session(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    customer: u64,
    session: u64,
) -> Result<Value, ApiError> {
    repository::find_customer(pool, customer).await?;

    let mut tx = pool.begin().await?;
    let ended_opt = repository::lock_playback_session_ended_at_tx(&mut tx, customer, session)
        .await?
        .ok_or(ApiError::NotFound)?;

    let was_active = ended_opt.is_none();
    if was_active {
        repository::end_playback_session_tx(&mut tx, session).await?;
    }
    repository::record_audit(
        &mut tx,
        admin_id,
        "support.playback_session.revoked",
        Some("playback_session"),
        Some(&session.to_string()),
        req_id,
        Some(json!({ "ended": !was_active })),
        Some(json!({ "ended": true, "customer_id": customer })),
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": { "session_id": session, "revoked": was_active } }))
}

pub async fn revoke_device_session(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    customer: u64,
    device: u64,
) -> Result<Value, ApiError> {
    let mut tx = pool.begin().await?;
    let (token_id, session_id) =
        repository::lock_device_token_and_session_tx(&mut tx, customer, device)
            .await?
            .ok_or(ApiError::NotFound)?;

    repository::revoke_device_tokens_and_sessions_tx(&mut tx, customer, device, token_id).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "support.device_session.revoked",
        Some("device"),
        Some(&device.to_string()),
        req_id,
        Some(json!({ "session_active": session_id.is_some() })),
        Some(json!({ "session_active": false })),
    )
    .await?;
    tx.commit().await?;

    Ok(json!({ "data": { "device_id": device, "revoked": token_id.is_some() } }))
}

pub async fn support_tickets(pool: &MySqlPool, query: TicketsQuery) -> Result<Value, ApiError> {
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
    let (total, rows) = repository::list_support_tickets_paginated(
        pool,
        query.search.as_deref(),
        query.status.as_deref(),
        query.priority.as_deref(),
        query.category.as_deref(),
        query.assigned_to.as_deref(),
        query.escalated.as_deref(),
        per_page,
        offset,
    )
    .await?;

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

    Ok(json!({
        "data": items,
        "current_page": page,
        "last_page": last_page,
        "per_page": per_page,
        "total": total,
    }))
}

pub async fn support_assignees(pool: &MySqlPool) -> Result<Value, ApiError> {
    let rows = repository::fetch_support_assignees(pool).await?;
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

    Ok(json!({ "data": items }))
}

pub async fn create_support_ticket(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    input: CreateTicketInput,
) -> Result<Value, ApiError> {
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

    repository::find_customer(pool, input.customer_id).await?;
    if let Some(assignee_id) = input.assigned_to {
        if !has_permission(pool, assignee_id, "support.tickets.manage").await? {
            return Err(ApiError::BadRequest(
                "Assignee must have support ticket access.",
            ));
        }
    }

    let public_id = Uuid::new_v4().to_string();
    let mut tx = pool.begin().await?;
    let id = repository::insert_support_ticket_tx(
        &mut tx,
        &public_id,
        input.customer_id,
        admin_id,
        input.assigned_to,
        input.subject.trim(),
        input.description.trim(),
        &category,
        &priority,
    )
    .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "support.ticket.created",
        Some("support_ticket"),
        Some(&id.to_string()),
        req_id,
        None,
        Some(json!({ "customer_id": input.customer_id, "status": "open" })),
    )
    .await?;

    let row = repository::fetch_ticket_full_tx(&mut tx, id).await?;
    tx.commit().await?;

    Ok(json!({ "data": row.into_json() }))
}

pub async fn show_support_ticket(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    ticket: u64,
) -> Result<Value, ApiError> {
    let row = repository::find_ticket_full(pool, ticket)
        .await?
        .ok_or(ApiError::NotFound)?;

    let notes = repository::fetch_ticket_notes(pool, ticket).await?;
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

    repository::record_audit_pool(
        pool,
        admin_id,
        "support.ticket.viewed",
        Some("support_ticket"),
        Some(&ticket.to_string()),
        req_id,
        None,
        Some(json!({ "note_count": notes_json.len() })),
    )
    .await;

    let mut payload = row.into_json();
    payload
        .as_object_mut()
        .unwrap()
        .insert("notes".to_owned(), json!(notes_json));

    Ok(json!({ "data": payload }))
}

pub async fn update_support_ticket(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    ticket: u64,
    input: UpdateTicketInput,
) -> Result<Value, ApiError> {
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
        if !has_permission(pool, assignee_id, "support.tickets.manage").await? {
            return Err(ApiError::BadRequest(
                "Assignee must have support ticket access.",
            ));
        }
    }

    let mut tx = pool.begin().await?;
    let row = repository::lock_ticket_full_tx(&mut tx, ticket)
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

    repository::update_support_ticket_tx(
        &mut tx,
        ticket,
        &new_status,
        &new_priority,
        new_assigned_to,
        resolved_at,
    )
    .await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "support.ticket.updated",
        Some("support_ticket"),
        Some(&ticket.to_string()),
        req_id,
        Some(before),
        Some(json!({ "status": new_status, "priority": new_priority, "assigned_to": new_assigned_to })),
    )
    .await?;

    let updated = repository::fetch_ticket_full_tx(&mut tx, ticket).await?;
    tx.commit().await?;

    Ok(json!({ "data": updated.into_json() }))
}

pub async fn add_ticket_note(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    ticket: u64,
    input: AddNoteInput,
) -> Result<Value, ApiError> {
    if input.note.trim().is_empty() || input.note.len() > 10000 {
        return Err(ApiError::BadRequest("Invalid note."));
    }
    let mut tx = pool.begin().await?;

    let first_resp = repository::lock_ticket_first_response_tx(&mut tx, ticket)
        .await?
        .ok_or(ApiError::NotFound)?;

    let note_id =
        repository::insert_ticket_note_tx(&mut tx, ticket, admin_id, input.note.trim()).await?;

    if first_resp.is_none() {
        repository::set_ticket_first_response_tx(&mut tx, ticket).await?;
    }

    repository::record_audit(
        &mut tx,
        admin_id,
        "support.ticket.note_added",
        Some("support_ticket"),
        Some(&ticket.to_string()),
        req_id,
        None,
        Some(json!({ "note_id": note_id, "internal": true })),
    )
    .await?;

    let note = repository::fetch_ticket_note_by_id_tx(&mut tx, note_id).await?;
    tx.commit().await?;

    Ok(json!({
        "data": {
            "id": note.id,
            "author_id": note.author_id,
            "note": note.note,
            "is_internal": note.is_internal != 0,
            "created_at": fmt_dt(note.created_at),
        }
    }))
}

pub async fn escalate_ticket(
    pool: &MySqlPool,
    admin_id: u64,
    req_id: &str,
    ticket: u64,
    input: EscalateInput,
) -> Result<Value, ApiError> {
    if !matches!(input.target.as_str(), "finance" | "technical_operations") {
        return Err(ApiError::BadRequest("Invalid escalation target."));
    }
    if input.reason.trim().is_empty() || input.reason.len() > 2000 {
        return Err(ApiError::BadRequest("Invalid escalation reason."));
    }

    let mut tx = pool.begin().await?;
    let prev_target = repository::lock_ticket_escalation_target_tx(&mut tx, ticket)
        .await?
        .ok_or(ApiError::NotFound)?;

    repository::escalate_ticket_tx(&mut tx, ticket, &input.target).await?;

    let note_body = format!("[Escalation to {}] {}", input.target, input.reason.trim());
    repository::insert_ticket_note_tx(&mut tx, ticket, admin_id, &note_body).await?;

    repository::record_audit(
        &mut tx,
        admin_id,
        "support.ticket.escalated",
        Some("support_ticket"),
        Some(&ticket.to_string()),
        req_id,
        Some(json!({ "target": prev_target })),
        Some(json!({ "target": input.target })),
    )
    .await?;

    let updated = repository::fetch_ticket_full_tx(&mut tx, ticket).await?;
    tx.commit().await?;

    Ok(json!({ "data": updated.into_json() }))
}
