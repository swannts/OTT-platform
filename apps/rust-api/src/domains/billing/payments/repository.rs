use chrono::NaiveDateTime;
use sqlx::{MySql, MySqlPool, Transaction};

use super::models::{
    BillingPpvRow, BillingSubRow, CouponRow, PlanLimitationRow, PlanRow, PpvContentRow,
    PpvEntertainmentItem, PpvEpisodeItem, PpvTxHistoryRow, PpvVideoItem, RegionalPriceRow,
    ReservationRow, SubscriptionRow, TaxRow, VerifiedPaymentRow,
};
use crate::{shared::get_setting, ApiError};

pub(crate) async fn current_currency(pool: &MySqlPool) -> String {
    if let Ok(Some(code)) = sqlx::query_scalar::<_, String>(
        "SELECT currency_code FROM currencies WHERE is_primary = 1 AND deleted_at IS NULL LIMIT 1",
    )
    .fetch_optional(pool)
    .await
    {
        if !code.trim().is_empty() {
            return code.trim().to_ascii_uppercase();
        }
    }
    if let Ok(Some(code)) = get_setting(pool, "default_currency").await {
        if !code.trim().is_empty() {
            return code.trim().to_ascii_uppercase();
        }
    }
    "USD".to_string()
}

pub(crate) async fn currency_decimal_places(pool: &MySqlPool, code: &str) -> Option<i32> {
    sqlx::query_scalar::<_, i32>(
        "SELECT no_of_decimal FROM currencies WHERE UPPER(currency_code) = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(code.to_ascii_uppercase())
    .fetch_optional(pool)
    .await
    .ok()
    .flatten()
}

pub(crate) async fn find_plan_by_id(
    pool: &MySqlPool,
    id_num: i64,
) -> Result<Option<PlanRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(id_num)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub(crate) async fn find_plan_by_public_id(
    pool: &MySqlPool,
    public_id: &str,
) -> Result<Option<PlanRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE public_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(public_id)
    .fetch_optional(pool)
    .await?;
    Ok(row)
}

pub(crate) async fn list_active_plans_ordered(pool: &MySqlPool) -> Result<Vec<PlanRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE status = 1 AND deleted_at IS NULL ORDER BY level ASC",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn fetch_regional_prices_for_plan(
    pool: &MySqlPool,
    plan_id: i64,
) -> Result<Vec<RegionalPriceRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT country_code, currency_code, CAST(amount AS DOUBLE) AS amount \
         FROM plan_regional_prices WHERE plan_id = ?",
    )
    .bind(plan_id)
    .fetch_all(pool)
    .await
}

pub(crate) async fn fetch_plan_limitations(
    pool: &MySqlPool,
    plan_id: i64,
) -> Vec<PlanLimitationRow> {
    sqlx::query_as(
        "SELECT m.limitation_slug, m.limitation_value, m.`limit`, l.title, l.slug \
         FROM planlimitation_mapping m \
         LEFT JOIN planlimitation l ON l.id = m.planlimitation_id \
         WHERE m.plan_id = ? AND m.deleted_at IS NULL",
    )
    .bind(plan_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default()
}

pub(crate) async fn count_coupon_redeems(
    pool: &MySqlPool,
    coupon_id: i64,
) -> Result<i64, ApiError> {
    let cnt = sqlx::query_scalar("SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ?")
        .bind(coupon_id)
        .fetch_one(pool)
        .await?;
    Ok(cnt)
}

pub(crate) async fn count_coupon_pending_reservations(
    pool: &MySqlPool,
    coupon_id: i64,
) -> Result<i64, ApiError> {
    let cnt = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscription_coupon_reservations \
         WHERE coupon_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(coupon_id)
    .fetch_one(pool)
    .await?;
    Ok(cnt)
}

pub(crate) async fn count_user_coupon_redeems(
    pool: &MySqlPool,
    coupon_id: i64,
    user_id: i64,
) -> Result<i64, ApiError> {
    let cnt = sqlx::query_scalar(
        "SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ? AND user_id = ?",
    )
    .bind(coupon_id)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    Ok(cnt)
}

pub(crate) async fn count_user_coupon_pending_reservations(
    pool: &MySqlPool,
    coupon_id: i64,
    user_id: i64,
) -> Result<i64, ApiError> {
    let cnt = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscription_coupon_reservations \
         WHERE coupon_id = ? AND user_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(coupon_id)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    Ok(cnt)
}

pub(crate) async fn fetch_active_taxes(pool: &MySqlPool) -> Result<Vec<TaxRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT title, `type`, CAST(value AS DOUBLE) AS value FROM taxes WHERE status = 1 AND deleted_at IS NULL",
    )
    .fetch_all(pool)
    .await
}

