use chrono::NaiveDateTime;
use serde_json::Value;
use sqlx::{MySql, MySqlConnection, MySqlPool, QueryBuilder, Transaction};

use crate::{shared::USER_MORPH, ApiError};

use super::models::{
    AssigneeRow, CustomerRow, DeviceRow, FailedJobRow, IncidentRow, LegacySubTxRow,
    OperationsEventRow, PlaybackDiagRow, PlaybackSessionRow, SubscriptionRow, TicketFullRow,
    TicketListRow, TicketNoteRow, VerifiedPaymentRow, VisitorEventInput,
};

#[allow(clippy::too_many_arguments)]
pub async fn record_audit(
    executor: &mut MySqlConnection,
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

pub async fn record_audit_pool(
    pool: &MySqlPool,
    actor_id: u64,
    action: &str,
    resource_type: Option<&str>,
    resource_id: Option<&str>,
    request_id: &str,
    before: Option<Value>,
    after: Option<Value>,
) {
    if let Ok(mut conn) = pool.acquire().await {
        let _ = record_audit(
            &mut conn,
            actor_id,
            action,
            resource_type,
            resource_id,
            request_id,
            before,
            after,
        )
        .await;
    }
}

pub async fn table_exists(pool: &MySqlPool, table: &str) -> bool {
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

pub async fn find_playback_session_content(
    pool: &MySqlPool,
    session_id: &str,
) -> Result<Option<(String, String)>, ApiError> {
    let row = sqlx::query_as(
        "SELECT CAST(content_id AS CHAR), content_type FROM playback_sessions WHERE session_id = ? LIMIT 1",
    )
    .bind(session_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn insert_visitor_event(
    pool: &MySqlPool,
    input: &VisitorEventInput,
) -> Result<(), ApiError> {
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
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn check_db_ok(pool: &MySqlPool) -> bool {
    sqlx::query_scalar::<_, i32>("SELECT 1")
        .fetch_one(pool)
        .await
        .is_ok()
}

pub async fn count_failed_jobs(pool: &MySqlPool) -> Option<i64> {
    if table_exists(pool, "failed_jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM failed_jobs")
                .fetch_one(pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    }
}

pub async fn count_queued_jobs(pool: &MySqlPool) -> Option<i64> {
    if table_exists(pool, "jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM jobs")
                .fetch_one(pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    }
}

pub async fn count_unreserved_jobs(pool: &MySqlPool) -> Option<i64> {
    if table_exists(pool, "jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM jobs WHERE reserved_at IS NULL")
                .fetch_one(pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    }
}

pub async fn count_reserved_jobs(pool: &MySqlPool) -> Option<i64> {
    if table_exists(pool, "jobs").await {
        Some(
            sqlx::query_scalar::<_, i64>("SELECT COUNT(*) FROM jobs WHERE reserved_at IS NOT NULL")
                .fetch_one(pool)
                .await
                .unwrap_or(0),
        )
    } else {
        None
    }
}

pub async fn fetch_media_job_counts(
    pool: &MySqlPool,
) -> Result<Option<(Vec<(String, i64)>, i64)>, ApiError> {
    if !table_exists(pool, "media_processing_jobs").await {
        return Ok(None);
    }
    let rows: Vec<(String, i64)> =
        sqlx::query_as("SELECT status, COUNT(*) FROM media_processing_jobs GROUP BY status")
            .fetch_all(pool)
            .await?;
    let stale: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_processing_jobs \
         WHERE status = 'processing' AND started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    Ok(Some((rows, stale)))
}

pub async fn fetch_playback_diag_counts_24h(
    pool: &MySqlPool,
) -> Result<Vec<(String, i64)>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT event_code, COUNT(*) AS event_count \
         FROM playback_diagnostic_events \
         WHERE occurred_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) \
         GROUP BY event_code ORDER BY event_count DESC LIMIT 30",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn list_operations_events_paginated(
    pool: &MySqlPool,
    severity: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<OperationsEventRow>), ApiError> {
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM operations_events WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, event_code, service, severity, summary, occurrence_count, created_at \
         FROM operations_events WHERE 1=1",
    );
    if let Some(sev) = severity {
        count_qb.push(" AND severity = ").push_bind(sev);
        data_qb.push(" AND severity = ").push_bind(sev);
    }
    data_qb
        .push(" ORDER BY created_at DESC, id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<OperationsEventRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn list_failed_jobs_paginated(
    pool: &MySqlPool,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<FailedJobRow>), ApiError> {
    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM failed_jobs")
        .fetch_one(pool)
        .await?;
    let rows: Vec<FailedJobRow> = sqlx::query_as(
        "SELECT id, uuid, connection, queue, payload, failed_at \
         FROM failed_jobs ORDER BY failed_at DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok((total, rows))
}

pub async fn find_failed_job_for_update_tx(
    tx: &mut Transaction<'_, MySql>,
    job: &str,
) -> Result<Option<FailedJobRow>, ApiError> {
    let mut row: Option<FailedJobRow> = sqlx::query_as(
        "SELECT id, uuid, connection, queue, payload, failed_at FROM failed_jobs WHERE uuid = ? LIMIT 1 FOR UPDATE",
    )
    .bind(job)
    .fetch_optional(&mut **tx)
    .await?;
    if row.is_none() {
        if let Ok(num_id) = job.parse::<u64>() {
            row = sqlx::query_as(
                "SELECT id, uuid, connection, queue, payload, failed_at FROM failed_jobs WHERE id = ? LIMIT 1 FOR UPDATE",
            )
            .bind(num_id)
            .fetch_optional(&mut **tx)
            .await?;
        }
    }
    Ok(row)
}

pub async fn requeue_job_tx(
    tx: &mut Transaction<'_, MySql>,
    queue: &str,
    payload: &str,
    now_ts: i64,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO jobs (queue, payload, attempts, reserved_at, available_at, created_at) \
         VALUES (?, ?, 0, NULL, ?, ?)",
    )
    .bind(queue)
    .bind(payload)
    .bind(now_ts)
    .bind(now_ts)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn delete_failed_job_tx(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM failed_jobs WHERE id = ?")
        .bind(id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn list_incidents_paginated(
    pool: &MySqlPool,
    status: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<IncidentRow>), ApiError> {
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM operations_incidents WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at \
         FROM operations_incidents WHERE 1=1",
    );
    if let Some(st) = status {
        count_qb.push(" AND status = ").push_bind(st);
        data_qb.push(" AND status = ").push_bind(st);
    }
    data_qb
        .push(" ORDER BY created_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<IncidentRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn insert_incident_tx(
    tx: &mut Transaction<'_, MySql>,
    title: &str,
    summary: &str,
    severity: &str,
    services_json: &str,
    opened_by: u64,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO operations_incidents \
         (title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at) \
         VALUES (?, ?, ?, 'open', ?, ?, NULL, NULL, NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(title)
    .bind(summary)
    .bind(severity)
    .bind(services_json)
    .bind(opened_by)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn fetch_incident_by_id_tx(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
) -> Result<IncidentRow, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at \
         FROM operations_incidents WHERE id = ?",
    )
    .bind(id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn lock_incident_tx(
    tx: &mut Transaction<'_, MySql>,
    id: u64,
) -> Result<Option<IncidentRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, title, summary, severity, status, affected_services, opened_by, assigned_to, resolved_by, acknowledged_at, resolved_at, created_at, updated_at \
         FROM operations_incidents WHERE id = ? FOR UPDATE",
    )
    .bind(id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn count_active_user(pool: &MySqlPool, user_id: u64) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE id = ? AND status = 1 AND deleted_at IS NULL",
    )
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    Ok(count)
}

#[allow(clippy::too_many_arguments)]
pub async fn update_incident_tx(
    tx: &mut Transaction<'_, MySql>,
    incident_id: u64,
    status: &str,
    assigned_to: Option<u64>,
    summary: &str,
    acknowledged_at: Option<NaiveDateTime>,
    resolved_at: Option<NaiveDateTime>,
    resolved_by: Option<u64>,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE operations_incidents \
         SET status = ?, assigned_to = ?, summary = ?, acknowledged_at = ?, resolved_at = ?, resolved_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(status)
    .bind(assigned_to)
    .bind(summary)
    .bind(acknowledged_at)
    .bind(resolved_at)
    .bind(resolved_by)
    .bind(incident_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn fetch_support_overview_counts(
    pool: &MySqlPool,
) -> Result<(i64, i64, i64, i64, Vec<i64>, Vec<i64>), ApiError> {
    let open: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM support_tickets WHERE status NOT IN ('resolved', 'closed')",
    )
    .fetch_one(pool)
    .await?;
    let unassigned: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM support_tickets WHERE assigned_to IS NULL AND status NOT IN ('resolved', 'closed')",
    )
    .fetch_one(pool)
    .await?;
    let escalated: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM support_tickets WHERE status = 'escalated'")
            .fetch_one(pool)
            .await?;
    let resolved_7d: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM support_tickets WHERE status = 'resolved' AND resolved_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)",
    )
    .fetch_one(pool)
    .await?;
    let resolved_durations: Vec<i64> = sqlx::query_scalar(
        "SELECT TIMESTAMPDIFF(SECOND, created_at, resolved_at) FROM support_tickets WHERE resolved_at IS NOT NULL",
    )
    .fetch_all(pool)
    .await?;
    let response_durations: Vec<i64> = sqlx::query_scalar(
        "SELECT TIMESTAMPDIFF(SECOND, created_at, first_response_at) FROM support_tickets WHERE first_response_at IS NOT NULL",
    )
    .fetch_all(pool)
    .await?;
    Ok((
        open,
        unassigned,
        escalated,
        resolved_7d,
        resolved_durations,
        response_durations,
    ))
}

pub async fn find_customer(pool: &MySqlPool, customer_id: u64) -> Result<CustomerRow, ApiError> {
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

pub async fn search_customers_paginated(
    pool: &MySqlPool,
    term: &str,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<CustomerRow>), ApiError> {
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

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<CustomerRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn fetch_customer_subscriptions(
    pool: &MySqlPool,
    customer_id: u64,
) -> Result<Vec<SubscriptionRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, name, identifier, status, start_date, end_date, amount, level \
         FROM subscriptions WHERE user_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 20",
    )
    .bind(customer_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_customer_verified_payments(
    pool: &MySqlPool,
    customer_id: u64,
) -> Result<Vec<VerifiedPaymentRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, gateway, provider_reference, purchase_type, purchase_id, amount_minor, currency, fulfilled_at, created_at \
         FROM verified_payments WHERE user_id = ? ORDER BY id DESC LIMIT 50",
    )
    .bind(customer_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_customer_legacy_sub_txs(
    pool: &MySqlPool,
    customer_id: u64,
) -> Result<Vec<LegacySubTxRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, subscriptions_id, payment_type, transaction_id, amount, currency_code, payment_status, created_at \
         FROM subscriptions_transactions WHERE user_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 50",
    )
    .bind(customer_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_customer_devices(
    pool: &MySqlPool,
    customer_id: u64,
) -> Result<Vec<DeviceRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, device_name, platform, active_profile, session_id, last_activity, created_at \
         FROM devices WHERE user_id = ? AND deleted_at IS NULL ORDER BY last_activity DESC LIMIT 100",
    )
    .bind(customer_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_customer_playback_sessions(
    pool: &MySqlPool,
    customer_id: u64,
) -> Result<Vec<PlaybackSessionRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, session_id, profile_id, CAST(content_id AS CHAR) AS content_id, content_type, last_heartbeat_at, expires_at, ended_at \
         FROM playback_sessions WHERE user_id = ? ORDER BY updated_at DESC LIMIT 50",
    )
    .bind(customer_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_customer_playback_diag_events(
    pool: &MySqlPool,
    customer_id: u64,
) -> Result<Vec<PlaybackDiagRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, session_id, event_code, content_type, CAST(content_id AS CHAR) AS content_id, occurred_at \
         FROM playback_diagnostic_events WHERE user_id = ? ORDER BY occurred_at DESC LIMIT 100",
    )
    .bind(customer_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn lock_playback_session_ended_at_tx(
    tx: &mut Transaction<'_, MySql>,
    customer_id: u64,
    session_id: u64,
) -> Result<Option<Option<NaiveDateTime>>, ApiError> {
    let row = sqlx::query_scalar(
        "SELECT ended_at FROM playback_sessions WHERE user_id = ? AND id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(customer_id)
    .bind(session_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn end_playback_session_tx(
    tx: &mut Transaction<'_, MySql>,
    session_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(session_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_device_token_and_session_tx(
    tx: &mut Transaction<'_, MySql>,
    customer_id: u64,
    device_id: u64,
) -> Result<Option<(Option<u64>, Option<String>)>, ApiError> {
    let row = sqlx::query_as(
        "SELECT sanctum_token_id, session_id FROM devices WHERE user_id = ? AND id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
    )
    .bind(customer_id)
    .bind(device_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn revoke_device_tokens_and_sessions_tx(
    tx: &mut Transaction<'_, MySql>,
    customer_id: u64,
    device_id: u64,
    token_id: Option<u64>,
) -> Result<(), ApiError> {
    if let Some(tid) = token_id {
        sqlx::query(
            "UPDATE playback_sessions SET ended_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
             WHERE user_id = ? AND device_token_id = ? AND ended_at IS NULL",
        )
        .bind(customer_id)
        .bind(tid)
        .execute(&mut **tx)
        .await?;
        sqlx::query("DELETE FROM personal_access_tokens WHERE id = ?")
            .bind(tid)
            .execute(&mut **tx)
            .await?;
    }
    sqlx::query("UPDATE devices SET sanctum_token_id = NULL, session_id = NULL WHERE id = ?")
        .bind(device_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

#[allow(clippy::too_many_arguments)]
pub async fn list_support_tickets_paginated(
    pool: &MySqlPool,
    search: Option<&str>,
    status: Option<&str>,
    priority: Option<&str>,
    category: Option<&str>,
    assigned_to: Option<&str>,
    escalated: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<TicketListRow>), ApiError> {
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM support_tickets WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, public_id, customer_id, subject, category, priority, status, escalation_target, assigned_to, created_at \
         FROM support_tickets WHERE 1=1",
    );

    if let Some(s) = search {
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
    if let Some(st) = status {
        count_qb.push(" AND status = ").push_bind(st);
        data_qb.push(" AND status = ").push_bind(st);
    }
    if let Some(pr) = priority {
        count_qb.push(" AND priority = ").push_bind(pr);
        data_qb.push(" AND priority = ").push_bind(pr);
    }
    if let Some(cat) = category {
        count_qb.push(" AND category = ").push_bind(cat);
        data_qb.push(" AND category = ").push_bind(cat);
    }
    if let Some(a) = assigned_to {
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
    if let Some(esc) = escalated {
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

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<TicketListRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn fetch_support_assignees(pool: &MySqlPool) -> Result<Vec<AssigneeRow>, ApiError> {
    let rows = sqlx::query_as(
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
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

#[allow(clippy::too_many_arguments)]
pub async fn insert_support_ticket_tx(
    tx: &mut Transaction<'_, MySql>,
    public_id: &str,
    customer_id: u64,
    created_by: u64,
    assigned_to: Option<u64>,
    subject: &str,
    description: &str,
    category: &str,
    priority: &str,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO support_tickets \
         (public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(public_id)
    .bind(customer_id)
    .bind(created_by)
    .bind(assigned_to)
    .bind(subject)
    .bind(description)
    .bind(category)
    .bind(priority)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn fetch_ticket_full_tx(
    tx: &mut Transaction<'_, MySql>,
    ticket_id: u64,
) -> Result<TicketFullRow, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, escalation_target, first_response_at, resolved_at, created_at, updated_at \
         FROM support_tickets WHERE id = ?",
    )
    .bind(ticket_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn find_ticket_full(
    pool: &MySqlPool,
    ticket_id: u64,
) -> Result<Option<TicketFullRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, escalation_target, first_response_at, resolved_at, created_at, updated_at \
         FROM support_tickets WHERE id = ? LIMIT 1",
    )
    .bind(ticket_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn lock_ticket_full_tx(
    tx: &mut Transaction<'_, MySql>,
    ticket_id: u64,
) -> Result<Option<TicketFullRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, public_id, customer_id, created_by, assigned_to, subject, description, category, priority, status, escalation_target, first_response_at, resolved_at, created_at, updated_at \
         FROM support_tickets WHERE id = ? FOR UPDATE",
    )
    .bind(ticket_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn fetch_ticket_notes(
    pool: &MySqlPool,
    ticket_id: u64,
) -> Result<Vec<TicketNoteRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, author_id, note, is_internal, created_at FROM support_ticket_notes WHERE ticket_id = ? ORDER BY id ASC",
    )
    .bind(ticket_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn update_support_ticket_tx(
    tx: &mut Transaction<'_, MySql>,
    ticket_id: u64,
    status: &str,
    priority: &str,
    assigned_to: Option<u64>,
    resolved_at: Option<NaiveDateTime>,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE support_tickets SET status = ?, priority = ?, assigned_to = ?, resolved_at = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(status)
    .bind(priority)
    .bind(assigned_to)
    .bind(resolved_at)
    .bind(ticket_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_ticket_first_response_tx(
    tx: &mut Transaction<'_, MySql>,
    ticket_id: u64,
) -> Result<Option<Option<NaiveDateTime>>, ApiError> {
    let row = sqlx::query_scalar(
        "SELECT first_response_at FROM support_tickets WHERE id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ticket_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn insert_ticket_note_tx(
    tx: &mut Transaction<'_, MySql>,
    ticket_id: u64,
    author_id: u64,
    note: &str,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO support_ticket_notes (ticket_id, author_id, note, is_internal, created_at, updated_at) \
         VALUES (?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ticket_id)
    .bind(author_id)
    .bind(note)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn set_ticket_first_response_tx(
    tx: &mut Transaction<'_, MySql>,
    ticket_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE support_tickets SET first_response_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(ticket_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn fetch_ticket_note_by_id_tx(
    tx: &mut Transaction<'_, MySql>,
    note_id: u64,
) -> Result<TicketNoteRow, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, author_id, note, is_internal, created_at FROM support_ticket_notes WHERE id = ?",
    )
    .bind(note_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn lock_ticket_escalation_target_tx(
    tx: &mut Transaction<'_, MySql>,
    ticket_id: u64,
) -> Result<Option<Option<String>>, ApiError> {
    let row = sqlx::query_scalar(
        "SELECT escalation_target FROM support_tickets WHERE id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(ticket_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn escalate_ticket_tx(
    tx: &mut Transaction<'_, MySql>,
    ticket_id: u64,
    target: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE support_tickets SET escalation_target = ?, status = 'escalated', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(target)
    .bind(ticket_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}
