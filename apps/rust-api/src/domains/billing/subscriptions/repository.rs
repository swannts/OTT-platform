use chrono::NaiveDateTime;
use sqlx::{MySql, MySqlPool, Transaction};

use super::models::{
    AdminCouponRow, AdminSubscriberRow, FinancePaymentFeedRow, PlanLimitsInput, PlanSummaryRow,
    ReconHistoryRow, RefundRow, RegionalPriceInput, SubHistoryRow, VerifiedPaymentDetailRow,
};
use crate::ApiError;

pub(crate) const PAYMENT_FEED_UNION: &str = "
SELECT 'verified' AS source, CAST(p.id AS CHAR) AS source_id, p.id AS verified_payment_id, \
       p.gateway, p.provider_reference, p.user_id, p.purchase_type, p.purchase_id, \
       p.amount_minor, NULL AS amount_major, p.currency, \
       CASE WHEN p.fulfilled_at IS NULL THEN 'initiated' ELSE 'paid' END AS status, \
       p.fulfillment_type, p.fulfillment_id, \
       TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name, \
       u.email AS user_email, p.created_at \
FROM verified_payments p LEFT JOIN users u ON u.id = p.user_id \
UNION ALL \
SELECT 'legacy_subscription' AS source, CAST(t.id AS CHAR) AS source_id, NULL AS verified_payment_id, \
       t.payment_type AS gateway, t.transaction_id AS provider_reference, t.user_id, \
       'subscription' AS purchase_type, s.plan_id AS purchase_id, NULL AS amount_minor, \
       CAST(t.amount AS DOUBLE) AS amount_major, t.currency_code AS currency, \
       COALESCE(t.payment_status, 'unknown') AS status, 'subscription' AS fulfillment_type, \
       s.id AS fulfillment_id, \
       TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name, \
       u.email AS user_email, t.created_at \
FROM subscriptions_transactions t \
JOIN subscriptions s ON s.id = t.subscriptions_id \
LEFT JOIN users u ON u.id = t.user_id \
WHERE t.deleted_at IS NULL \
  AND NOT EXISTS (SELECT 1 FROM verified_payments v WHERE v.gateway = t.payment_type AND v.provider_reference = t.transaction_id AND v.user_id = t.user_id) \
UNION ALL \
SELECT 'legacy_pay_per_view' AS source, CAST(t.id AS CHAR) AS source_id, NULL AS verified_payment_id, \
       t.payment_type AS gateway, t.transaction_id AS provider_reference, t.user_id, \
       'pay_per_view' AS purchase_type, pv.id AS purchase_id, NULL AS amount_minor, \
       CAST(t.amount AS DOUBLE) AS amount_major, NULL AS currency, \
       COALESCE(t.payment_status, 'unknown') AS status, 'pay_per_view' AS fulfillment_type, \
       pv.id AS fulfillment_id, \
       TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name, \
       u.email AS user_email, t.created_at \
FROM payperviewstransactions t \
JOIN pay_per_views pv ON pv.id = t.pay_per_view_id \
LEFT JOIN users u ON u.id = t.user_id \
WHERE NOT EXISTS (SELECT 1 FROM verified_payments v WHERE v.gateway = t.payment_type AND v.provider_reference = t.transaction_id AND v.user_id = t.user_id)";