pub(crate) async fn find_active_coupon_for_plan_by_code(
    pool: &MySqlPool,
    plan_id: i64,
    code: &str,
) -> Result<Option<CouponRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT c.id, c.code, CAST(c.discount AS DOUBLE) AS discount, c.discount_type, \
                c.max_redemptions, c.per_user_limit, CAST(c.expire_date AS CHAR) AS expire_date \
         FROM coupons c \
         JOIN coupon_subscription_plan m ON m.coupon_id = c.id AND m.subscription_plan_id = ? \
         WHERE c.status = 1 AND c.deleted_at IS NULL \
           AND (c.start_date IS NULL OR DATE(c.start_date) <= CURDATE()) \
           AND (c.expire_date IS NULL OR DATE(c.expire_date) >= CURDATE()) \
           AND c.code = ? LIMIT 1",
    )
    .bind(plan_id)
    .bind(code)
    .fetch_optional(pool)
    .await
}

pub(crate) async fn find_active_coupon_for_plan_by_id(
    pool: &MySqlPool,
    plan_id: i64,
    coupon_id: i64,
) -> Result<Option<CouponRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT c.id, c.code, CAST(c.discount AS DOUBLE) AS discount, c.discount_type, \
                c.max_redemptions, c.per_user_limit, CAST(c.expire_date AS CHAR) AS expire_date \
         FROM coupons c \
         JOIN coupon_subscription_plan m ON m.coupon_id = c.id AND m.subscription_plan_id = ? \
         WHERE c.status = 1 AND c.deleted_at IS NULL \
           AND (c.start_date IS NULL OR DATE(c.start_date) <= CURDATE()) \
           AND (c.expire_date IS NULL OR DATE(c.expire_date) >= CURDATE()) \
           AND c.id = ? LIMIT 1",
    )
    .bind(plan_id)
    .bind(coupon_id)
    .fetch_optional(pool)
    .await
}

pub(crate) async fn find_active_coupon_by_code(
    pool: &MySqlPool,
    code: &str,
) -> Result<Option<CouponRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount, discount_type, \
                max_redemptions, per_user_limit, CAST(expire_date AS CHAR) AS expire_date \
         FROM coupons \
         WHERE code = ? AND status = 1 AND deleted_at IS NULL \
           AND (start_date IS NULL OR DATE(start_date) <= CURDATE()) \
           AND (expire_date IS NULL OR DATE(expire_date) >= CURDATE()) \
         LIMIT 1",
    )
    .bind(code)
    .fetch_optional(pool)
    .await
}

pub(crate) async fn count_coupon_plan_mapping(
    pool: &MySqlPool,
    coupon_id: i64,
    plan_id: i64,
) -> i64 {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM coupon_subscription_plan \
         WHERE coupon_id = ? AND subscription_plan_id = ?",
    )
    .bind(coupon_id)
    .bind(plan_id)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
}

pub(crate) async fn resolve_ppv_content(
    pool: &MySqlPool,
    content_type: &str,
    id: i64,
) -> Result<Option<PpvContentRow>, ApiError> {
    let row = match content_type {
        "movie" | "tvshow" => {
            sqlx::query_as(
                "SELECT id, name, CAST(price AS DOUBLE) AS price, \
                        CAST(discount AS DOUBLE) AS discount_percentage, \
                        available_for, access_duration \
                 FROM entertainments WHERE id = ? AND deleted_at IS NULL LIMIT 1",
            )
            .bind(id)
            .fetch_optional(pool)
            .await?
        }
        "video" => {
            sqlx::query_as(
                "SELECT id, name, CAST(price AS DOUBLE) AS price, \
                        CAST(discount AS DOUBLE) AS discount_percentage, \
                        available_for, access_duration \
                 FROM videos WHERE id = ? AND deleted_at IS NULL LIMIT 1",
            )
            .bind(id)
            .fetch_optional(pool)
            .await?
        }
        "episode" => {
            sqlx::query_as(
                "SELECT id, name, CAST(price AS DOUBLE) AS price, \
                        CAST(discount AS DOUBLE) AS discount_percentage, \
                        available_for, access_duration \
                 FROM episodes WHERE id = ? AND deleted_at IS NULL LIMIT 1",
            )
            .bind(id)
            .fetch_optional(pool)
            .await?
        }
        "season" => {
            sqlx::query_as(
                "SELECT id, name, CAST(price AS DOUBLE) AS price, \
                        CAST(discount AS DOUBLE) AS discount_percentage, \
                        available_for, access_duration \
                 FROM seasons WHERE id = ? AND deleted_at IS NULL LIMIT 1",
            )
            .bind(id)
            .fetch_optional(pool)
            .await?
        }
        _ => None,
    };
    Ok(row)
}

