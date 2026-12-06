use chrono::NaiveDateTime;
use serde_json::Value;
use sqlx::{MySql, MySqlPool, QueryBuilder, Transaction};

use crate::ApiError;

use super::models::{
    AuditLogRow, AuditQuery, BannerInput, BannerRow, CampaignDeliveryAgg, CampaignFullRow,
    CampaignInput, CastCrewDetailRow, ConsentRow, HomepageMovieRow, HomepageRevisionRow,
    PopularRow, ReportRunRow, TrackClickRow, UnsubscribeDeliveryRow,
};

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

pub async fn record_audit(
    pool: &MySqlPool,
    actor_id: u64,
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
    .bind(actor_id)
    .bind(action)
    .bind(resource_type)
    .bind(resource_id)
    .bind(before_str)
    .bind(after_str)
    .execute(pool)
    .await;
}

pub async fn find_cast_crew_detail(
    pool: &MySqlPool,
    castcrew_id: u64,
    cast_type: &str,
) -> Result<Option<CastCrewDetailRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT name, type, bio, place_of_birth, DATE_FORMAT(dob, '%Y-%m-%d') AS dob, file_url \
         FROM cast_crew WHERE id = ? AND type = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(castcrew_id)
    .bind(cast_type)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn count_cast_movies(pool: &MySqlPool, castcrew_id: u64) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM entertainments e \
         WHERE e.type = 'movie' AND e.status = 1 AND e.deleted_at IS NULL \
         AND (e.release_date IS NULL OR DATE(e.release_date) <= CURRENT_DATE()) \
         AND EXISTS (SELECT 1 FROM entertainment_talent_mapping m \
                     WHERE m.entertainment_id = e.id AND m.talent_id = ? AND m.deleted_at IS NULL)",
    )
    .bind(castcrew_id)
    .fetch_one(pool)
    .await?;
    Ok(count)
}

pub async fn count_cast_tvshows(pool: &MySqlPool, castcrew_id: u64) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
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
    .fetch_one(pool)
    .await?;
    Ok(count)
}

pub async fn fetch_cast_avg_rating(
    pool: &MySqlPool,
    castcrew_id: u64,
) -> Result<Option<f64>, ApiError> {
    let avg = sqlx::query_scalar(
        "SELECT AVG(r.rating) FROM reviews r \
         JOIN entertainments e ON e.id = r.entertainment_id \
         WHERE r.deleted_at IS NULL AND e.status = 1 AND e.deleted_at IS NULL \
         AND (e.release_date IS NULL OR DATE(e.release_date) <= CURRENT_DATE()) \
         AND EXISTS (SELECT 1 FROM entertainment_talent_mapping m \
                     WHERE m.entertainment_id = e.id AND m.talent_id = ? AND m.deleted_at IS NULL)",
    )
    .bind(castcrew_id)
    .fetch_optional(pool)
    .await?
    .flatten();
    Ok(avg)
}

pub async fn fetch_cast_top_genre(
    pool: &MySqlPool,
    castcrew_id: u64,
) -> Result<Option<String>, ApiError> {
    let genre = sqlx::query_scalar(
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
    .fetch_optional(pool)
    .await?;
    Ok(genre)
}

pub async fn find_track_click_delivery(
    pool: &MySqlPool,
    token_hash: &str,
) -> Result<Option<TrackClickRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT d.id, d.variant, c.destination_url, CAST(c.variant_b AS CHAR) AS variant_b \
         FROM marketing_campaign_deliveries d \
         JOIN marketing_campaigns c ON c.id = d.campaign_id \
         WHERE d.tracking_token_hash = ? AND d.status = 'sent' AND c.status = 'published' \
         AND (c.expires_at IS NULL OR c.expires_at > NOW()) LIMIT 1",
    )
    .bind(token_hash)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn mark_delivery_clicked(pool: &MySqlPool, delivery_id: u64) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE marketing_campaign_deliveries SET clicked_at = COALESCE(clicked_at, NOW()) WHERE id = ?",
    )
    .bind(delivery_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn mark_delivery_opened(pool: &MySqlPool, token_hash: &str) {
    let _ = sqlx::query(
        "UPDATE marketing_campaign_deliveries d \
         JOIN marketing_campaigns c ON c.id = d.campaign_id \
         SET d.opened_at = COALESCE(d.opened_at, NOW()) \
         WHERE d.tracking_token_hash = ? AND d.status = 'sent' AND c.status = 'published' \
         AND (c.expires_at IS NULL OR c.expires_at > NOW())",
    )
    .bind(token_hash)
    .execute(pool)
    .await;
}

pub async fn count_unsubscribe_delivery(
    pool: &MySqlPool,
    token_hash: &str,
) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_campaign_deliveries \
         WHERE channel = 'email' AND unsubscribe_token_hash = ?",
    )
    .bind(token_hash)
    .fetch_one(pool)
    .await?;
    Ok(count)
}

