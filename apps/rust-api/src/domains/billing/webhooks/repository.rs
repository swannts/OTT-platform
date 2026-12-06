use chrono::{Duration, NaiveDateTime, Utc};
use sha2::{Digest, Sha256};
use sqlx::MySqlPool;

use super::models::{BeginEventResult, ProviderEventRow};

pub(crate) async fn begin_event(
    pool: &MySqlPool,
    gateway: &str,
    event_id: &str,
    event_type: &str,
    provider_reference: &str,
    payload: &str,
) -> Result<BeginEventResult, sqlx::Error> {
    let payload_sha256 = hex::encode(Sha256::digest(payload.as_bytes()));
    let pref = if provider_reference.is_empty() {
        None
    } else {
        Some(provider_reference)
    };

    sqlx::query(
        "INSERT IGNORE INTO payment_provider_events \
         (gateway, event_id, event_type, provider_reference, payload_sha256, status, attempts, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, 'received', 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(gateway)
    .bind(event_id)
    .bind(event_type)
    .bind(pref)
    .bind(payload_sha256)
    .execute(pool)
    .await?;

    let mut tx = pool.begin().await?;
    let event: ProviderEventRow = sqlx::query_as(
        "SELECT id, status, attempts, updated_at \
         FROM payment_provider_events WHERE gateway = ? AND event_id = ? FOR UPDATE",
    )
    .bind(gateway)
    .bind(event_id)
    .fetch_one(&mut *tx)
    .await?;

    if event.status == "processed" {
        tx.commit().await?;
        return Ok(BeginEventResult::Duplicate);
    }

    let five_mins_ago = Utc::now().naive_utc() - Duration::minutes(5);
    if event.status == "processing" && event.updated_at > five_mins_ago {
        tx.commit().await?;
        return Ok(BeginEventResult::InProgress);
    }

    sqlx::query(
        "UPDATE payment_provider_events \
         SET status = 'processing', attempts = ?, failure_code = NULL, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(event.attempts + 1)
    .bind(event.id)
    .execute(&mut *tx)
    .await?;

    tx.commit().await?;
    Ok(BeginEventResult::Process)
}

pub(crate) async fn finish_event(
    pool: &MySqlPool,
    gateway: &str,
    event_id: &str,
    status: &str,
    failure_code: Option<&str>,
) {
    let code = failure_code.map(|s| &s[..s.len().min(100)]);
    let _ = sqlx::query(
        "UPDATE payment_provider_events \
         SET status = ?, failure_code = ?, \
             processed_at = CASE WHEN ? = 'processed' THEN UTC_TIMESTAMP() ELSE NULL END, \
             updated_at = UTC_TIMESTAMP() \
         WHERE gateway = ? AND event_id = ?",
    )
    .bind(status)
    .bind(code)
    .bind(status)
    .bind(gateway)
    .bind(event_id)
    .execute(pool)
    .await;
}

pub(crate) async fn update_refund_request_by_id(
    pool: &MySqlPool,
    id: i64,
    status: &str,
    provider_refund_id: Option<&str>,
    failure_code: Option<&str>,
) {
    let _ = sqlx::query(
        "UPDATE refund_requests \
         SET status = ?, provider_refund_id = COALESCE(?, provider_refund_id), \
             executed_at = COALESCE(executed_at, UTC_TIMESTAMP()), failure_code = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(status)
    .bind(provider_refund_id)
    .bind(failure_code)
    .bind(id)
    .execute(pool)
    .await;
}

pub(crate) async fn update_refund_request_by_provider_id(
    pool: &MySqlPool,
    provider_refund_id: &str,
    status: &str,
    failure_code: Option<&str>,
) {
    let _ = sqlx::query(
        "UPDATE refund_requests \
         SET status = ?, executed_at = COALESCE(executed_at, UTC_TIMESTAMP()), \
             failure_code = ?, updated_at = UTC_TIMESTAMP() \
         WHERE provider_refund_id = ?",
    )
    .bind(status)
    .bind(failure_code)
    .bind(provider_refund_id)
    .execute(pool)
    .await;
}

pub(crate) async fn find_verified_payment_id(
    pool: &MySqlPool,
    gateway: &str,
    provider_reference: &str,
) -> Option<i64> {
    sqlx::query_scalar(
        "SELECT id FROM verified_payments WHERE gateway = ? AND provider_reference = ? LIMIT 1",
    )
    .bind(gateway)
    .bind(provider_reference)
    .fetch_optional(pool)
    .await
    .ok()
    .flatten()
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn upsert_stripe_dispute(
    pool: &MySqlPool,
    dispute_id: &str,
    payment_intent: Option<&str>,
    verified_id: Option<i64>,
    amount: Option<i64>,
    currency: Option<&str>,
    status: &str,
    reason: Option<&str>,
    due_at: Option<NaiveDateTime>,
    resolved: bool,
) {
    let _ = sqlx::query(
        "INSERT INTO payment_disputes \
         (gateway, provider_dispute_id, provider_reference, verified_payment_id, amount_minor, currency, status, reason, evidence_due_at, resolved_at, created_at, updated_at) \
         VALUES ('stripe', ?, ?, ?, ?, ?, ?, ?, ?, CASE WHEN ? THEN UTC_TIMESTAMP() ELSE NULL END, UTC_TIMESTAMP(), UTC_TIMESTAMP()) \
         ON DUPLICATE KEY UPDATE \
           provider_reference = VALUES(provider_reference), \
           verified_payment_id = VALUES(verified_payment_id), \
           amount_minor = VALUES(amount_minor), \
           currency = VALUES(currency), \
           status = VALUES(status), \
           reason = VALUES(reason), \
           evidence_due_at = VALUES(evidence_due_at), \
           resolved_at = COALESCE(resolved_at, VALUES(resolved_at)), \
           updated_at = UTC_TIMESTAMP()",
    )
    .bind(dispute_id)
    .bind(payment_intent)
    .bind(verified_id)
    .bind(amount)
    .bind(currency)
    .bind(status)
    .bind(reason)
    .bind(due_at)
    .bind(resolved)
    .execute(pool)
    .await;
}

pub(crate) async fn update_razorpay_refund_request(
    pool: &MySqlPool,
    id: i64,
    status: &str,
    provider_refund_id: Option<&str>,
) {
    let _ = sqlx::query(
        "UPDATE refund_requests SET status = ?, provider_refund_id = COALESCE(?, provider_refund_id), executed_at = COALESCE(executed_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(status)
    .bind(provider_refund_id)
    .bind(id)
    .execute(pool)
    .await;
}

pub(crate) async fn find_user_id_by_id(pool: &MySqlPool, id: i64) -> Option<i64> {
    sqlx::query_scalar("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1")
        .bind(id)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten()
}

pub(crate) async fn find_user_id_by_email(pool: &MySqlPool, email: &str) -> Option<i64> {
    sqlx::query_scalar("SELECT id FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1")
        .bind(email)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten()
}