pub(crate) async fn fetch_latest_active_subscription(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Option<SubscriptionRow>, ApiError> {
    let sub = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;
    Ok(sub)
}

pub(crate) async fn fetch_billing_subscriptions(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<BillingSubRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT s.id, p.name AS plan_name, CAST(p.price AS DOUBLE) AS plan_price, \
                CAST(t.amount AS DOUBLE) AS tx_amount, s.start_date, s.end_date, s.status, t.payment_type \
         FROM subscriptions s \
         LEFT JOIN plan p ON p.id = s.plan_id \
         LEFT JOIN subscriptions_transactions t ON t.subscriptions_id = s.id AND t.deleted_at IS NULL \
         WHERE s.user_id = ? AND s.deleted_at IS NULL \
         ORDER BY s.id DESC",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn fetch_billing_ppvs(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<BillingPpvRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT t.id, e.name AS content_name, CAST(t.amount AS DOUBLE) AS amount, \
                t.payment_type, t.created_at \
         FROM payperviewstransactions t \
         LEFT JOIN pay_per_views pv ON pv.id = t.pay_per_view_id \
         LEFT JOIN entertainments e ON e.id = pv.movie_id \
         WHERE t.user_id = ? \
         ORDER BY t.id DESC",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn find_plan_by_store_product(
    pool: &MySqlPool,
    product_id: &str,
    base_id: &str,
) -> Result<Option<PlanRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE status = 1 AND deleted_at IS NULL \
           AND (apple_identifier = ? OR android_identifier = ? OR android_identifier = ?) \
         LIMIT 1",
    )
    .bind(product_id)
    .bind(product_id)
    .bind(base_id)
    .fetch_optional(pool)
    .await
}

pub(crate) async fn update_subscription_start_date(
    pool: &MySqlPool,
    sub_id: i64,
    start_date: NaiveDateTime,
) {
    let _ = sqlx::query("UPDATE subscriptions SET start_date = ? WHERE id = ?")
        .bind(start_date)
        .bind(sub_id)
        .execute(pool)
        .await;
}

pub(crate) async fn update_subscription_end_date(
    pool: &MySqlPool,
    sub_id: i64,
    end_date: NaiveDateTime,
) {
    let _ = sqlx::query("UPDATE subscriptions SET end_date = ? WHERE id = ?")
        .bind(end_date)
        .bind(sub_id)
        .execute(pool)
        .await;
}

pub(crate) async fn fetch_subscription_row_by_id(
    pool: &MySqlPool,
    sub_id: i64,
) -> Result<Option<SubscriptionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE id = ? LIMIT 1",
    )
    .bind(sub_id)
    .fetch_optional(pool)
    .await
}

pub(crate) async fn deactivate_revenuecat_subscriptions(
    pool: &MySqlPool,
    user_id: i64,
) -> Result<Option<SubscriptionRow>, ApiError> {
    sqlx::query(
        "UPDATE subscriptions s \
         JOIN subscriptions_transactions t ON t.subscriptions_id = s.id \
         SET s.status = 'inactive', s.updated_at = UTC_TIMESTAMP() \
         WHERE s.user_id = ? AND s.status = 'active' \
           AND t.payment_type IN ('in_app_purchase', 'revenuecat')",
    )
    .bind(user_id)
    .execute(pool)
    .await?;

    let active: Option<SubscriptionRow> = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;

    sqlx::query("UPDATE users SET is_subscribe = ? WHERE id = ?")
        .bind(if active.is_some() { 1 } else { 0 })
        .bind(user_id)
        .execute(pool)
        .await?;

    Ok(active)
}