pub async fn find_unsubscribe_delivery_tx(
    tx: &mut Transaction<'_, MySql>,
    token_hash: &str,
) -> Result<Option<UnsubscribeDeliveryRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, user_id FROM marketing_campaign_deliveries \
         WHERE channel = 'email' AND unsubscribe_token_hash = ? LIMIT 1 FOR UPDATE",
    )
    .bind(token_hash)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub async fn revoke_email_consent_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    delivery_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE marketing_consents \
         SET consented = 0, consented_at = NULL, source = 'unsubscribe_link', updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND channel = 'email'",
    )
    .bind(user_id)
    .execute(&mut **tx)
    .await?;

    sqlx::query(
        "UPDATE marketing_campaign_deliveries SET unsubscribe_token_hash = NULL WHERE id = ?",
    )
    .bind(delivery_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn fetch_user_consents(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<ConsentRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT channel, consented, consented_at, updated_at \
         FROM marketing_consents WHERE user_id = ?",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn upsert_user_consent_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
    channel: &str,
    consented: bool,
) -> Result<ConsentRow, ApiError> {
    sqlx::query(
        "INSERT INTO marketing_consents (user_id, channel, consented, consented_at, source, created_at, updated_at) \
         VALUES (?, ?, ?, IF(? = 1, UTC_TIMESTAMP(), NULL), 'account', UTC_TIMESTAMP(), UTC_TIMESTAMP()) \
         ON DUPLICATE KEY UPDATE consented = VALUES(consented), consented_at = VALUES(consented_at), \
         source = 'account', updated_at = UTC_TIMESTAMP()",
    )
    .bind(user_id)
    .bind(channel)
    .bind(i8::from(consented))
    .bind(i8::from(consented))
    .execute(&mut **tx)
    .await?;

    let updated = sqlx::query_as(
        "SELECT channel, consented, consented_at, updated_at \
         FROM marketing_consents WHERE user_id = ? AND channel = ? LIMIT 1",
    )
    .bind(user_id)
    .bind(channel)
    .fetch_one(&mut **tx)
    .await?;
    Ok(updated)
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

pub async fn list_audit_logs_paginated(
    pool: &MySqlPool,
    query: &AuditQuery,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<AuditLogRow>), ApiError> {
    let mut count_qb =
        QueryBuilder::<MySql>::new("SELECT COUNT(*) FROM admin_audit_logs l WHERE 1=1");
    push_audit_filters(&mut count_qb, query);
    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;

    let mut list_qb = QueryBuilder::<MySql>::new(
        "SELECT l.id, l.actor_id, u.first_name AS actor_first_name, u.last_name AS actor_last_name, \
         u.email AS actor_email, l.action, l.resource_type, l.resource_id, l.request_id, \
         CAST(l.before_values AS CHAR) AS before_values, CAST(l.after_values AS CHAR) AS after_values, \
         l.outcome, l.created_at \
         FROM admin_audit_logs l LEFT JOIN users u ON u.id = l.actor_id WHERE 1=1",
    );
    push_audit_filters(&mut list_qb, query);
    list_qb
        .push(" ORDER BY l.created_at DESC, l.id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<AuditLogRow> = list_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn fetch_audit_logs_export(
    pool: &MySqlPool,
    query: &AuditQuery,
) -> Result<Vec<AuditLogRow>, ApiError> {
    let mut list_qb = QueryBuilder::<MySql>::new(
        "SELECT l.id, l.actor_id, NULL AS actor_first_name, NULL AS actor_last_name, NULL AS actor_email, \
         l.action, l.resource_type, l.resource_id, l.request_id, \
         CAST(l.before_values AS CHAR) AS before_values, CAST(l.after_values AS CHAR) AS after_values, \
         l.outcome, l.created_at \
         FROM admin_audit_logs l WHERE 1=1",
    );
    push_audit_filters(&mut list_qb, query);
    list_qb.push(" ORDER BY l.id ASC LIMIT 5000");

    let rows: Vec<AuditLogRow> = list_qb.build_query_as().fetch_all(pool).await?;
    Ok(rows)
}

pub async fn fetch_audience_metrics(
    pool: &MySqlPool,
    from_dt: &str,
    to_dt: &str,
) -> Result<(i64, i64, i64), ApiError> {
    let new_accounts: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE user_type = 'user' AND deleted_at IS NULL \
         AND created_at BETWEEN ? AND ?",
    )
    .bind(from_dt)
    .bind(to_dt)
    .fetch_one(pool)
    .await?;
    let new_subscribers: i64 = sqlx::query_scalar(
        "SELECT COUNT(DISTINCT s.user_id) FROM subscriptions s \
         JOIN users u ON u.id = s.user_id AND u.user_type = 'user' \
         WHERE s.deleted_at IS NULL AND s.is_trial = 0 AND s.start_date BETWEEN ? AND ?",
    )
    .bind(from_dt)
    .bind(to_dt)
    .fetch_one(pool)
    .await?;
    let active_accounts: i64 = sqlx::query_scalar(
        "SELECT COUNT(DISTINCT user_id) FROM entertainment_views \
         WHERE user_id IS NOT NULL AND created_at BETWEEN ? AND ?",
    )
    .bind(from_dt)
    .bind(to_dt)
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    Ok((new_accounts, new_subscribers, active_accounts))
}

pub async fn fetch_subscription_metrics(
    pool: &MySqlPool,
    from_dt: &str,
    to_dt: &str,
) -> Result<(i64, i64, i64), ApiError> {
    let acquired: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscriptions s \
         JOIN users u ON u.id = s.user_id AND u.user_type = 'user' \
         WHERE s.deleted_at IS NULL AND s.start_date BETWEEN ? AND ?",
    )
    .bind(from_dt)
    .bind(to_dt)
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
    .bind(from_dt)
    .bind(to_dt)
    .fetch_one(pool)
    .await?;
    Ok((acquired, active, churned))
}

pub async fn fetch_popular_content(
    pool: &MySqlPool,
    from_dt: &str,
    to_dt: &str,
) -> Vec<PopularRow> {
    sqlx::query_as(
        "SELECT e.id, e.name, e.type, COUNT(*) AS view_count \
         FROM entertainment_views v \
         JOIN entertainments e ON e.id = v.entertainment_id \
         WHERE v.deleted_at IS NULL AND e.deleted_at IS NULL \
         AND v.created_at BETWEEN ? AND ? \
         GROUP BY e.id, e.name, e.type ORDER BY view_count DESC LIMIT 10",
    )
    .bind(from_dt)
    .bind(to_dt)
    .fetch_all(pool)
    .await
    .unwrap_or_default()
}

pub async fn fetch_paid_payment_count(pool: &MySqlPool, from_dt: &str, to_dt: &str) -> i64 {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscriptions_transactions t \
         JOIN users u ON u.id = t.user_id AND u.user_type = 'user' \
         WHERE t.deleted_at IS NULL AND t.payment_status = 'paid' \
         AND t.created_at BETWEEN ? AND ?",
    )
    .bind(from_dt)
    .bind(to_dt)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
}