pub(crate) async fn list_active_plans(
    pool: &MySqlPool,
    per_page: u64,
    offset: u64,
) -> Result<Vec<PlanSummaryRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE status = 1 AND deleted_at IS NULL \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_user_subscription_history(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<SubHistoryRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level \
         FROM subscriptions WHERE user_id = ? AND deleted_at IS NULL \
         ORDER BY created_at DESC",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn cancel_subscription_tx(
    tx: &mut Transaction<'_, MySql>,
    sub_id: i64,
    user_id: u64,
) -> Option<i64> {
    let found: Option<i64> = sqlx::query_scalar(
        "SELECT id FROM subscriptions WHERE id = ? AND user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(sub_id)
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await
    .ok()
    .flatten();

    let found_id = found?;

    let _ = sqlx::query(
        "UPDATE subscriptions SET status = 'cancel', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(found_id)
    .execute(&mut **tx)
    .await;
    let _ =
        sqlx::query("UPDATE users SET is_subscribe = 0, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(user_id)
            .execute(&mut **tx)
            .await;

    Some(found_id)
}

pub(crate) async fn get_subscriptions_overview_counts(pool: &MySqlPool) -> (i64, i64, i64) {
    let plans: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM plan WHERE deleted_at IS NULL")
        .fetch_one(pool)
        .await
        .unwrap_or(0);
    let active_subs: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND deleted_at IS NULL",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    let subscribed_accounts: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE is_subscribe = 1 AND deleted_at IS NULL",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    (plans, active_subs, subscribed_accounts)
}

pub(crate) async fn fetch_plan_entitlement_rows(
    pool: &MySqlPool,
    plan_id: i64,
) -> Vec<(Option<String>, Option<i8>, Option<String>)> {
    sqlx::query_as(
        "SELECT COALESCE(m.limitation_slug, l.slug) AS slug, m.limitation_value, m.`limit` \
         FROM planlimitation_mapping m \
         LEFT JOIN planlimitation l ON l.id = m.planlimitation_id \
         WHERE m.plan_id = ? AND m.deleted_at IS NULL",
    )
    .bind(plan_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default()
}

pub(crate) async fn fetch_plan_regional_price_rows(
    pool: &MySqlPool,
    plan_id: i64,
) -> Vec<(String, String, f64)> {
    sqlx::query_as(
        "SELECT country_code, currency_code, CAST(amount AS DOUBLE) AS amount \
         FROM plan_regional_prices WHERE plan_id = ?",
    )
    .bind(plan_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default()
}

pub(crate) async fn count_admin_plans(
    pool: &MySqlPool,
    search: &str,
    pattern: &str,
    status_filter: Option<i8>,
) -> Result<i64, ApiError> {
    let total = sqlx::query_scalar(
        "SELECT COUNT(*) FROM plan WHERE deleted_at IS NULL \
         AND (? = '' OR name LIKE ? OR identifier LIKE ?) \
         AND (? IS NULL OR status = ?)",
    )
    .bind(search)
    .bind(pattern)
    .bind(pattern)
    .bind(status_filter)
    .bind(status_filter)
    .fetch_one(pool)
    .await?;
    Ok(total)
}

pub(crate) async fn list_admin_plans(
    pool: &MySqlPool,
    search: &str,
    pattern: &str,
    status_filter: Option<i8>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<PlanSummaryRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE deleted_at IS NULL \
           AND (? = '' OR name LIKE ? OR identifier LIKE ?) \
           AND (? IS NULL OR status = ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(search)
    .bind(pattern)
    .bind(pattern)
    .bind(status_filter)
    .bind(status_filter)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn count_plan_subscriptions(pool: &MySqlPool, plan_id: i64) -> i64 {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscriptions WHERE plan_id = ? AND deleted_at IS NULL",
    )
    .bind(plan_id)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
}

pub(crate) async fn list_pricing_countries(
    pool: &MySqlPool,
) -> Result<Vec<(String, String)>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT UPPER(code) AS code, name FROM countries \
         WHERE status = 1 AND deleted_at IS NULL AND code IS NOT NULL ORDER BY name ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_pricing_currencies(
    pool: &MySqlPool,
) -> Result<Vec<(String, String, i32)>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT UPPER(currency_code) AS code, currency_name, no_of_decimal \
         FROM currencies WHERE deleted_at IS NULL AND no_of_decimal IN (0, 2) ORDER BY currency_code ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn sync_plan_limits_tx(
    tx: &mut Transaction<'_, MySql>,
    plan_id: i64,
    limits: &PlanLimitsInput,
) -> Result<(), ApiError> {
    let pairs = [
        ("device-limit", limits.device_limit),
        ("profile-limit", limits.profile_limit),
        ("simultaneous-streams", limits.simultaneous_streams),
        ("max-video-quality", limits.max_video_quality),
    ];
    for (slug, val_opt) in pairs {
        let Some(val) = val_opt else {
            continue;
        };
        let def_id: Option<i64> = sqlx::query_scalar(
            "SELECT id FROM planlimitation WHERE slug = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(slug)
        .fetch_optional(&mut **tx)
        .await?;
        let Some(def_id) = def_id else {
            return Err(ApiError::Conflict(
                "Plan limitation definition is not installed.",
            ));
        };
        let existing: Option<i64> = sqlx::query_scalar(
            "SELECT id FROM planlimitation_mapping WHERE plan_id = ? AND planlimitation_id = ? LIMIT 1",
        )
        .bind(plan_id)
        .bind(def_id)
        .fetch_optional(&mut **tx)
        .await?;
        let limit_str = val.to_string();
        if let Some(mid) = existing {
            sqlx::query(
                "UPDATE planlimitation_mapping \
                 SET limitation_slug = ?, limitation_value = 1, `limit` = ?, updated_at = UTC_TIMESTAMP() \
                 WHERE id = ?",
            )
            .bind(slug)
            .bind(&limit_str)
            .bind(mid)
            .execute(&mut **tx)
            .await?;
        } else {
            sqlx::query(
                "INSERT INTO planlimitation_mapping \
                 (plan_id, planlimitation_id, limitation_slug, limitation_value, `limit`, created_at, updated_at) \
                 VALUES (?, ?, ?, 1, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            )
            .bind(plan_id)
            .bind(def_id)
            .bind(slug)
            .bind(&limit_str)
            .execute(&mut **tx)
            .await?;
        }
    }
    Ok(())
}

pub(crate) async fn sync_regional_prices_tx(
    tx: &mut Transaction<'_, MySql>,
    plan_id: i64,
    prices: &[RegionalPriceInput],
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM plan_regional_prices WHERE plan_id = ?")
        .bind(plan_id)
        .execute(&mut **tx)
        .await?;
    for rp in prices {
        sqlx::query(
            "INSERT INTO plan_regional_prices \
             (plan_id, country_code, currency_code, amount, created_at, updated_at) \
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(plan_id)
        .bind(rp.country_code.to_ascii_uppercase())
        .bind(rp.currency_code.to_ascii_uppercase())
        .bind(rp.amount)
        .execute(&mut **tx)
        .await?;
    }
    Ok(())
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn insert_plan_tx(
    tx: &mut Transaction<'_, MySql>,
    public_id: &str,
    name: &str,
    translations_str: &Option<String>,
    identifier: &str,
    price: f64,
    level: i32,
    duration: &str,
    duration_value: i32,
    trial_days: i32,
    description: &Option<String>,
    status_val: i8,
    admin_id: u64,
) -> Result<i64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO plan \
         (public_id, name, name_translations, identifier, price, level, duration, duration_value, \
          trial_days, description, status, created_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(public_id)
    .bind(name)
    .bind(translations_str)
    .bind(identifier)
    .bind(price)
    .bind(level)
    .bind(duration)
    .bind(duration_value)
    .bind(trial_days)
    .bind(description)
    .bind(status_val)
    .bind(admin_id)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id() as i64)
}

pub(crate) async fn fetch_plan_by_id(
    pool: &MySqlPool,
    plan_id: i64,
) -> Result<PlanSummaryRow, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE id = ?",
    )
    .bind(plan_id)
    .fetch_one(pool)
    .await?;
    Ok(row)
}

pub(crate) async fn lock_plan_for_update_tx(
    tx: &mut Transaction<'_, MySql>,
    plan_id: i64,
) -> Result<Option<PlanSummaryRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(plan_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn update_plan_tx(
    tx: &mut Transaction<'_, MySql>,
    plan_id: i64,
    name: &str,
    translations: &Option<String>,
    identifier: &Option<String>,
    price: f64,
    level: i32,
    duration: &Option<String>,
    duration_value: Option<i32>,
    trial_days: Option<i32>,
    description: &Option<String>,
    admin_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE plan \
         SET name = ?, name_translations = ?, identifier = ?, price = ?, level = ?, \
             duration = ?, duration_value = ?, trial_days = ?, description = ?, \
             updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(name)
    .bind(translations)
    .bind(identifier)
    .bind(price)
    .bind(level)
    .bind(duration)
    .bind(duration_value)
    .bind(trial_days)
    .bind(description)
    .bind(admin_id)
    .bind(plan_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub(crate) async fn get_plan_status(
    pool: &MySqlPool,
    plan_id: i64,
) -> Result<Option<i8>, ApiError> {
    let status =
        sqlx::query_scalar("SELECT status FROM plan WHERE id = ? AND deleted_at IS NULL LIMIT 1")
            .bind(plan_id)
            .fetch_optional(pool)
            .await?;
    Ok(status)
}

pub(crate) async fn archive_plan(
    pool: &MySqlPool,
    plan_id: i64,
    admin_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE plan SET status = 0, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(admin_id)
    .bind(plan_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub(crate) async fn count_admin_subscribers(
    pool: &MySqlPool,
    status: &Option<String>,
    plan_id: Option<i64>,
) -> Result<i64, ApiError> {
    let total = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscriptions WHERE deleted_at IS NULL \
         AND (? IS NULL OR status = ?) AND (? IS NULL OR plan_id = ?)",
    )
    .bind(status)
    .bind(status)
    .bind(plan_id)
    .bind(plan_id)
    .fetch_one(pool)
    .await?;
    Ok(total)
}

pub(crate) async fn list_admin_subscribers(
    pool: &MySqlPool,
    status: &Option<String>,
    plan_id: Option<i64>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<AdminSubscriberRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT s.id, s.user_id, s.plan_id, s.name, s.identifier, s.status, \
                s.start_date, s.end_date, CAST(s.amount AS DOUBLE) AS amount, s.level, \
                p.name AS plan_name, p.identifier AS plan_identifier \
         FROM subscriptions s \
         LEFT JOIN plan p ON p.id = s.plan_id \
         WHERE s.deleted_at IS NULL \
           AND (? IS NULL OR s.status = ?) \
           AND (? IS NULL OR s.plan_id = ?) \
         ORDER BY s.id DESC LIMIT ? OFFSET ?",
    )
    .bind(status)
    .bind(status)
    .bind(plan_id)
    .bind(plan_id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_all_plans_ordered(
    pool: &MySqlPool,
) -> Result<Vec<PlanSummaryRow>, ApiError> {
    let plans = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE deleted_at IS NULL ORDER BY level ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(plans)
}

pub(crate) async fn fetch_subscription_revenue_by_plan(
    pool: &MySqlPool,
) -> Vec<(i64, Option<String>, i64, f64)> {
    sqlx::query_as(
        "SELECT s.plan_id, t.currency_code, COUNT(t.id) AS paid_transactions, \
                COALESCE(SUM(CAST(t.amount AS DOUBLE)), 0) AS gross_revenue \
         FROM subscriptions_transactions t \
         JOIN subscriptions s ON s.id = t.subscriptions_id \
         WHERE t.payment_status = 'paid' AND t.deleted_at IS NULL AND s.deleted_at IS NULL \
         GROUP BY s.plan_id, t.currency_code",
    )
    .fetch_all(pool)
    .await
    .unwrap_or_default()
}

pub(crate) async fn count_active_subscriptions_for_plan(pool: &MySqlPool, plan_id: i64) -> i64 {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscriptions WHERE plan_id = ? AND status = 'active' AND deleted_at IS NULL",
    )
    .bind(plan_id)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
}

pub(crate) async fn get_plan_level_and_status(
    pool: &MySqlPool,
    plan_id: i64,
) -> Result<Option<(i32, i8)>, ApiError> {
    let row = sqlx::query_as(
        "SELECT level, status FROM plan WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(plan_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub(crate) async fn fetch_coupon_plan_rows(
    pool: &MySqlPool,
    coupon_id: i64,
) -> Vec<(i64, String, Option<String>)> {
    sqlx::query_as(
        "SELECT p.id, p.name, p.identifier \
         FROM coupon_subscription_plan m \
         JOIN plan p ON p.id = m.subscription_plan_id \
         WHERE m.coupon_id = ?",
    )
    .bind(coupon_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default()
}

pub(crate) async fn count_admin_coupons(
    pool: &MySqlPool,
    search: &str,
    pattern: &str,
    status_filter: Option<i8>,
) -> Result<i64, ApiError> {
    let total = sqlx::query_scalar(
        "SELECT COUNT(*) FROM coupons WHERE deleted_at IS NULL \
         AND (? = '' OR code LIKE ?) AND (? IS NULL OR status = ?)",
    )
    .bind(search)
    .bind(pattern)
    .bind(status_filter)
    .bind(status_filter)
    .fetch_one(pool)
    .await?;
    Ok(total)
}

pub(crate) async fn list_admin_coupons(
    pool: &MySqlPool,
    search: &str,
    pattern: &str,
    status_filter: Option<i8>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<AdminCouponRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount, discount_type, \
                max_redemptions, per_user_limit, CAST(start_date AS CHAR) AS start_date, \
                CAST(expire_date AS CHAR) AS expire_date, description, status \
         FROM coupons WHERE deleted_at IS NULL \
           AND (? = '' OR code LIKE ?) AND (? IS NULL OR status = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(search)
    .bind(pattern)
    .bind(status_filter)
    .bind(status_filter)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn get_coupon_redemption_counts(pool: &MySqlPool, coupon_id: i64) -> (i64, i64) {
    let redemptions_count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ?")
            .bind(coupon_id)
            .fetch_one(pool)
            .await
            .unwrap_or(0);
    let pending_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscription_coupon_reservations \
         WHERE coupon_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(coupon_id)
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    (redemptions_count, pending_count)
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn insert_coupon_tx(
    tx: &mut Transaction<'_, MySql>,
    code: &str,
    discount: f64,
    discount_type: &str,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
    start_date: &str,
    expire_date: &Option<String>,
    description: &Option<String>,
    status_val: i8,
    admin_id: u64,
    plan_ids: &[i64],
) -> Result<i64, ApiError> {
    let res = sqlx::query(
        "INSERT INTO coupons \
         (code, discount, discount_type, max_redemptions, per_user_limit, start_date, expire_date, \
          description, status, created_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(code)
    .bind(discount)
    .bind(discount_type)
    .bind(max_redemptions)
    .bind(per_user_limit)
    .bind(start_date)
    .bind(expire_date)
    .bind(description)
    .bind(status_val)
    .bind(admin_id)
    .execute(&mut **tx)
    .await?;

    let coupon_id = res.last_insert_id() as i64;
    for pid in plan_ids {
        sqlx::query(
            "INSERT INTO coupon_subscription_plan (coupon_id, subscription_plan_id) VALUES (?, ?)",
        )
        .bind(coupon_id)
        .bind(pid)
        .execute(&mut **tx)
        .await?;
    }
    Ok(coupon_id)
}

pub(crate) async fn lock_coupon_for_update_tx(
    tx: &mut Transaction<'_, MySql>,
    coupon_id: i64,
) -> Result<Option<AdminCouponRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount, discount_type, \
                max_redemptions, per_user_limit, CAST(start_date AS CHAR) AS start_date, \
                CAST(expire_date AS CHAR) AS expire_date, description, status \
         FROM coupons WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(coupon_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn update_coupon_tx(
    tx: &mut Transaction<'_, MySql>,
    coupon_id: i64,
    code: &str,
    discount: f64,
    discount_type: &str,
    max_red: Option<i64>,
    per_user: Option<i64>,
    start_date: &Option<String>,
    expire_date: &Option<String>,
    description: &Option<String>,
    status_val: i8,
    admin_id: u64,
    plan_ids: &Option<Vec<i64>>,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE coupons \
         SET code = ?, discount = ?, discount_type = ?, max_redemptions = ?, per_user_limit = ?, \
             start_date = ?, expire_date = ?, description = ?, status = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(code)
    .bind(discount)
    .bind(discount_type)
    .bind(max_red)
    .bind(per_user)
    .bind(start_date)
    .bind(expire_date)
    .bind(description)
    .bind(status_val)
    .bind(admin_id)
    .bind(coupon_id)
    .execute(&mut **tx)
    .await?;

    if let Some(ref pids) = plan_ids {
        sqlx::query("DELETE FROM coupon_subscription_plan WHERE coupon_id = ?")
            .bind(coupon_id)
            .execute(&mut **tx)
            .await?;
        for pid in pids {
            sqlx::query(
                "INSERT INTO coupon_subscription_plan (coupon_id, subscription_plan_id) VALUES (?, ?)",
            )
            .bind(coupon_id)
            .bind(pid)
            .execute(&mut **tx)
            .await?;
        }
    }
    Ok(())
}

pub(crate) async fn get_coupon_status(
    pool: &MySqlPool,
    coupon_id: i64,
) -> Result<Option<i8>, ApiError> {
    let status = sqlx::query_scalar(
        "SELECT status FROM coupons WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(coupon_id)
    .fetch_optional(pool)
    .await?;
    Ok(status)
}

pub(crate) async fn archive_coupon(
    pool: &MySqlPool,
    coupon_id: i64,
    admin_id: u64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE coupons SET status = 0, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(admin_id)
    .bind(coupon_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub(crate) async fn get_finance_overview_counts(pool: &MySqlPool) -> (i64, i64) {
    let sub_tx: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM subscriptions_transactions")
        .fetch_one(pool)
        .await
        .unwrap_or(0);
    let ppv_tx: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM payperviewstransactions")
        .fetch_one(pool)
        .await
        .unwrap_or(0);
    (sub_tx, ppv_tx)
}

pub(crate) async fn get_finance_dashboard_counts(pool: &MySqlPool) -> (i64, i64, i64, i64, i64) {
    let verified: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM verified_payments WHERE fulfilled_at IS NOT NULL")
            .fetch_one(pool)
            .await
            .unwrap_or(0);
    let initiated: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM verified_payments WHERE fulfilled_at IS NULL")
            .fetch_one(pool)
            .await
            .unwrap_or(0);
    let pending_refunds: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM refund_requests WHERE status IN ('pending', 'approved', 'processing')",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    let open_disputes: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM payment_disputes WHERE status NOT IN ('won', 'lost', 'closed')",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    let recent_refunds: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM refund_requests WHERE status = 'succeeded' AND executed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);
    (
        verified,
        initiated,
        pending_refunds,
        open_disputes,
        recent_refunds,
    )
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn count_finance_payments(
    pool: &MySqlPool,
    gw: &Option<String>,
    status: &Option<String>,
    from: &Option<String>,
    to: &Option<String>,
    search: &str,
    needle: &str,
) -> Result<i64, ApiError> {
    let count_sql = format!(
        "SELECT COUNT(*) FROM ({PAYMENT_FEED_UNION}) AS payments \
         WHERE (? IS NULL OR gateway = ?) \
           AND (? IS NULL OR status = ?) \
           AND (? IS NULL OR DATE(created_at) >= ?) \
           AND (? IS NULL OR DATE(created_at) <= ?) \
           AND (? = '' OR provider_reference LIKE ? OR user_email LIKE ? OR user_name LIKE ?)"
    );
    let total = sqlx::query_scalar(&count_sql)
        .bind(gw)
        .bind(gw)
        .bind(status)
        .bind(status)
        .bind(from)
        .bind(from)
        .bind(to)
        .bind(to)
        .bind(search)
        .bind(needle)
        .bind(needle)
        .bind(needle)
        .fetch_one(pool)
        .await?;
    Ok(total)
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn list_finance_payments(
    pool: &MySqlPool,
    gw: &Option<String>,
    status: &Option<String>,
    from: &Option<String>,
    to: &Option<String>,
    search: &str,
    needle: &str,
    per_page: u64,
    offset: u64,
) -> Result<Vec<FinancePaymentFeedRow>, ApiError> {
    let rows_sql = format!(
        "SELECT * FROM ({PAYMENT_FEED_UNION}) AS payments \
         WHERE (? IS NULL OR gateway = ?) \
           AND (? IS NULL OR status = ?) \
           AND (? IS NULL OR DATE(created_at) >= ?) \
           AND (? IS NULL OR DATE(created_at) <= ?) \
           AND (? = '' OR provider_reference LIKE ? OR user_email LIKE ? OR user_name LIKE ?) \
         ORDER BY created_at DESC LIMIT ? OFFSET ?"
    );
    let rows = sqlx::query_as(&rows_sql)
        .bind(gw)
        .bind(gw)
        .bind(status)
        .bind(status)
        .bind(from)
        .bind(from)
        .bind(to)
        .bind(to)
        .bind(search)
        .bind(needle)
        .bind(needle)
        .bind(needle)
        .bind(per_page)
        .bind(offset)
        .fetch_all(pool)
        .await?;
    Ok(rows)
}

pub(crate) async fn export_finance_payments(
    pool: &MySqlPool,
    gw: &Option<String>,
    status: &Option<String>,
    search: &str,
    needle: &str,
) -> Result<Vec<FinancePaymentFeedRow>, ApiError> {
    let sql = format!(
        "SELECT * FROM ({PAYMENT_FEED_UNION}) AS payments \
         WHERE (? IS NULL OR gateway = ?) \
           AND (? IS NULL OR status = ?) \
           AND (? = '' OR provider_reference LIKE ? OR user_email LIKE ? OR user_name LIKE ?) \
         ORDER BY created_at ASC LIMIT 5000"
    );
    let rows = sqlx::query_as(&sql)
        .bind(gw)
        .bind(gw)
        .bind(status)
        .bind(status)
        .bind(search)
        .bind(needle)
        .bind(needle)
        .bind(needle)
        .fetch_all(pool)
        .await?;
    Ok(rows)
}

pub(crate) async fn fetch_verified_payment_detail(
    pool: &MySqlPool,
    payment_id: i64,
) -> Result<Option<VerifiedPaymentDetailRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT p.id, p.gateway, p.provider_reference, p.user_id, p.purchase_type, p.purchase_id, \
                p.amount_minor, p.currency, p.fulfillment_type, p.fulfillment_id, p.fulfilled_at, p.created_at, \
                u.first_name, u.last_name, u.email \
         FROM verified_payments p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = ? LIMIT 1",
    )
    .bind(payment_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub(crate) async fn list_payment_refund_summaries(
    pool: &MySqlPool,
    payment_id: i64,
) -> Vec<(
    i64,
    i64,
    String,
    String,
    String,
    Option<String>,
    Option<NaiveDateTime>,
)> {
    sqlx::query_as(
        "SELECT id, amount_minor, currency, reason, status, provider_refund_id, created_at \
         FROM refund_requests WHERE verified_payment_id = ? ORDER BY id DESC",
    )
    .bind(payment_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default()
}

pub(crate) async fn list_payment_dispute_summaries(
    pool: &MySqlPool,
    payment_id: i64,
) -> Vec<(
    i64,
    String,
    Option<i64>,
    Option<String>,
    String,
    Option<String>,
)> {
    sqlx::query_as(
        "SELECT id, provider_dispute_id, amount_minor, currency, status, reason \
         FROM payment_disputes WHERE verified_payment_id = ? ORDER BY id DESC",
    )
    .bind(payment_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default()
}

#[allow(clippy::type_complexity)]
pub(crate) async fn fetch_invoice_payment(
    pool: &MySqlPool,
    payment_id: i64,
) -> Result<
    Option<(
        i64,
        String,
        String,
        i64,
        String,
        Option<String>,
        Option<i64>,
        Option<NaiveDateTime>,
    )>,
    ApiError,
> {
    let row = sqlx::query_as(
        "SELECT id, gateway, provider_reference, amount_minor, currency, fulfillment_type, fulfillment_id, fulfilled_at \
         FROM verified_payments WHERE id = ? LIMIT 1",
    )
    .bind(payment_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub(crate) async fn fetch_payment_for_reconcile(
    pool: &MySqlPool,
    payment_id: i64,
) -> Result<Option<(i64, String, String, i64, String, Option<NaiveDateTime>)>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, gateway, provider_reference, amount_minor, currency, fulfilled_at \
         FROM verified_payments WHERE id = ? LIMIT 1",
    )
    .bind(payment_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub(crate) async fn get_local_refunded_minor(pool: &MySqlPool, payment_id: i64) -> i64 {
    sqlx::query_scalar(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM refund_requests \
         WHERE verified_payment_id = ? AND status IN ('processing', 'succeeded')",
    )
    .bind(payment_id)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn insert_reconciliation_run_matched(
    pool: &MySqlPool,
    payment_id: i64,
    admin_id: u64,
    p_status: &str,
    p_amt: i64,
    p_curr: &str,
    p_refunded: Option<i64>,
    local_refunded: i64,
    amt_ok: bool,
    curr_ok: bool,
    status_ok: bool,
    ref_ok: Option<bool>,
    result: &str,
) -> Result<u64, ApiError> {
    let run_res = sqlx::query(
        "INSERT INTO payment_reconciliation_runs \
         (verified_payment_id, performed_by, provider_status, provider_amount_minor, provider_currency, \
          provider_refunded_minor, local_refunded_minor, amount_matches, currency_matches, status_matches, \
          refunds_match, result, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(payment_id)
    .bind(admin_id)
    .bind(p_status)
    .bind(p_amt)
    .bind(p_curr)
    .bind(p_refunded)
    .bind(local_refunded)
    .bind(amt_ok)
    .bind(curr_ok)
    .bind(status_ok)
    .bind(ref_ok)
    .bind(result)
    .execute(pool)
    .await?;
    Ok(run_res.last_insert_id())
}

pub(crate) async fn insert_reconciliation_run_unavailable(
    pool: &MySqlPool,
    payment_id: i64,
    admin_id: u64,
) -> Result<u64, ApiError> {
    let run_res = sqlx::query(
        "INSERT INTO payment_reconciliation_runs \
         (verified_payment_id, performed_by, result, failure_code, created_at, updated_at) \
         VALUES (?, ?, 'unavailable', 'ProviderUnavailable', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(payment_id)
    .bind(admin_id)
    .execute(pool)
    .await?;
    Ok(run_res.last_insert_id())
}

pub(crate) async fn count_refund_requests(
    pool: &MySqlPool,
    status: &Option<String>,
) -> Result<i64, ApiError> {
    let total =
        sqlx::query_scalar("SELECT COUNT(*) FROM refund_requests WHERE (? IS NULL OR status = ?)")
            .bind(status)
            .bind(status)
            .fetch_one(pool)
            .await?;
    Ok(total)
}

pub(crate) async fn list_refund_requests(
    pool: &MySqlPool,
    status: &Option<String>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<RefundRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE (? IS NULL OR status = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(status)
    .bind(status)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn find_refund_by_idempotency_key_tx(
    tx: &mut Transaction<'_, MySql>,
    idempotency_key: &str,
) -> Result<Option<RefundRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE idempotency_key = ? LIMIT 1",
    )
    .bind(idempotency_key)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

#[allow(clippy::type_complexity)]
pub(crate) async fn lock_verified_payment_for_refund_tx(
    tx: &mut Transaction<'_, MySql>,
    payment_id: i64,
) -> Result<
    Option<(
        i64,
        String,
        i64,
        String,
        Option<String>,
        Option<NaiveDateTime>,
    )>,
    ApiError,
> {
    let row = sqlx::query_as(
        "SELECT id, gateway, amount_minor, currency, fulfillment_type, fulfilled_at \
         FROM verified_payments WHERE id = ? FOR UPDATE",
    )
    .bind(payment_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub(crate) async fn sum_reserved_refunds_tx(
    tx: &mut Transaction<'_, MySql>,
    payment_id: i64,
) -> Result<i64, ApiError> {
    let reserved: i64 = sqlx::query_scalar(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM refund_requests \
         WHERE verified_payment_id = ? AND status IN ('pending', 'approved', 'processing', 'succeeded')",
    )
    .bind(payment_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(reserved)
}

pub(crate) async fn insert_refund_request_tx(
    tx: &mut Transaction<'_, MySql>,
    payment_id: i64,
    amount_minor: i64,
    currency: &str,
    reason: &str,
    idempotency_key: &str,
    admin_id: u64,
) -> Result<RefundRow, ApiError> {
    let res = sqlx::query(
        "INSERT INTO refund_requests \
         (verified_payment_id, amount_minor, currency, reason, status, idempotency_key, requested_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, 'pending', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(payment_id)
    .bind(amount_minor)
    .bind(currency)
    .bind(reason)
    .bind(idempotency_key)
    .bind(admin_id)
    .execute(&mut **tx)
    .await?;
    let refund_id = res.last_insert_id() as i64;
    let created: RefundRow = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE id = ?",
    )
    .bind(refund_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(created)
}

pub(crate) async fn lock_refund_for_update_tx(
    tx: &mut Transaction<'_, MySql>,
    refund_id: i64,
) -> Result<Option<RefundRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE id = ? FOR UPDATE",
    )
    .bind(refund_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub(crate) async fn update_refund_review_tx(
    tx: &mut Transaction<'_, MySql>,
    refund_id: i64,
    new_status: &str,
    admin_id: u64,
    failure_msg: &Option<String>,
) -> Result<RefundRow, ApiError> {
    sqlx::query(
        "UPDATE refund_requests \
         SET status = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP(), failure_message = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(new_status)
    .bind(admin_id)
    .bind(failure_msg)
    .bind(refund_id)
    .execute(&mut **tx)
    .await?;

    let updated: RefundRow = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE id = ?",
    )
    .bind(refund_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(updated)
}

pub(crate) async fn fetch_payment_gateway_ref_currency_tx(
    tx: &mut Transaction<'_, MySql>,
    payment_id: i64,
) -> Result<Option<(String, String, String)>, ApiError> {
    let row = sqlx::query_as(
        "SELECT gateway, provider_reference, currency FROM verified_payments WHERE id = ? LIMIT 1",
    )
    .bind(payment_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub(crate) async fn mark_refund_processing_tx(
    tx: &mut Transaction<'_, MySql>,
    refund_id: i64,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE refund_requests \
         SET status = 'processing', failure_code = NULL, failure_message = NULL, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(refund_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub(crate) async fn finalize_refund_execution(
    pool: &MySqlPool,
    refund_id: i64,
    final_status: &str,
    provider_refund_id: &Option<String>,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE refund_requests \
         SET status = ?, provider_refund_id = ?, executed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(final_status)
    .bind(provider_refund_id)
    .bind(refund_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub(crate) async fn fetch_refund_by_id(
    pool: &MySqlPool,
    refund_id: i64,
) -> Result<RefundRow, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE id = ?",
    )
    .bind(refund_id)
    .fetch_one(pool)
    .await?;
    Ok(row)
}

pub(crate) async fn count_disputes(pool: &MySqlPool) -> Result<i64, ApiError> {
    let total = sqlx::query_scalar("SELECT COUNT(*) FROM payment_disputes")
        .fetch_one(pool)
        .await?;
    Ok(total)
}

#[allow(clippy::type_complexity)]
pub(crate) async fn list_disputes(
    pool: &MySqlPool,
    per_page: u64,
    offset: u64,
) -> Result<
    Vec<(
        i64,
        String,
        String,
        Option<String>,
        Option<i64>,
        Option<i64>,
        Option<String>,
        String,
        Option<String>,
        Option<NaiveDateTime>,
    )>,
    ApiError,
> {
    let rows = sqlx::query_as(
        "SELECT id, gateway, provider_dispute_id, provider_reference, verified_payment_id, \
                amount_minor, currency, status, reason, updated_at \
         FROM payment_disputes ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

#[allow(clippy::type_complexity)]
pub(crate) async fn list_failed_provider_events(
    pool: &MySqlPool,
) -> Result<
    Vec<(
        i64,
        String,
        String,
        String,
        Option<String>,
        String,
        u32,
        Option<String>,
        NaiveDateTime,
    )>,
    ApiError,
> {
    let rows = sqlx::query_as(
        "SELECT id, gateway, event_id, event_type, provider_reference, status, attempts, failure_code, updated_at \
         FROM payment_provider_events \
         WHERE status IN ('failed', 'received') \
         ORDER BY updated_at DESC LIMIT 50",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn get_reconciliation_summary_data(
    pool: &MySqlPool,
) -> (i64, Vec<(String, i64, i64)>, i64, i64) {
    let missing_ledger: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM verified_payments p WHERE p.fulfilled_at IS NOT NULL AND ( \
           (p.purchase_type = 'subscription' AND NOT EXISTS (SELECT 1 FROM subscriptions_transactions t WHERE t.user_id = p.user_id AND t.transaction_id = p.provider_reference AND t.payment_type = p.gateway)) \
           OR \
           (p.purchase_type = 'pay_per_view' AND NOT EXISTS (SELECT 1 FROM payperviewstransactions t WHERE t.user_id = p.user_id AND t.transaction_id = p.provider_reference AND t.payment_type = p.gateway)) \
         )",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);

    let refund_by_curr: Vec<(String, i64, i64)> = sqlx::query_as(
        "SELECT currency, CAST(COALESCE(SUM(amount_minor), 0) AS SIGNED) AS amount_minor, COUNT(*) AS refunds \
         FROM refund_requests WHERE status IN ('processing', 'succeeded') GROUP BY currency",
    )
    .fetch_all(pool)
    .await
    .unwrap_or_default();

    let open_disputes: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM payment_disputes WHERE status NOT IN ('won', 'lost', 'closed')",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);

    let refund_balance_rows: i64 = sqlx::query_scalar(
        "SELECT COUNT(DISTINCT verified_payment_id) FROM refund_requests WHERE status IN ('processing', 'succeeded')",
    )
    .fetch_one(pool)
    .await
    .unwrap_or(0);

    (
        missing_ledger,
        refund_by_curr,
        open_disputes,
        refund_balance_rows,
    )
}

pub(crate) async fn list_reconciliation_history(
    pool: &MySqlPool,
) -> Result<Vec<ReconHistoryRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT r.id, r.verified_payment_id, p.gateway, p.provider_reference, \
                r.provider_status, r.provider_amount_minor, r.provider_currency, \
                r.provider_refunded_minor, r.local_refunded_minor, r.refunds_match, \
                r.amount_matches, r.currency_matches, r.status_matches, r.result, \
                r.failure_code, r.created_at, u.first_name AS performer_first_name, \
                u.last_name AS performer_last_name, u.email AS performer_email \
         FROM payment_reconciliation_runs r \
         JOIN verified_payments p ON p.id = r.verified_payment_id \
         LEFT JOIN users u ON u.id = r.performed_by \
         ORDER BY r.id DESC LIMIT 50",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn fetch_finance_report_payments(
    pool: &MySqlPool,
    from: &Option<String>,
    to: &Option<String>,
) -> Result<Vec<(Option<String>, String, String, i64, i64)>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT CAST(DATE(fulfilled_at) AS CHAR) AS settlement_day, gateway, currency, \
                COUNT(*) AS paid_count, CAST(COALESCE(SUM(amount_minor), 0) AS SIGNED) AS gross_minor \
         FROM verified_payments \
         WHERE fulfilled_at IS NOT NULL \
           AND (? IS NULL OR DATE(fulfilled_at) >= ?) \
           AND (? IS NULL OR DATE(fulfilled_at) <= ?) \
         GROUP BY settlement_day, gateway, currency ORDER BY settlement_day DESC",
    )
    .bind(from)
    .bind(from)
    .bind(to)
    .bind(to)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn fetch_finance_report_refunds(
    pool: &MySqlPool,
    from: &Option<String>,
    to: &Option<String>,
) -> Result<Vec<(Option<String>, String, i64, i64)>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT CAST(DATE(executed_at) AS CHAR) AS settlement_day, currency, \
                COUNT(*) AS refund_count, CAST(COALESCE(SUM(amount_minor), 0) AS SIGNED) AS refund_minor \
         FROM refund_requests \
         WHERE status IN ('processing', 'succeeded') \
           AND (? IS NULL OR DATE(executed_at) >= ?) \
           AND (? IS NULL OR DATE(executed_at) <= ?) \
         GROUP BY settlement_day, currency ORDER BY settlement_day DESC",
    )
    .bind(from)
    .bind(from)
    .bind(to)
    .bind(to)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}