pub(crate) async fn lock_active_subscription_for_cancel_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: u64,
) -> Option<i64> {
    sqlx::query_scalar(
        "SELECT id FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1 FOR UPDATE",
    )
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await
    .ok()
    .flatten()
}

pub(crate) async fn deactivate_subscription_and_user_tx(
    tx: &mut Transaction<'_, MySql>,
    sub_id: i64,
    user_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE subscriptions SET status = 'inactive', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(sub_id)
    .execute(&mut **tx)
    .await?;

    let _ =
        sqlx::query("UPDATE users SET is_subscribe = 0, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(user_id)
            .execute(&mut **tx)
            .await;
    Ok(())
}

pub(crate) async fn lock_coupon_for_reservation_tx(
    tx: &mut Transaction<'_, MySql>,
    coupon_id: i64,
) -> Result<Option<CouponRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount, discount_type, \
                max_redemptions, per_user_limit, CAST(expire_date AS CHAR) AS expire_date \
         FROM coupons WHERE id = ? AND status = 1 AND deleted_at IS NULL \
           AND (start_date IS NULL OR DATE(start_date) <= CURDATE()) \
           AND (expire_date IS NULL OR DATE(expire_date) >= CURDATE()) \
         FOR UPDATE",
    )
    .bind(coupon_id)
    .fetch_optional(&mut **tx)
    .await
}

pub(crate) async fn count_coupon_redeems_tx(
    tx: &mut Transaction<'_, MySql>,
    coupon_id: i64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar("SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ?")
        .bind(coupon_id)
        .fetch_one(&mut **tx)
        .await
}

pub(crate) async fn count_coupon_pending_reservations_tx(
    tx: &mut Transaction<'_, MySql>,
    coupon_id: i64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscription_coupon_reservations \
         WHERE coupon_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(coupon_id)
    .fetch_one(&mut **tx)
    .await
}

pub(crate) async fn count_user_coupon_redeems_tx(
    tx: &mut Transaction<'_, MySql>,
    coupon_id: i64,
    user_id: i64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ? AND user_id = ?",
    )
    .bind(coupon_id)
    .bind(user_id)
    .fetch_one(&mut **tx)
    .await
}

pub(crate) async fn count_user_coupon_pending_reservations_tx(
    tx: &mut Transaction<'_, MySql>,
    coupon_id: i64,
    user_id: i64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscription_coupon_reservations \
         WHERE coupon_id = ? AND user_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(coupon_id)
    .bind(user_id)
    .fetch_one(&mut **tx)
    .await
}

pub(crate) async fn insert_coupon_reservation_tx(
    tx: &mut Transaction<'_, MySql>,
    token: &str,
    coupon_id: i64,
    user_id: i64,
    expires_at: NaiveDateTime,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO subscription_coupon_reservations \
         (token, coupon_id, user_id, status, expires_at, created_at, updated_at) \
         VALUES (?, ?, ?, 'pending', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(token)
    .bind(coupon_id)
    .bind(user_id)
    .bind(expires_at)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub(crate) async fn bind_coupon_reservation_row(
    pool: &MySqlPool,
    tok: &str,
    provider: &str,
    provider_reference: &str,
) {
    let _ = sqlx::query(
        "UPDATE subscription_coupon_reservations \
         SET provider = ?, provider_reference = ?, updated_at = UTC_TIMESTAMP() \
         WHERE token = ? AND status = 'pending'",
    )
    .bind(provider)
    .bind(provider_reference)
    .bind(tok)
    .execute(pool)
    .await;
}

pub(crate) async fn release_coupon_reservation_row(pool: &MySqlPool, tok: &str) {
    let _ = sqlx::query(
        "UPDATE subscription_coupon_reservations \
         SET status = 'released', updated_at = UTC_TIMESTAMP() \
         WHERE token = ? AND status = 'pending'",
    )
    .bind(tok)
    .execute(pool)
    .await;
}

pub(crate) async fn lock_coupon_reservation_tx(
    tx: &mut Transaction<'_, MySql>,
    token: &str,
) -> Result<Option<ReservationRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, coupon_id, user_id, status, subscription_id \
         FROM subscription_coupon_reservations WHERE token = ? FOR UPDATE",
    )
    .bind(token)
    .fetch_optional(&mut **tx)
    .await
}