pub async fn fetch_playback_diagnostic_counts(
    pool: &MySqlPool,
    from_dt: &str,
    to_dt: &str,
) -> (i64, i64) {
    let startup_failures: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM playback_diagnostic_events \
         WHERE event_code IN ('playback.startup_failed', 'playback.client_error.manifest_error', 'playback.client_error.license_error') \
         AND occurred_at BETWEEN ? AND ?",
    )
    .bind(from_dt)
    .bind(to_dt)
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    let rebuffer_events: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM playback_diagnostic_events \
         WHERE event_code = 'playback.rebuffered' AND occurred_at BETWEEN ? AND ?",
    )
    .bind(from_dt)
    .bind(to_dt)
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    (startup_failures, rebuffer_events)
}

pub async fn fetch_realtime_counts(pool: &MySqlPool) -> (i64, i64) {
    let active_viewers: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM playback_sessions ps \
         JOIN users u ON u.id = ps.user_id AND u.user_type = 'user' \
         WHERE ps.ended_at IS NULL AND ps.expires_at > NOW() \
         AND ps.last_heartbeat_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);

    let active_visitors: i64 = sqlx::query_scalar(
        "SELECT COUNT(DISTINCT visitor_id) FROM visitor_analytics_events \
         WHERE event_name = 'page_view' AND occurred_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    (active_viewers, active_visitors)
}