pub(crate) async fn lock_coupon_code_discount_tx(
    tx: &mut Transaction<'_, MySql>,
    coupon_id: i64,
) -> Result<Option<(i64, String, f64)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount FROM coupons WHERE id = ? FOR UPDATE",
    )
    .bind(coupon_id)
    .fetch_optional(&mut **tx)
    .await
}

pub(crate) async fn insert_coupon_redeem_tx(
    tx: &mut Transaction<'_, MySql>,
    code: &str,
    discount: f64,
    user_id: i64,
    coupon_id: i64,
    subscription_id: i64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO user_coupon_redeem \
         (coupon_code, discount, user_id, coupon_id, booking_id, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(code)
    .bind(discount)
    .bind(user_id)
    .bind(coupon_id)
    .bind(subscription_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub(crate) async fn mark_coupon_reservation_redeemed_tx(
    tx: &mut Transaction<'_, MySql>,
    subscription_id: i64,
    reservation_id: i64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE subscription_coupon_reservations \
         SET status = 'redeemed', redeemed_at = UTC_TIMESTAMP(), subscription_id = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(subscription_id)
    .bind(reservation_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn activate_user_subscription_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: i64,
    plan: &PlanRow,
    start_date: NaiveDateTime,
    end_date: NaiveDateTime,
    amount: f64,
    payment_type: &str,
    transaction_id: &str,
    promotion_id: Option<i64>,
    currency: &str,
    snapshot: &str,
) -> Result<i64, sqlx::Error> {
    sqlx::query(
        "UPDATE subscriptions SET status = 'inactive', updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND status = 'active'",
    )
    .bind(user_id)
    .execute(&mut **tx)
    .await?;

    let res = sqlx::query(
        "INSERT INTO subscriptions \
         (plan_id, user_id, start_date, end_date, status, amount, discount_percentage, \
          total_amount, name, identifier, `type`, duration, level, plan_type, coupon_id, created_at, updated_at) \
         VALUES (?, ?, ?, ?, 'active', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(plan.id)
    .bind(user_id)
    .bind(start_date)
    .bind(end_date)
    .bind(plan.price)
    .bind(plan.discount_percentage.unwrap_or(0.0))
    .bind(amount)
    .bind(&plan.name)
    .bind(&plan.identifier)
    .bind(&plan.duration)
    .bind(plan.duration_value.unwrap_or(1))
    .bind(plan.level)
    .bind(snapshot)
    .bind(promotion_id)
    .execute(&mut **tx)
    .await?;

    let sub_id = res.last_insert_id() as i64;

    sqlx::query(
        "INSERT INTO subscriptions_transactions \
         (subscriptions_id, user_id, amount, currency_code, payment_type, payment_status, transaction_id, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, 'paid', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(sub_id)
    .bind(user_id)
    .bind(amount)
    .bind(currency.to_ascii_uppercase())
    .bind(payment_type)
    .bind(transaction_id)
    .execute(&mut **tx)
    .await?;

    sqlx::query("UPDATE users SET is_subscribe = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;

    Ok(sub_id)
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn activate_ppv_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: i64,
    content: &PpvContentRow,
    content_type: &str,
    amount: f64,
    payment_type: &str,
    transaction_id: &str,
    view_expiry: NaiveDateTime,
    access_duration: i32,
) -> Result<i64, sqlx::Error> {
    let res = sqlx::query(
        "INSERT INTO pay_per_views \
         (user_id, movie_id, `type`, content_price, price, discount_percentage, view_expiry_date, \
          access_duration, available_for, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(content.id)
    .bind(content_type)
    .bind(content.price.unwrap_or(0.0))
    .bind(amount)
    .bind(content.discount_percentage.unwrap_or(0.0))
    .bind(view_expiry)
    .bind(access_duration)
    .bind(access_duration)
    .execute(&mut **tx)
    .await?;

    let ppv_id = res.last_insert_id() as i64;

    sqlx::query(
        "INSERT INTO payperviewstransactions \
         (user_id, amount, payment_type, payment_status, transaction_id, pay_per_view_id, created_at, updated_at) \
         VALUES (?, ?, ?, 'paid', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(amount)
    .bind(payment_type)
    .bind(transaction_id)
    .bind(ppv_id)
    .execute(&mut **tx)
    .await?;

    Ok(ppv_id)
}

pub(crate) async fn insert_ignore_verified_payment(
    pool: &MySqlPool,
    gateway: &str,
    provider_reference: &str,
    user_id: i64,
    purchase_type: &str,
    purchase_id: i64,
    amount_minor: i64,
    currency: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT IGNORE INTO verified_payments \
         (gateway, provider_reference, user_id, purchase_type, purchase_id, amount_minor, currency, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(gateway)
    .bind(provider_reference)
    .bind(user_id)
    .bind(purchase_type)
    .bind(purchase_id)
    .bind(amount_minor)
    .bind(currency)
    .execute(pool)
    .await?;
    Ok(())
}

pub(crate) async fn lock_verified_payment_tx(
    tx: &mut Transaction<'_, MySql>,
    gateway: &str,
    provider_reference: &str,
) -> Result<VerifiedPaymentRow, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, user_id, purchase_type, purchase_id, amount_minor, currency, fulfillment_id, fulfilled_at \
         FROM verified_payments WHERE gateway = ? AND provider_reference = ? FOR UPDATE",
    )
    .bind(gateway)
    .bind(provider_reference)
    .fetch_one(&mut **tx)
    .await
}

pub(crate) async fn find_active_plan_tx(
    tx: &mut Transaction<'_, MySql>,
    plan_id: i64,
) -> Result<PlanRow, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE id = ? AND status = 1 AND deleted_at IS NULL LIMIT 1",
    )
    .bind(plan_id)
    .fetch_one(&mut **tx)
    .await
}

pub(crate) async fn mark_verified_payment_fulfilled_tx(
    tx: &mut Transaction<'_, MySql>,
    fulfillment_type: &str,
    fulfillment_id: i64,
    receipt_id: i64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE verified_payments \
         SET fulfillment_type = ?, fulfillment_id = ?, fulfilled_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(fulfillment_type)
    .bind(fulfillment_id)
    .bind(receipt_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub(crate) async fn lock_user_for_update_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: i64,
) -> Result<(), ApiError> {
    let _: Option<i64> = sqlx::query_scalar("SELECT id FROM users WHERE id = ? FOR UPDATE")
        .bind(user_id)
        .fetch_optional(&mut **tx)
        .await?;
    Ok(())
}

pub(crate) async fn find_active_trial_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: i64,
    plan_id: i64,
) -> Result<Option<SubscriptionRow>, ApiError> {
    let row = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE user_id = ? AND plan_id = ? AND is_trial = 1 AND status = 'active' LIMIT 1",
    )
    .bind(user_id)
    .bind(plan_id)
    .fetch_optional(&mut **tx)
    .await?;
    Ok(row)
}

pub(crate) async fn count_user_prior_subscriptions_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: i64,
) -> Result<i64, ApiError> {
    let cnt = sqlx::query_scalar("SELECT COUNT(*) FROM subscriptions WHERE user_id = ?")
        .bind(user_id)
        .fetch_one(&mut **tx)
        .await?;
    Ok(cnt)
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn insert_trial_subscription_tx(
    tx: &mut Transaction<'_, MySql>,
    plan: &PlanRow,
    user_id: i64,
    start: NaiveDateTime,
    end: NaiveDateTime,
    trial_days: i32,
    snapshot: &str,
) -> Result<SubscriptionRow, ApiError> {
    let res = sqlx::query(
        "INSERT INTO subscriptions \
         (plan_id, user_id, start_date, end_date, status, is_trial, amount, total_amount, \
          name, identifier, `type`, duration, level, plan_type, created_at, updated_at) \
         VALUES (?, ?, ?, ?, 'active', 1, ?, 0, ?, ?, 'trial', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(plan.id)
    .bind(user_id)
    .bind(start)
    .bind(end)
    .bind(plan.price)
    .bind(&plan.name)
    .bind(&plan.identifier)
    .bind(trial_days)
    .bind(plan.level)
    .bind(snapshot)
    .execute(&mut **tx)
    .await?;

    let sub_id = res.last_insert_id() as i64;
    sqlx::query("UPDATE users SET is_subscribe = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await?;

    let sub: SubscriptionRow = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE id = ?",
    )
    .bind(sub_id)
    .fetch_one(&mut **tx)
    .await?;
    Ok(sub)
}

pub(crate) async fn fetch_subscription_row_tx(
    tx: &mut Transaction<'_, MySql>,
    sub_id: i64,
) -> Option<SubscriptionRow> {
    sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE id = ?",
    )
    .bind(sub_id)
    .fetch_optional(&mut **tx)
    .await
    .ok()
    .flatten()
}

#[allow(clippy::type_complexity)]
pub(crate) async fn fetch_ppv_row_by_id(
    pool: &MySqlPool,
    id: i64,
) -> Option<(i64, i64, i64, String, f64, Option<NaiveDateTime>)> {
    sqlx::query_as(
        "SELECT id, user_id, movie_id, `type`, CAST(price AS DOUBLE) AS price, view_expiry_date \
         FROM pay_per_views WHERE id = ?",
    )
    .bind(id)
    .fetch_optional(pool)
    .await
    .ok()
    .flatten()
}

pub(crate) async fn find_stripe_verified_payment_for_user(
    pool: &MySqlPool,
    intent_id: &str,
    user_id: i64,
) -> Option<VerifiedPaymentRow> {
    sqlx::query_as(
        "SELECT id, user_id, purchase_type, purchase_id, amount_minor, currency, fulfillment_id, fulfilled_at \
         FROM verified_payments WHERE gateway = 'stripe' AND provider_reference = ? AND user_id = ? LIMIT 1",
    )
    .bind(intent_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await
    .ok()
    .flatten()
}

pub(crate) async fn list_ppv_entertainments_all(
    pool: &MySqlPool,
    is_restricted: Option<i8>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<PpvEntertainmentItem>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, name, `type`, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, description, poster_url, thumbnail_url, is_restricted, movie_access \
         FROM entertainments WHERE status = 1 AND movie_access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(is_restricted)
    .bind(is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_ppv_movies_only(
    pool: &MySqlPool,
    is_restricted: Option<i8>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<PpvEntertainmentItem>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, name, `type`, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, description, poster_url, thumbnail_url, is_restricted, movie_access \
         FROM entertainments WHERE status = 1 AND `type` = 'movie' AND movie_access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(is_restricted)
    .bind(is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_ppv_videos(
    pool: &MySqlPool,
    is_restricted: Option<i8>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<PpvVideoItem>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, name, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, poster_url, is_restricted, access \
         FROM videos WHERE status = 1 AND access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(is_restricted)
    .bind(is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_ppv_episodes(
    pool: &MySqlPool,
    is_restricted: Option<i8>,
    per_page: u64,
    offset: u64,
) -> Result<Vec<PpvEpisodeItem>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT id, name, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, poster_url, is_restricted, access \
         FROM episodes WHERE status = 1 AND access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(is_restricted)
    .bind(is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_unlocked_entertainments(
    pool: &MySqlPool,
    user_id: u64,
    ent_type: &str,
) -> Result<Vec<PpvEntertainmentItem>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT e.id, e.name, e.`type`, e.slug, CAST(e.price AS DOUBLE) AS price, \
                CAST(e.discount AS DOUBLE) AS discount, e.access_duration, e.available_for, \
                e.description, e.poster_url, e.thumbnail_url, e.is_restricted, e.movie_access \
         FROM entertainments e \
         WHERE e.movie_access = 'pay-per-view' AND e.`type` = ? AND e.status = 1 AND e.deleted_at IS NULL \
           AND EXISTS ( \
             SELECT 1 FROM pay_per_views p WHERE p.movie_id = e.id AND p.user_id = ? AND p.`type` = ? \
               AND (p.view_expiry_date IS NULL OR p.view_expiry_date > UTC_TIMESTAMP()) \
               AND (p.first_play_date IS NULL OR DATE_ADD(p.first_play_date, INTERVAL p.access_duration DAY) > UTC_TIMESTAMP()) \
           )",
    )
    .bind(ent_type)
    .bind(user_id)
    .bind(ent_type)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_unlocked_videos(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<PpvVideoItem>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT v.id, v.name, v.slug, CAST(v.price AS DOUBLE) AS price, \
                CAST(v.discount AS DOUBLE) AS discount, v.access_duration, v.available_for, \
                v.poster_url, v.is_restricted, v.access \
         FROM videos v \
         WHERE v.access = 'pay-per-view' AND v.status = 1 AND v.deleted_at IS NULL \
           AND EXISTS ( \
             SELECT 1 FROM pay_per_views p WHERE p.movie_id = v.id AND p.user_id = ? AND p.`type` = 'video' \
               AND (p.view_expiry_date IS NULL OR p.view_expiry_date > UTC_TIMESTAMP()) \
               AND (p.first_play_date IS NULL OR DATE_ADD(p.first_play_date, INTERVAL p.access_duration DAY) > UTC_TIMESTAMP()) \
           )",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn list_unlocked_episodes(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Vec<PpvEpisodeItem>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT ep.id, ep.name, ep.slug, CAST(ep.price AS DOUBLE) AS price, \
                CAST(ep.discount AS DOUBLE) AS discount, ep.access_duration, ep.available_for, \
                ep.poster_url, ep.is_restricted, ep.access \
         FROM episodes ep \
         WHERE ep.access = 'pay-per-view' AND ep.status = 1 AND ep.deleted_at IS NULL \
           AND EXISTS ( \
             SELECT 1 FROM pay_per_views p WHERE p.movie_id = ep.id AND p.user_id = ? AND p.`type` = 'episode' \
               AND (p.view_expiry_date IS NULL OR p.view_expiry_date > UTC_TIMESTAMP()) \
               AND (p.first_play_date IS NULL OR DATE_ADD(p.first_play_date, INTERVAL p.access_duration DAY) > UTC_TIMESTAMP()) \
           )",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn set_ppv_first_play_date(
    pool: &MySqlPool,
    user_id: u64,
    entertainment_id: i64,
    entertainment_type: &str,
) -> Result<(), ApiError> {
    sqlx::query(
        "UPDATE pay_per_views \
         SET first_play_date = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND movie_id = ? AND `type` = ? \
           AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP()) \
           AND first_play_date IS NULL",
    )
    .bind(user_id)
    .bind(entertainment_id)
    .bind(entertainment_type)
    .execute(pool)
    .await?;
    Ok(())
}

pub(crate) async fn count_user_ppv_history(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<i64, ApiError> {
    let total = sqlx::query_scalar("SELECT COUNT(*) FROM pay_per_views WHERE user_id = ?")
        .bind(user_id)
        .fetch_one(pool)
        .await?;
    Ok(total)
}

pub(crate) async fn list_user_ppv_history(
    pool: &MySqlPool,
    user_id: u64,
    per_page: u64,
    offset: u64,
) -> Result<Vec<PpvTxHistoryRow>, ApiError> {
    let rows = sqlx::query_as(
        "SELECT pv.id, pv.movie_id, pv.`type`, CAST(pv.price AS DOUBLE) AS price, \
                CAST(pv.content_price AS DOUBLE) AS content_price, \
                CAST(pv.discount_percentage AS DOUBLE) AS discount_percentage, \
                pv.view_expiry_date, pv.access_duration, pv.created_at, \
                t.payment_type, t.payment_status, t.transaction_id \
         FROM pay_per_views pv \
         LEFT JOIN payperviewstransactions t ON t.pay_per_view_id = pv.id \
         WHERE pv.user_id = ? \
         ORDER BY pv.created_at DESC LIMIT ? OFFSET ?",
    )
    .bind(user_id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await?;
    Ok(rows)
}

pub(crate) async fn get_episode_access(
    pool: &MySqlPool,
    episode_id: i64,
) -> Option<Option<String>> {
    sqlx::query_scalar("SELECT access FROM episodes WHERE id = ? AND deleted_at IS NULL LIMIT 1")
        .bind(episode_id)
        .fetch_optional(pool)
        .await
        .ok()
}

pub(crate) async fn count_active_ppv_purchase(
    pool: &MySqlPool,
    user_id: u64,
    content_id: i64,
    content_type: &str,
) -> i64 {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM pay_per_views \
         WHERE user_id = ? AND movie_id = ? AND `type` = ? \
           AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP()) \
           AND (first_play_date IS NULL OR DATE_ADD(first_play_date, INTERVAL access_duration DAY) > UTC_TIMESTAMP())",
    )
    .bind(user_id)
    .bind(content_id)
    .bind(content_type)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
}

pub(crate) async fn get_movie_access(pool: &MySqlPool, movie_id: i64) -> Option<Option<String>> {
    sqlx::query_scalar(
        "SELECT movie_access FROM entertainments WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(movie_id)
    .fetch_optional(pool)
    .await
    .ok()
}