pub async fn list_analytics_reports_paginated(
    pool: &MySqlPool,
    user_id: u64,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<ReportRunRow>), ApiError> {
    let total: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM analytics_report_runs WHERE requested_by = ?")
            .bind(user_id)
            .fetch_one(pool)
            .await?;

    let rows: Vec<ReportRunRow> = sqlx::query_as(
        "SELECT id, metric_group, date_from, date_to, scheduled_at, status, error_code, generated_at, created_at \
         FROM analytics_report_runs WHERE requested_by = ? ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(user_id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok((total, rows))
}

pub async fn insert_analytics_report_run(
    pool: &MySqlPool,
    user_id: u64,
    group: &str,
    from: &str,
    to: &str,
    scheduled_at: NaiveDateTime,
) -> Result<ReportRunRow, ApiError> {
    let res = sqlx::query(
        "INSERT INTO analytics_report_runs \
         (requested_by, metric_group, date_from, date_to, scheduled_at, status, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, 'queued', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(group)
    .bind(from)
    .bind(to)
    .bind(scheduled_at)
    .execute(pool)
    .await?;

    let id = res.last_insert_id();
    let item = sqlx::query_as(
        "SELECT id, metric_group, date_from, date_to, scheduled_at, status, error_code, generated_at, created_at \
         FROM analytics_report_runs WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_one(pool)
    .await?;
    Ok(item)
}

pub async fn find_analytics_report_run(
    pool: &MySqlPool,
    report_id: u64,
    user_id: u64,
) -> Result<Option<ReportRunRow>, ApiError> {
    let item = sqlx::query_as(
        "SELECT id, metric_group, date_from, date_to, scheduled_at, status, error_code, generated_at, created_at \
         FROM analytics_report_runs WHERE id = ? AND requested_by = ? LIMIT 1",
    )
    .bind(report_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(item)
}

pub async fn fetch_marketing_overview_counts(pool: &MySqlPool) -> (i64, i64) {
    let banners: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM banners WHERE deleted_at IS NULL")
        .fetch_one(pool)
        .await
        .unwrap_or(0);
    let templates: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM notification_templates")
        .fetch_one(pool)
        .await
        .unwrap_or(0);
    (banners, templates)
}

pub async fn fetch_marketing_dashboard_counts(
    pool: &MySqlPool,
) -> Result<(i64, i64, i64, i64, i64, i64, i64), ApiError> {
    let campaigns: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM marketing_campaigns")
        .fetch_one(pool)
        .await?;
    let scheduled: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status = 'scheduled'")
            .fetch_one(pool)
            .await?;
    let active: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status = 'published'")
            .fetch_one(pool)
            .await?;
    let expired: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM marketing_campaigns WHERE status = 'expired'")
            .fetch_one(pool)
            .await?;
    let banners: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM banners WHERE deleted_at IS NULL")
        .fetch_one(pool)
        .await?;
    let email_consents: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_consents WHERE channel = 'email' AND consented = 1",
    )
    .fetch_one(pool)
    .await?;
    let push_consents: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_consents WHERE channel = 'push' AND consented = 1",
    )
    .fetch_one(pool)
    .await?;
    Ok((
        campaigns,
        scheduled,
        active,
        expired,
        banners,
        email_consents,
        push_consents,
    ))
}

pub async fn fetch_campaign(pool: &MySqlPool, id: u64) -> Result<CampaignFullRow, ApiError> {
    let sql = format!("{CAMPAIGN_SELECT} WHERE c.id = ? LIMIT 1");
    sqlx::query_as(&sql)
        .bind(id)
        .fetch_optional(pool)
        .await?
        .ok_or(ApiError::NotFound)
}

pub async fn list_campaigns_paginated(
    pool: &MySqlPool,
    status: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<CampaignFullRow>), ApiError> {
    let mut count_qb =
        QueryBuilder::<MySql>::new("SELECT COUNT(*) FROM marketing_campaigns WHERE 1=1");
    if let Some(st) = status {
        count_qb.push(" AND status = ").push_bind(st.to_owned());
    }
    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;

    let mut list_qb = QueryBuilder::<MySql>::new(CAMPAIGN_SELECT);
    list_qb.push(" WHERE 1=1");
    if let Some(st) = status {
        list_qb.push(" AND c.status = ").push_bind(st.to_owned());
    }
    list_qb
        .push(" ORDER BY c.created_at DESC, c.id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<CampaignFullRow> = list_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn insert_campaign(
    pool: &MySqlPool,
    body: &CampaignInput,
    slug: &str,
    fc_json: Option<&str>,
    lp_json: Option<&str>,
    vb_json: Option<&str>,
    user_id: u64,
) -> Result<u64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO marketing_campaigns \
         (name, slug, kind, channel, status, audience_segment, subject, body, call_to_action, \
          destination_url, coupon_id, featured_content, landing_page, variant_b, variant_b_percent, \
          created_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&body.name)
    .bind(slug)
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
    .bind(user_id)
    .execute(pool)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn update_campaign(
    pool: &MySqlPool,
    campaign_id: u64,
    body: &CampaignInput,
    fc_json: Option<&str>,
    lp_json: Option<&str>,
    vb_json: Option<&str>,
) -> Result<(), ApiError> {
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
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn count_eligible_coupon(pool: &MySqlPool, coupon_id: u64) -> Result<i64, ApiError> {
    let count = sqlx::query_scalar(
        "SELECT COUNT(*) FROM coupons WHERE id = ? AND status = 1 AND deleted_at IS NULL \
         AND (start_date IS NULL OR DATE(start_date) <= CURRENT_DATE()) \
         AND (expire_date IS NULL OR DATE(expire_date) >= CURRENT_DATE())",
    )
    .bind(coupon_id)
    .fetch_one(pool)
    .await?;
    Ok(count)
}

pub async fn set_campaign_status(
    pool: &MySqlPool,
    campaign_id: u64,
    status: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE marketing_campaigns SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(status)
    .bind(campaign_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn approve_campaign(
    pool: &MySqlPool,
    campaign_id: u64,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE marketing_campaigns \
         SET status = 'approved', approved_by = ?, approved_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(user_id)
    .bind(campaign_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn schedule_campaign(
    pool: &MySqlPool,
    campaign_id: u64,
    scheduled_at: NaiveDateTime,
    expires_at: Option<NaiveDateTime>,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE marketing_campaigns \
         SET status = 'scheduled', scheduled_at = ?, expires_at = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(scheduled_at)
    .bind(expires_at)
    .bind(campaign_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn pause_campaign(pool: &MySqlPool, campaign_id: u64) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE marketing_campaigns \
         SET status = 'paused', deactivated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(campaign_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn fetch_campaign_delivery_agg(
    pool: &MySqlPool,
    campaign_id: u64,
) -> Result<Vec<CampaignDeliveryAgg>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT channel, variant, status, COUNT(*) AS count, \
                CAST(SUM(opened_at IS NOT NULL) AS SIGNED) AS opens, \
                CAST(SUM(clicked_at IS NOT NULL) AS SIGNED) AS clicks \
         FROM marketing_campaign_deliveries WHERE campaign_id = ? \
         GROUP BY channel, variant, status",
    )
    .bind(campaign_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub async fn fetch_marketing_segments(pool: &MySqlPool) -> Result<(i64, i64, i64, i64), ApiError> {
    let email_consented: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_consents WHERE channel = 'email' AND consented = 1",
    )
    .fetch_one(pool)
    .await?;
    let push_consented: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM marketing_consents WHERE channel = 'push' AND consented = 1",
    )
    .fetch_one(pool)
    .await?;
    let subscribers: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users u \
         JOIN marketing_consents mc ON mc.user_id = u.id \
         WHERE mc.channel = 'email' AND mc.consented = 1 AND u.is_subscribe = 1 AND u.deleted_at IS NULL",
    )
    .fetch_one(pool)
    .await?;
    let registered: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users u \
         JOIN marketing_consents mc ON mc.user_id = u.id \
         WHERE mc.channel = 'email' AND mc.consented = 1 AND u.is_subscribe = 0 AND u.deleted_at IS NULL",
    )
    .fetch_one(pool)
    .await?;
    Ok((email_consented, push_consented, subscribers, registered))
}

pub async fn list_banners_paginated(
    pool: &MySqlPool,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<BannerRow>), ApiError> {
    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM banners WHERE deleted_at IS NULL")
        .fetch_one(pool)
        .await?;

    let rows: Vec<BannerRow> = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok((total, rows))
}

pub async fn count_by_query_scalar(pool: &MySqlPool, sql: &str) -> i64 {
    sqlx::query_scalar(sql).fetch_one(pool).await.unwrap_or(0)
}

pub async fn insert_banner(
    pool: &MySqlPool,
    body: &BannerInput,
    starts_at: Option<NaiveDateTime>,
    ends_at: Option<NaiveDateTime>,
    user_id: u64,
) -> Result<BannerRow, ApiError> {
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
    .bind(user_id)
    .execute(pool)
    .await?;

    let id = res.last_insert_id();
    let row = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_one(pool)
    .await?;
    Ok(row)
}

pub async fn find_active_banner(
    pool: &MySqlPool,
    banner_id: u64,
) -> Result<Option<BannerRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(banner_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn update_banner(
    pool: &MySqlPool,
    banner_id: u64,
    body: &BannerInput,
    starts_at: Option<NaiveDateTime>,
    ends_at: Option<NaiveDateTime>,
    user_id: u64,
) -> Result<BannerRow, ApiError> {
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
    .bind(user_id)
    .bind(banner_id)
    .execute(pool)
    .await?;

    let updated = sqlx::query_as(
        "SELECT id, title, banner_for, type, type_id, type_name, type_name_bn, file_url, poster_url, \
                description, description_bn, click_url, status, starts_at, ends_at, created_by, created_at, updated_at \
         FROM banners WHERE id = ? LIMIT 1",
    )
    .bind(banner_id)
    .fetch_one(pool)
    .await?;
    Ok(updated)
}

pub async fn soft_delete_banner(
    pool: &MySqlPool,
    banner_id: u64,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query("UPDATE banners SET deleted_at = UTC_TIMESTAMP(), deleted_by = ? WHERE id = ?")
        .bind(user_id)
        .bind(banner_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn fetch_homepage_config_raw(pool: &MySqlPool) -> Result<Option<String>, ApiError> {
    let raw = sqlx::query_scalar(
        "SELECT CAST(config AS CHAR) FROM web_homepage_configs WHERE id = 1 LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;
    Ok(raw)
}

pub async fn fetch_legacy_latest_movies_setting(
    pool: &MySqlPool,
) -> Result<Option<Option<String>>, ApiError> {
    let row = sqlx::query_scalar(
        "SELECT value FROM mobile_settings WHERE slug = 'latest-movies' AND deleted_at IS NULL LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub async fn fetch_homepage_movies_by_ids(
    pool: &MySqlPool,
    ids: &[String],
) -> Result<Vec<HomepageMovieRow>, ApiError> {
    let mut qb = QueryBuilder::<MySql>::new(
        "SELECT id, name, name_bn, slug, poster_url, thumbnail_url, poster_tv_url, \
         DATE_FORMAT(release_date, '%Y-%m-%d') AS release_date, imdb_rating, movie_access \
         FROM entertainments WHERE type = 'movie' AND status = 1 AND deleted_at IS NULL \
         AND (release_date IS NULL OR DATE(release_date) <= CURRENT_DATE()) AND id IN (",
    );
    let mut sep = qb.separated(", ");
    for id in ids {
        sep.push_bind(id);
    }
    sep.push_unseparated(")");

    let rows: Vec<HomepageMovieRow> = qb.build_query_as().fetch_all(pool).await?;
    Ok(rows)
}

pub async fn list_homepage_catalog_paginated(
    pool: &MySqlPool,
    search: Option<&str>,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<HomepageMovieRow>), ApiError> {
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
    if let Some(s) = search.filter(|s| !s.trim().is_empty()) {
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

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    list_qb
        .push(" ORDER BY release_date DESC, id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let rows: Vec<HomepageMovieRow> = list_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn lock_homepage_config_tx(tx: &mut Transaction<'_, MySql>) -> Result<(), ApiError> {
    let _: Option<u64> =
        sqlx::query_scalar("SELECT id FROM web_homepage_configs WHERE id = 1 LIMIT 1 FOR UPDATE")
            .fetch_optional(&mut **tx)
            .await?;
    Ok(())
}

pub async fn save_homepage_revision_and_config_tx(
    tx: &mut Transaction<'_, MySql>,
    prev_json: &str,
    new_json: &str,
    change_type: &str,
    user_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "INSERT INTO web_homepage_config_revisions (config, created_by, change_type, created_at, updated_at) \
         VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(prev_json)
    .bind(user_id)
    .bind(change_type)
    .execute(&mut **tx)
    .await?;

    sqlx::query(
        "INSERT INTO web_homepage_configs (id, config, updated_by, created_at, updated_at) \
         VALUES (1, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()) \
         ON DUPLICATE KEY UPDATE config = VALUES(config), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()",
    )
    .bind(new_json)
    .bind(user_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn list_homepage_revisions_paginated(
    pool: &MySqlPool,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<HomepageRevisionRow>), ApiError> {
    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM web_homepage_config_revisions")
        .fetch_one(pool)
        .await?;

    let rows: Vec<HomepageRevisionRow> = sqlx::query_as(
        "SELECT r.id, r.change_type, r.created_at, u.first_name, u.last_name \
         FROM web_homepage_config_revisions r LEFT JOIN users u ON u.id = r.created_by \
         ORDER BY r.id DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok((total, rows))
}

pub async fn find_homepage_revision_config(
    pool: &MySqlPool,
    revision_id: u64,
) -> Result<Option<String>, ApiError> {
    let raw = sqlx::query_scalar(
        "SELECT CAST(config AS CHAR) FROM web_homepage_config_revisions WHERE id = ? LIMIT 1",
    )
    .bind(revision_id)
    .fetch_optional(pool)
    .await?;
    Ok(raw)
}
