use axum::{
    extract::{Query, State},
    http::{HeaderMap, StatusCode},
    response::IntoResponse,
    routing::{get, post},
    Json, Router,
};
use chrono::{DateTime, Duration, NaiveDateTime, Utc};
use hmac::{Hmac, Mac};
use reqwest::Client;
use serde::Deserialize;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::{FromRow, MySql, MySqlPool, Transaction};
use uuid::Uuid;

use crate::{
    shared::{
        authenticate, authenticate_optional, get_setting, get_settings, ok_response,
        pagination_bounds, storage_url, AuthUser,
    },
    ApiError, AppState,
};

type HmacSha256 = Hmac<Sha256>;

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/payment-methods", get(get_payment_methods))
        .route("/api/v3/subscription/plans", get(get_subscription_plans))
        .route(
            "/api/v3/subscription/calculate-price",
            post(calculate_subscription_price),
        )
        .route("/api/v3/coupon/validate", post(validate_coupon))
        .route(
            "/api/v3/pay-per-view/calculate-price",
            post(calculate_pay_per_view_price),
        )
        .route("/api/v3/user/subscription", get(get_user_subscription))
        .route("/api/v3/user/billing-history", get(get_billing_history))
        .route(
            "/api/v3/user/subscription/sync-in-app-purchase",
            post(sync_in_app_purchase_subscription),
        )
        .route("/api/v3/subscription/cancel", post(cancel_subscription))
        .route(
            "/api/v3/subscription/process-payment",
            post(process_subscription_payment),
        )
        .route(
            "/api/v3/subscription/verify-payment",
            post(verify_subscription_payment),
        )
        .route(
            "/api/v3/mobile/payment-intent",
            post(create_mobile_payment_intent),
        )
        .route(
            "/api/v3/mobile/verify-payment-intent",
            post(verify_mobile_payment_intent),
        )
        .route(
            "/api/v3/pay-per-view/process-payment",
            post(process_pay_per_view_payment),
        )
        .route(
            "/api/v3/pay-per-view/verify-payment",
            post(verify_pay_per_view_payment),
        )
        .route("/api/v2/pay-per-view-list", get(pay_per_view_list_v2_v3))
        .route("/api/v3/pay-per-view-list", get(pay_per_view_list_v2_v3))
        .route("/api/pay-per-view-list", get(pay_per_view_list_v2_v3))
        .route("/api/movies-pay-per-view", get(ppv_movies_list))
        .route("/api/videos-pay-per-view", get(ppv_videos_list))
        .route("/api/episodes-pay-per-view", get(ppv_episodes_list))
        .route("/api/ppv/movies", get(ppv_movies_list))
        .route("/api/ppv/videos", get(ppv_videos_list))
        .route("/api/ppv/episodes", get(ppv_episodes_list))
        .route("/api/unlocked-content", get(unlocked_content))
        .route("/api/v3/rented-content-list", get(rented_content_list_v3))
        .route(
            "/api/save-payment-pay-per-view",
            post(save_payment_pay_per_view),
        )
        .route("/api/start-date", post(set_start_date))
        .route("/api/transaction-history", get(transaction_history))
        .route("/api/check-episode-purchase", get(check_episode_purchase))
        .route("/api/check-movie-purchase", get(check_movie_purchase))
}

fn error_response(status: StatusCode, message: &str) -> (StatusCode, Json<Value>) {
    (
        status,
        Json(json!({
            "status": false,
            "message": message,
        })),
    )
}

#[derive(Debug, Clone, FromRow)]
pub(crate) struct PlanRow {
    pub id: i64,
    pub public_id: Option<String>,
    pub name: String,
    pub name_translations: Option<String>,
    pub identifier: Option<String>,
    pub android_identifier: Option<String>,
    pub apple_identifier: Option<String>,
    pub price: f64,
    pub discount: Option<i8>,
    pub discount_percentage: Option<f64>,
    pub total_price: Option<f64>,
    pub level: i32,
    pub duration: Option<String>,
    pub duration_value: Option<i32>,
    pub trial_days: Option<i32>,
    pub description: Option<String>,
    pub status: i8,
}

#[derive(Debug, Clone, FromRow)]
struct RegionalPriceRow {
    country_code: String,
    currency_code: String,
    amount: f64,
}

#[derive(Debug, Clone, FromRow)]
struct PlanLimitationRow {
    limitation_slug: Option<String>,
    limitation_value: Option<i8>,
    limit: Option<String>,
    title: Option<String>,
    slug: Option<String>,
}

#[derive(Debug, Clone, FromRow)]
struct CouponRow {
    id: i64,
    code: String,
    discount: f64,
    discount_type: String,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
    expire_date: Option<String>,
}

#[derive(Debug, Clone, FromRow)]
struct TaxRow {
    title: String,
    #[sqlx(rename = "type")]
    tax_type: String,
    value: f64,
}

#[derive(Debug, Clone)]
struct ResolvedPricing {
    amount: f64,
    discounted_amount: f64,
    currency: String,
    decimal_places: i32,
    country_code: Option<String>,
    regional: bool,
}

pub(crate) fn currency_multiplier(currency: &str, gateway: &str) -> i64 {
    if gateway.eq_ignore_ascii_case("paystack") {
        return 100;
    }
    let upper = currency.to_ascii_uppercase();
    let zero_decimal = matches!(
        upper.as_str(),
        "BIF"
            | "CLP"
            | "DJF"
            | "GNF"
            | "JPY"
            | "KMF"
            | "KRW"
            | "MGA"
            | "PYG"
            | "RWF"
            | "VND"
            | "VUV"
            | "XAF"
            | "XOF"
            | "XPF"
    ) || (gateway.eq_ignore_ascii_case("razorpay") && upper == "UGX");
    if zero_decimal {
        1
    } else {
        100
    }
}

fn round_dp(val: f64, dp: i32) -> f64 {
    if dp <= 0 {
        val.round()
    } else {
        let factor = 10_f64.powi(dp);
        (val * factor).round() / factor
    }
}

pub(crate) fn to_minor_units(amount: f64, currency: &str, gateway: &str) -> i64 {
    (amount * currency_multiplier(currency, gateway) as f64).round() as i64
}

async fn current_currency(pool: &MySqlPool) -> String {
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

async fn currency_decimal_places(pool: &MySqlPool, code: &str) -> Option<i32> {
    sqlx::query_scalar::<_, i32>(
        "SELECT no_of_decimal FROM currencies WHERE UPPER(currency_code) = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(code.to_ascii_uppercase())
    .fetch_optional(pool)
    .await
    .ok()
    .flatten()
}

fn resolve_country_header(headers: &HeaderMap) -> Option<String> {
    for key in ["cf-ipcountry", "x-country-code", "x-vercel-ip-country"] {
        if let Some(val) = headers.get(key).and_then(|v| v.to_str().ok()) {
            let trimmed = val.trim().to_ascii_uppercase();
            if trimmed.len() == 2
                && trimmed.chars().all(|c| c.is_ascii_uppercase())
                && trimmed != "XX"
            {
                return Some(trimmed);
            }
        }
    }
    None
}

async fn find_plan_by_identifier(
    pool: &MySqlPool,
    identifier: &Value,
) -> Result<Option<PlanRow>, ApiError> {
    let id_str = match identifier {
        Value::Number(n) => n.to_string(),
        Value::String(s) => s.trim().to_string(),
        _ => return Ok(None),
    };
    if id_str.is_empty() {
        return Ok(None);
    }
    let row: Option<PlanRow> = if let Ok(id_num) = id_str.parse::<i64>() {
        sqlx::query_as(
            "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                    identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                    discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                    CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                    trial_days, description, status \
             FROM plan WHERE id = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(id_num)
        .fetch_optional(pool)
        .await?
    } else {
        sqlx::query_as(
            "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                    identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                    discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                    CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                    trial_days, description, status \
             FROM plan WHERE public_id = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(&id_str)
        .fetch_optional(pool)
        .await?
    };
    Ok(row)
}

async fn resolve_plan_pricing(
    pool: &MySqlPool,
    plan: &PlanRow,
    headers: &HeaderMap,
) -> Result<ResolvedPricing, (StatusCode, Json<Value>)> {
    let regional_prices: Vec<RegionalPriceRow> = sqlx::query_as(
        "SELECT country_code, currency_code, CAST(amount AS DOUBLE) AS amount \
         FROM plan_regional_prices WHERE plan_id = ?",
    )
    .bind(plan.id)
    .fetch_all(pool)
    .await
    .map_err(|_| error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error"))?;

    let discount_pct = plan.discount_percentage.unwrap_or(0.0).clamp(0.0, 100.0);

    if regional_prices.is_empty() {
        let code = current_currency(pool).await;
        let dp = currency_decimal_places(pool, &code).await.unwrap_or(2);
        if dp != 0 && dp != 2 {
            return Err(error_response(
                StatusCode::UNPROCESSABLE_ENTITY,
                "The configured currency precision is not supported by the payment providers.",
            ));
        }
        let discounted = round_dp(plan.price - (plan.price * discount_pct / 100.0), dp);
        return Ok(ResolvedPricing {
            amount: plan.price,
            discounted_amount: discounted,
            currency: code,
            decimal_places: dp,
            country_code: None,
            regional: false,
        });
    }

    let country = resolve_country_header(headers).ok_or_else(|| {
        error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Regional pricing requires a trusted country signal from the configured edge.",
        )
    })?;

    let matched = regional_prices
        .into_iter()
        .find(|rp| rp.country_code.eq_ignore_ascii_case(&country))
        .ok_or_else(|| {
            error_response(
                StatusCode::UNPROCESSABLE_ENTITY,
                "A price is not configured for this territory.",
            )
        })?;

    let code = matched.currency_code.to_ascii_uppercase();
    let dp = currency_decimal_places(pool, &code).await.unwrap_or(2);
    let discounted = round_dp(matched.amount - (matched.amount * discount_pct / 100.0), dp);
    Ok(ResolvedPricing {
        amount: matched.amount,
        discounted_amount: discounted,
        currency: code,
        decimal_places: dp,
        country_code: Some(country),
        regional: true,
    })
}

async fn plan_limitations_json(pool: &MySqlPool, plan_id: i64) -> Vec<Value> {
    let rows: Vec<PlanLimitationRow> = sqlx::query_as(
        "SELECT m.limitation_slug, m.limitation_value, m.`limit`, l.title, l.slug \
         FROM planlimitation_mapping m \
         LEFT JOIN planlimitation l ON l.id = m.planlimitation_id \
         WHERE m.plan_id = ? AND m.deleted_at IS NULL",
    )
    .bind(plan_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default();

    rows.into_iter()
        .map(|r| {
            let slug = r.limitation_slug.or(r.slug).unwrap_or_default();
            json!({
                "limitation_title": r.title,
                "limitation_slug": slug,
                "limitation_value": r.limitation_value.unwrap_or(0),
                "limit": r.limit,
            })
        })
        .collect()
}

fn plan_to_resource(plan: &PlanRow, resolved: &ResolvedPricing, limitations: Vec<Value>) -> Value {
    let translations: Value = plan
        .name_translations
        .as_deref()
        .and_then(|s| serde_json::from_str(s).ok())
        .unwrap_or(Value::Null);
    json!({
        "plan_id": plan.id,
        "id": plan.id,
        "public_id": plan.public_id,
        "name": plan.name,
        "name_translations": translations,
        "identifier": plan.identifier,
        "android_identifier": plan.android_identifier,
        "apple_identifier": plan.apple_identifier,
        "price": resolved.amount,
        "discount": plan.discount.unwrap_or(0),
        "discount_percentage": plan.discount_percentage.unwrap_or(0.0),
        "total_price": resolved.discounted_amount,
        "display_price": resolved.amount,
        "display_total_price": resolved.discounted_amount,
        "display_currency": resolved.currency,
        "pricing_country": resolved.country_code,
        "level": plan.level,
        "duration": plan.duration,
        "duration_value": plan.duration_value,
        "trial_days": plan.trial_days.unwrap_or(0),
        "description": plan.description,
        "status": plan.status,
        "plan_type": limitations,
    })
}

// ---------------------------------------------------------------------------
// 1. GET /api/v3/payment-methods
// ---------------------------------------------------------------------------
async fn get_payment_methods(State(state): State<AppState>) -> Result<impl IntoResponse, ApiError> {
    let settings = get_settings(
        &state.pool,
        &[
            "razorpay_publickey",
            "razor_payment_method",
            "stripe_publickey",
            "str_payment_method",
            "paystack_publickey",
            "paystack_payment_method",
            "paypal_clientid",
            "paypal_payment_method",
            "flutterwave_publickey",
            "flutterwave_payment_method",
            "iap_entitlement_id",
            "iap_payment_method",
        ],
    )
    .await?;

    let is_enabled = |k: &str| -> bool {
        settings
            .get(k)
            .and_then(|v| v.as_deref())
            .and_then(|v| v.parse::<i32>().ok())
            .unwrap_or(0)
            == 1
    };
    let val_or_empty = |enabled: bool, k: &str| -> String {
        if enabled {
            settings.get(k).and_then(|v| v.clone()).unwrap_or_default()
        } else {
            String::new()
        }
    };

    let iap_enabled = is_enabled("iap_payment_method");
    let ios_key = if iap_enabled {
        std::env::var("REVENUECAT_IOS_PUBLIC_KEY").unwrap_or_default()
    } else {
        String::new()
    };
    let android_key = if iap_enabled {
        std::env::var("REVENUECAT_ANDROID_PUBLIC_KEY").unwrap_or_default()
    } else {
        String::new()
    };

    let data = json!({
        "razor_pay": {
            "razorpay_publickey": val_or_empty(is_enabled("razor_payment_method"), "razorpay_publickey"),
        },
        "stripe_pay": {
            "stripe_publickey": val_or_empty(is_enabled("str_payment_method"), "stripe_publickey"),
        },
        "paystack_pay": {
            "paystack_publickey": val_or_empty(is_enabled("paystack_payment_method"), "paystack_publickey"),
        },
        "paypal_pay": {
            "paypal_clientid": val_or_empty(is_enabled("paypal_payment_method"), "paypal_clientid"),
        },
        "flutterwave_pay": {
            "flutterwave_publickey": val_or_empty(is_enabled("flutterwave_payment_method"), "flutterwave_publickey"),
        },
        "in_app_purchase": {
            "entitlement_id": val_or_empty(iap_enabled, "iap_entitlement_id"),
            "apple_api_key": ios_key,
            "google_api_key": android_key,
        },
    });

    Ok(ok_response("Payment methods retrieved successfully.", data))
}

// ---------------------------------------------------------------------------
// 2. GET /api/v3/subscription/plans
// ---------------------------------------------------------------------------
async fn get_subscription_plans(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    let plans: Vec<PlanRow> = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE status = 1 AND deleted_at IS NULL ORDER BY level ASC",
    )
    .fetch_all(&state.pool)
    .await?;

    let mut out = Vec::with_capacity(plans.len());
    for plan in &plans {
        let resolved = match resolve_plan_pricing(&state.pool, plan, &headers).await {
            Ok(r) => r,
            Err(_) => ResolvedPricing {
                amount: plan.price,
                discounted_amount: plan.total_price.unwrap_or(plan.price),
                currency: current_currency(&state.pool).await,
                decimal_places: 2,
                country_code: None,
                regional: false,
            },
        };
        let lims = plan_limitations_json(&state.pool, plan.id).await;
        out.push(plan_to_resource(plan, &resolved, lims));
    }

    Ok(ok_response(
        "Plans retrieved successfully",
        Value::Array(out),
    ))
}

// ---------------------------------------------------------------------------
// Coupon & Tax Pricing Helpers
// ---------------------------------------------------------------------------
async fn is_coupon_usage_available(
    pool: &MySqlPool,
    coupon: &CouponRow,
    user_id: Option<i64>,
) -> Result<bool, ApiError> {
    let redeemed_count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ?")
            .bind(coupon.id)
            .fetch_one(pool)
            .await?;
    let pending_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscription_coupon_reservations \
         WHERE coupon_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(coupon.id)
    .fetch_one(pool)
    .await?;

    if let Some(max_red) = coupon.max_redemptions {
        if redeemed_count + pending_count >= max_red {
            return Ok(false);
        }
    }
    if let (Some(uid), Some(per_user)) = (user_id, coupon.per_user_limit) {
        let user_redeemed: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ? AND user_id = ?",
        )
        .bind(coupon.id)
        .bind(uid)
        .fetch_one(pool)
        .await?;
        let user_pending: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM subscription_coupon_reservations \
             WHERE coupon_id = ? AND user_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
        )
        .bind(coupon.id)
        .bind(uid)
        .fetch_one(pool)
        .await?;
        if user_redeemed + user_pending >= per_user {
            return Ok(false);
        }
    }
    Ok(true)
}

async fn calculate_taxes(
    pool: &MySqlPool,
    subtotal: f64,
    dp: i32,
    is_regional_non_primary: bool,
) -> Result<(f64, Vec<Value>), (StatusCode, Json<Value>)> {
    let taxes: Vec<TaxRow> = sqlx::query_as(
        "SELECT title, `type`, CAST(value AS DOUBLE) AS value FROM taxes WHERE status = 1 AND deleted_at IS NULL",
    )
    .fetch_all(pool)
    .await
    .map_err(|_| error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error"))?;

    if is_regional_non_primary
        && taxes
            .iter()
            .any(|t| t.tax_type.eq_ignore_ascii_case("fixed"))
    {
        return Err(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Fixed taxes are not configured for this regional currency.",
        ));
    }

    let mut total_tax = 0.0;
    let mut breakdown = Vec::with_capacity(taxes.len());
    for tax in taxes {
        let tax_amount = if tax.tax_type.eq_ignore_ascii_case("fixed") {
            round_dp(tax.value, dp)
        } else {
            round_dp((subtotal * tax.value) / 100.0, dp)
        };
        total_tax += tax_amount;
        breakdown.push(json!({
            "title": tax.title,
            "type": tax.tax_type,
            "value": tax.value,
            "tax_amount": round_dp(tax_amount, dp),
        }));
    }
    Ok((total_tax, breakdown))
}

#[derive(Deserialize)]
struct CalculateSubscriptionPriceReq {
    plan_id: Value,
    coupon_code: Option<String>,
    coupon_id: Option<i64>,
}

async fn compute_subscription_pricing(
    pool: &MySqlPool,
    headers: &HeaderMap,
    plan: &PlanRow,
    coupon_code: Option<&str>,
    coupon_id: Option<i64>,
    user_id: Option<i64>,
) -> Result<Value, (StatusCode, Json<Value>)> {
    let resolved = resolve_plan_pricing(pool, plan, headers).await?;
    let dp = resolved.decimal_places;
    let mut base_price = resolved.amount;
    let mut plan_discount_amount = 0.0;
    let pct = plan.discount_percentage.unwrap_or(0.0);
    if pct > 0.0 {
        plan_discount_amount = round_dp((base_price * pct) / 100.0, dp);
        base_price = round_dp(base_price - plan_discount_amount, dp);
    }

    let mut coupon_discount_amount = 0.0;
    let mut coupon_data = Value::Null;

    let code_trimmed = coupon_code.map(str::trim).filter(|s| !s.is_empty());
    let coupon_opt: Option<CouponRow> = if let Some(code) = code_trimmed {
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
        .bind(plan.id)
        .bind(code)
        .fetch_optional(pool)
        .await
        .map_err(|_| error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error"))?
    } else if let Some(cid) = coupon_id {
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
        .bind(plan.id)
        .bind(cid)
        .fetch_optional(pool)
        .await
        .map_err(|_| error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error"))?
    } else {
        None
    };

    if let Some(coupon) = coupon_opt {
        let primary_currency = current_currency(pool).await;
        if coupon.discount_type.eq_ignore_ascii_case("fixed")
            && resolved.regional
            && resolved.currency != primary_currency
        {
            return Err(error_response(
                StatusCode::UNPROCESSABLE_ENTITY,
                "Fixed-amount coupons are not configured for this regional currency.",
            ));
        }
        let available = is_coupon_usage_available(pool, &coupon, user_id)
            .await
            .map_err(|_| error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error"))?;
        if !available {
            return Err(error_response(
                StatusCode::UNPROCESSABLE_ENTITY,
                "This coupon has reached its redemption limit.",
            ));
        }

        coupon_discount_amount = if coupon.discount_type.eq_ignore_ascii_case("fixed") {
            round_dp(base_price.min(coupon.discount), dp)
        } else {
            round_dp((base_price * coupon.discount) / 100.0, dp)
        };
        coupon_data = json!({
            "id": coupon.id,
            "coupon_code": coupon.code,
            "discount_type": coupon.discount_type,
            "discount": coupon.discount,
            "discount_amount": round_dp(coupon_discount_amount, dp),
        });
    } else if code_trimmed.is_some() {
        return Err(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The provided coupon code is invalid or has expired.",
        ));
    }

    let subtotal = (base_price - coupon_discount_amount).max(0.0);
    let subtotal = round_dp(subtotal, dp);
    let primary_currency = current_currency(pool).await;
    let is_regional_non_primary = resolved.regional && resolved.currency != primary_currency;
    let (total_tax, tax_breakdown) =
        calculate_taxes(pool, subtotal, dp, is_regional_non_primary).await?;
    let final_total = round_dp(subtotal + total_tax, dp);

    Ok(json!({
        "plan_id": plan.id,
        "public_id": plan.public_id,
        "plan_name": plan.name,
        "original_price": resolved.amount,
        "pricing_country": resolved.country_code,
        "plan_discount_percentage": pct,
        "plan_discount_amount": round_dp(plan_discount_amount, dp),
        "price_after_plan_discount": round_dp(base_price, dp),
        "coupon": coupon_data,
        "coupon_discount_amount": round_dp(coupon_discount_amount, dp),
        "subtotal": subtotal,
        "total_tax": round_dp(total_tax, dp),
        "taxes": tax_breakdown,
        "total_amount": final_total,
        "currency": resolved.currency,
    }))
}

// ---------------------------------------------------------------------------
// 3. POST /api/v3/subscription/calculate-price
// ---------------------------------------------------------------------------
async fn calculate_subscription_price(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<CalculateSubscriptionPriceReq>,
) -> impl IntoResponse {
    let auth_user = authenticate_optional(&state, &headers).await;
    let plan = match find_plan_by_identifier(&state.pool, &req.plan_id).await {
        Ok(Some(p)) if p.status == 1 => p,
        Ok(_) => {
            return error_response(
                StatusCode::NOT_FOUND,
                "Selected plan is invalid or inactive.",
            )
            .into_response();
        }
        Err(_) => {
            return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                .into_response();
        }
    };

    match compute_subscription_pricing(
        &state.pool,
        &headers,
        &plan,
        req.coupon_code.as_deref(),
        req.coupon_id,
        auth_user.map(|u| u.id as i64),
    )
    .await
    {
        Ok(data) => ok_response("Price calculated successfully", data).into_response(),
        Err(err) => err.into_response(),
    }
}

// ---------------------------------------------------------------------------
// 4. POST /api/v3/coupon/validate
// ---------------------------------------------------------------------------
#[derive(Deserialize)]
struct ValidateCouponReq {
    coupon_code: String,
    plan_id: Option<Value>,
}

async fn validate_coupon(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<ValidateCouponReq>,
) -> impl IntoResponse {
    let auth_user = authenticate_optional(&state, &headers).await;
    let code = req.coupon_code.trim();
    if code.is_empty() {
        return error_response(StatusCode::UNPROCESSABLE_ENTITY, "coupon_code is required.")
            .into_response();
    }

    let coupon: Option<CouponRow> = match sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount, discount_type, \
                max_redemptions, per_user_limit, CAST(expire_date AS CHAR) AS expire_date \
         FROM coupons \
         WHERE code = ? AND status = 1 AND deleted_at IS NULL \
           AND (start_date IS NULL OR DATE(start_date) <= CURDATE()) \
           AND (expire_date IS NULL OR DATE(expire_date) >= CURDATE()) \
         LIMIT 1",
    )
    .bind(code)
    .fetch_optional(&state.pool)
    .await
    {
        Ok(c) => c,
        Err(_) => {
            return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                .into_response();
        }
    };

    let Some(coupon) = coupon else {
        return error_response(StatusCode::NOT_FOUND, "Invalid or expired coupon code.")
            .into_response();
    };

    match is_coupon_usage_available(&state.pool, &coupon, auth_user.map(|u| u.id as i64)).await {
        Ok(true) => {}
        Ok(false) => {
            return error_response(
                StatusCode::UNPROCESSABLE_ENTITY,
                "This coupon has reached its redemption limit.",
            )
            .into_response();
        }
        Err(_) => {
            return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                .into_response();
        }
    }

    if let Some(ref plan_val) = req.plan_id {
        if !plan_val.is_null() {
            let plan = find_plan_by_identifier(&state.pool, plan_val)
                .await
                .ok()
                .flatten();
            let mapped: i64 = if let Some(p) = plan {
                sqlx::query_scalar(
                    "SELECT COUNT(*) FROM coupon_subscription_plan \
                     WHERE coupon_id = ? AND subscription_plan_id = ?",
                )
                .bind(coupon.id)
                .bind(p.id)
                .fetch_one(&state.pool)
                .await
                .unwrap_or(0)
            } else {
                0
            };
            if mapped == 0 {
                return error_response(
                    StatusCode::UNPROCESSABLE_ENTITY,
                    "This coupon is not applicable to the selected subscription plan.",
                )
                .into_response();
            }
        }
    }

    ok_response(
        "Coupon is valid.",
        json!({
            "id": coupon.id,
            "coupon_code": coupon.code,
            "discount": coupon.discount,
            "discount_type": coupon.discount_type,
            "expire_date": coupon.expire_date,
        }),
    )
    .into_response()
}

// ---------------------------------------------------------------------------
// 5. POST /api/v3/pay-per-view/calculate-price
// ---------------------------------------------------------------------------
#[derive(Debug, Clone, FromRow)]
pub(crate) struct PpvContentRow {
    pub id: i64,
    pub name: String,
    pub price: Option<f64>,
    pub discount_percentage: Option<f64>,
    pub available_for: Option<i32>,
    pub access_duration: Option<i32>,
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

async fn compute_ppv_pricing(
    pool: &MySqlPool,
    content: &PpvContentRow,
    content_type: &str,
) -> Result<Value, (StatusCode, Json<Value>)> {
    let base_price = content.price.unwrap_or(0.0);
    let pct = content.discount_percentage.unwrap_or(0.0);
    let discount_amount = if pct > 0.0 {
        (base_price * pct) / 100.0
    } else {
        0.0
    };
    let subtotal = (base_price - discount_amount).max(0.0);
    let (total_tax, tax_breakdown) = calculate_taxes(pool, subtotal, 2, false).await?;
    let final_total = round_dp(subtotal + total_tax, 2);
    let currency = current_currency(pool).await;

    Ok(json!({
        "content_id": content.id,
        "content_title": content.name,
        "content_type": content_type,
        "available_for_days": content.available_for.unwrap_or(2),
        "access_duration_days": content.access_duration.unwrap_or(2),
        "original_price": base_price,
        "discount_amount": round_dp(discount_amount, 2),
        "subtotal": round_dp(subtotal, 2),
        "total_tax": round_dp(total_tax, 2),
        "taxes": tax_breakdown,
        "total_amount": final_total,
        "currency": currency,
    }))
}

#[derive(Deserialize)]
struct CalculatePpvPriceReq {
    #[serde(rename = "type")]
    content_type: String,
    movie_id: i64,
}

async fn calculate_pay_per_view_price(
    State(state): State<AppState>,
    Json(req): Json<CalculatePpvPriceReq>,
) -> impl IntoResponse {
    let content = match resolve_ppv_content(&state.pool, &req.content_type, req.movie_id).await {
        Ok(Some(c)) => c,
        Ok(None) => {
            return error_response(StatusCode::NOT_FOUND, "Content not found.").into_response()
        }
        Err(_) => {
            return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                .into_response()
        }
    };
    match compute_ppv_pricing(&state.pool, &content, &req.content_type).await {
        Ok(data) => {
            ok_response("Pay-per-view price calculated successfully.", data).into_response()
        }
        Err(err) => err.into_response(),
    }
}

// ---------------------------------------------------------------------------
// 6. GET /api/v3/user/subscription
// ---------------------------------------------------------------------------
#[derive(Debug, Clone, FromRow)]
struct SubscriptionRow {
    id: i64,
    plan_id: i64,
    user_id: i64,
    start_date: Option<NaiveDateTime>,
    end_date: Option<NaiveDateTime>,
    status: String,
    is_trial: Option<i8>,
    amount: Option<f64>,
    discount_percentage: Option<f64>,
    total_amount: Option<f64>,
    name: Option<String>,
    identifier: Option<String>,
    #[sqlx(rename = "type")]
    sub_type: Option<String>,
    duration: Option<i32>,
    level: Option<i32>,
    plan_type: Option<String>,
    payment_id: Option<i64>,
}

fn format_subscription_row(sub: &SubscriptionRow) -> Value {
    let plan_type_val: Value = sub
        .plan_type
        .as_deref()
        .and_then(|s| serde_json::from_str(s).ok())
        .unwrap_or(Value::Null);
    json!({
        "id": sub.id,
        "plan_id": sub.plan_id,
        "user_id": sub.user_id,
        "start_date": sub.start_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
        "end_date": sub.end_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
        "status": sub.status,
        "is_trial": sub.is_trial.unwrap_or(0) == 1,
        "amount": sub.amount.unwrap_or(0.0),
        "discount_percentage": sub.discount_percentage.unwrap_or(0.0),
        "total_amount": sub.total_amount.unwrap_or(0.0),
        "name": sub.name,
        "identifier": sub.identifier,
        "type": sub.sub_type,
        "duration": sub.duration,
        "level": sub.level,
        "plan_type": plan_type_val,
        "payment_id": sub.payment_id,
    })
}

async fn get_user_subscription(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let sub: Option<SubscriptionRow> = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1",
    )
    .bind(user.id)
    .fetch_optional(&state.pool)
    .await?;

    let Some(sub) = sub else {
        return Ok(ok_response(
            "No active subscription found.",
            json!({
                "has_active_subscription": false,
                "subscription": Value::Null,
            }),
        ));
    };

    let now = Utc::now().naive_utc();
    let (days_left, is_expired) = match sub.end_date {
        Some(end) => {
            let secs = (end - now).num_seconds();
            let days = if secs <= 0 { 0 } else { (secs + 86399) / 86400 };
            (days, end < now)
        }
        None => (0, false),
    };

    Ok(ok_response(
        "Active subscription retrieved successfully.",
        json!({
            "has_active_subscription": true,
            "days_left": days_left,
            "is_expired": is_expired,
            "subscription": format_subscription_row(&sub),
        }),
    ))
}

// ---------------------------------------------------------------------------
// 7. GET /api/v3/user/billing-history
// ---------------------------------------------------------------------------
#[derive(FromRow)]
struct BillingSubRow {
    id: i64,
    plan_name: Option<String>,
    plan_price: Option<f64>,
    tx_amount: Option<f64>,
    start_date: Option<NaiveDateTime>,
    end_date: Option<NaiveDateTime>,
    status: String,
    payment_type: Option<String>,
}

#[derive(FromRow)]
struct BillingPpvRow {
    id: i64,
    content_name: Option<String>,
    amount: Option<f64>,
    payment_type: Option<String>,
    created_at: Option<NaiveDateTime>,
}

async fn get_billing_history(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    let user = authenticate(&state, &headers).await?;

    let subs: Vec<BillingSubRow> = sqlx::query_as(
        "SELECT s.id, p.name AS plan_name, CAST(p.price AS DOUBLE) AS plan_price, \
                CAST(t.amount AS DOUBLE) AS tx_amount, s.start_date, s.end_date, s.status, t.payment_type \
         FROM subscriptions s \
         LEFT JOIN plan p ON p.id = s.plan_id \
         LEFT JOIN subscriptions_transactions t ON t.subscriptions_id = s.id AND t.deleted_at IS NULL \
         WHERE s.user_id = ? AND s.deleted_at IS NULL \
         ORDER BY s.id DESC",
    )
    .bind(user.id)
    .fetch_all(&state.pool)
    .await?;

    let ppv: Vec<BillingPpvRow> = sqlx::query_as(
        "SELECT t.id, e.name AS content_name, CAST(t.amount AS DOUBLE) AS amount, \
                t.payment_type, t.created_at \
         FROM payperviewstransactions t \
         LEFT JOIN pay_per_views pv ON pv.id = t.pay_per_view_id \
         LEFT JOIN entertainments e ON e.id = pv.movie_id \
         WHERE t.user_id = ? \
         ORDER BY t.id DESC",
    )
    .bind(user.id)
    .fetch_all(&state.pool)
    .await?;

    let sub_json: Vec<Value> = subs
        .into_iter()
        .map(|s| {
            json!({
                "id": s.id,
                "type": "subscription",
                "plan_name": s.plan_name.unwrap_or_else(|| "Standard Plan".to_string()),
                "amount": s.tx_amount.or(s.plan_price).unwrap_or(0.0),
                "currency": "$",
                "start_date": s.start_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "end_date": s.end_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "status": s.status,
                "payment_type": s.payment_type.unwrap_or_else(|| "online".to_string()),
                "invoice_id": s.id,
            })
        })
        .collect();

    let ppv_json: Vec<Value> = ppv
        .into_iter()
        .map(|t| {
            json!({
                "id": t.id,
                "type": "pay_per_view",
                "content_name": t.content_name.unwrap_or_else(|| "Movie Rental".to_string()),
                "amount": t.amount.unwrap_or(0.0),
                "currency": "$",
                "date": t.created_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "status": "paid",
                "payment_type": t.payment_type.unwrap_or_else(|| "online".to_string()),
                "invoice_id": t.id,
            })
        })
        .collect();

    Ok(ok_response(
        "Billing history retrieved successfully.",
        json!({
            "subscriptions": sub_json,
            "pay_per_view": ppv_json,
        }),
    ))
}

// ---------------------------------------------------------------------------
// 8. POST /api/v3/user/subscription/sync-in-app-purchase
// ---------------------------------------------------------------------------
pub(crate) async fn sync_revenuecat_subscription(
    pool: &MySqlPool,
    user_id: i64,
) -> Result<Value, String> {
    let api_key = std::env::var("REVENUECAT_API_KEY").unwrap_or_default();
    let entitlement_id = get_setting(pool, "iap_entitlement_id")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();
    if api_key.is_empty() || entitlement_id.is_empty() {
        return Err("RevenueCat API key or entitlement ID is not configured.".to_string());
    }

    let client = Client::builder()
        .timeout(std::time::Duration::from_secs(8))
        .build()
        .map_err(|e| e.to_string())?;
    let resp = client
        .get(format!(
            "https://api.revenuecat.com/v1/subscribers/{user_id}"
        ))
        .bearer_auth(&api_key)
        .header("Accept", "application/json")
        .send()
        .await
        .map_err(|e| e.to_string())?;

    if resp.status() == reqwest::StatusCode::NOT_FOUND {
        return deactivate_revenuecat_subscription(pool, user_id)
            .await
            .map_err(|e| e.to_string());
    }
    if !resp.status().is_success() {
        return Err(format!(
            "RevenueCat subscriber lookup failed with HTTP {}.",
            resp.status().as_u16()
        ));
    }

    let body: Value = resp.json().await.map_err(|e| e.to_string())?;
    let entitlement = body
        .get("subscriber")
        .and_then(|s| s.get("entitlements"))
        .and_then(|e| e.get(&entitlement_id));

    let Some(entitlement) = entitlement else {
        return deactivate_revenuecat_subscription(pool, user_id)
            .await
            .map_err(|e| e.to_string());
    };

    let expires_at = entitlement
        .get("expires_date")
        .and_then(|v| v.as_str())
        .and_then(|s| DateTime::parse_from_rfc3339(s).ok())
        .map(|dt| dt.with_timezone(&Utc));

    if let Some(exp) = expires_at {
        if exp <= Utc::now() {
            return deactivate_revenuecat_subscription(pool, user_id)
                .await
                .map_err(|e| e.to_string());
        }
    }

    let product_id = entitlement
        .get("product_identifier")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    if product_id.is_empty() {
        return Err("RevenueCat entitlement has no product identifier.".to_string());
    }
    let base_id = product_id.split(':').next().unwrap_or(product_id);

    let plan: Option<PlanRow> = sqlx::query_as(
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
    .map_err(|e| e.to_string())?;

    let Some(plan) = plan else {
        return Err("No active subscription plan maps to the RevenueCat product.".to_string());
    };

    let expires_key = expires_at
        .map(|e| e.format("%Y%m%d%H%M%S").to_string())
        .unwrap_or_else(|| "lifetime".to_string());
    let digest = hex::encode(Sha256::digest(
        format!("{product_id}|{expires_key}").as_bytes(),
    ));
    let provider_ref = format!("rc_{user_id}_{}", &digest[..32]);

    let sub_id = fulfill_verified_payment(
        pool,
        "revenuecat",
        &provider_ref,
        user_id,
        "subscription",
        plan.id,
        0,
        "USD",
        None,
        None,
        None,
    )
    .await?;

    if let Some(purchase_date) = entitlement
        .get("purchase_date")
        .and_then(|v| v.as_str())
        .and_then(|s| DateTime::parse_from_rfc3339(s).ok())
    {
        let _ = sqlx::query("UPDATE subscriptions SET start_date = ? WHERE id = ?")
            .bind(purchase_date.naive_utc())
            .bind(sub_id)
            .execute(pool)
            .await;
    }
    if let Some(exp) = expires_at {
        let _ = sqlx::query("UPDATE subscriptions SET end_date = ? WHERE id = ?")
            .bind(exp.naive_utc())
            .bind(sub_id)
            .execute(pool)
            .await;
    }

    let sub: Option<SubscriptionRow> = sqlx::query_as(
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
    .map_err(|e| e.to_string())?;

    Ok(json!({
        "has_active_subscription": true,
        "subscription": sub.as_ref().map(format_subscription_row),
    }))
}

async fn deactivate_revenuecat_subscription(
    pool: &MySqlPool,
    user_id: i64,
) -> Result<Value, ApiError> {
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

    Ok(json!({
        "has_active_subscription": active.is_some(),
        "subscription": active.as_ref().map(format_subscription_row),
    }))
}

async fn sync_in_app_purchase_subscription(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match sync_revenuecat_subscription(&state.pool, user.id as i64).await {
        Ok(data) => ok_response("In-app subscription status synchronized.", data).into_response(),
        Err(_) => error_response(
            StatusCode::BAD_GATEWAY,
            "Unable to verify the current store subscription.",
        )
        .into_response(),
    }
}

// ---------------------------------------------------------------------------
// 9. POST /api/v3/subscription/cancel
// ---------------------------------------------------------------------------
async fn cancel_subscription(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };

    let mut tx = match state.pool.begin().await {
        Ok(tx) => tx,
        Err(_) => {
            return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                .into_response()
        }
    };

    let sub_id: Option<i64> = sqlx::query_scalar(
        "SELECT id FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL \
         ORDER BY id DESC LIMIT 1 FOR UPDATE",
    )
    .bind(user.id)
    .fetch_optional(&mut *tx)
    .await
    .ok()
    .flatten();

    let Some(sub_id) = sub_id else {
        return error_response(
            StatusCode::NOT_FOUND,
            "No active subscription found to cancel.",
        )
        .into_response();
    };

    if sqlx::query(
        "UPDATE subscriptions SET status = 'inactive', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(sub_id)
    .execute(&mut *tx)
    .await
    .is_err()
    {
        return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error").into_response();
    }

    let _ =
        sqlx::query("UPDATE users SET is_subscribe = 0, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(user.id)
            .execute(&mut *tx)
            .await;

    if tx.commit().await.is_err() {
        return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error").into_response();
    }

    ok_response("Subscription cancelled successfully.", Value::Null).into_response()
}

// ---------------------------------------------------------------------------
// Fulfillment, Coupon Reservations & Trials (Shared with webhooks.rs)
// ---------------------------------------------------------------------------
async fn reserve_coupon_for_checkout(
    pool: &MySqlPool,
    coupon_id: i64,
    user_id: i64,
) -> Result<String, String> {
    let mut tx = pool.begin().await.map_err(|e| e.to_string())?;
    let coupon: Option<CouponRow> = sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount, discount_type, \
                max_redemptions, per_user_limit, CAST(expire_date AS CHAR) AS expire_date \
         FROM coupons WHERE id = ? AND status = 1 AND deleted_at IS NULL \
           AND (start_date IS NULL OR DATE(start_date) <= CURDATE()) \
           AND (expire_date IS NULL OR DATE(expire_date) >= CURDATE()) \
         FOR UPDATE",
    )
    .bind(coupon_id)
    .fetch_optional(&mut *tx)
    .await
    .map_err(|e| e.to_string())?;

    let Some(coupon) = coupon else {
        return Err(
            "This coupon is no longer available or has reached its usage limit.".to_string(),
        );
    };

    let redeemed_count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ?")
            .bind(coupon.id)
            .fetch_one(&mut *tx)
            .await
            .map_err(|e| e.to_string())?;
    let pending_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscription_coupon_reservations \
         WHERE coupon_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
    )
    .bind(coupon.id)
    .fetch_one(&mut *tx)
    .await
    .map_err(|e| e.to_string())?;

    if let Some(max_r) = coupon.max_redemptions {
        if redeemed_count + pending_count >= max_r {
            return Err(
                "This coupon is no longer available or has reached its usage limit.".to_string(),
            );
        }
    }
    if let Some(per_user) = coupon.per_user_limit {
        let user_red: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ? AND user_id = ?",
        )
        .bind(coupon.id)
        .bind(user_id)
        .fetch_one(&mut *tx)
        .await
        .map_err(|e| e.to_string())?;
        let user_pend: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM subscription_coupon_reservations \
             WHERE coupon_id = ? AND user_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
        )
        .bind(coupon.id)
        .bind(user_id)
        .fetch_one(&mut *tx)
        .await
        .map_err(|e| e.to_string())?;
        if user_red + user_pend >= per_user {
            return Err(
                "This coupon is no longer available or has reached its usage limit.".to_string(),
            );
        }
    }

    let token = Uuid::new_v4().to_string();
    let expires_at = Utc::now().naive_utc() + Duration::hours(24);
    sqlx::query(
        "INSERT INTO subscription_coupon_reservations \
         (token, coupon_id, user_id, status, expires_at, created_at, updated_at) \
         VALUES (?, ?, ?, 'pending', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&token)
    .bind(coupon.id)
    .bind(user_id)
    .bind(expires_at)
    .execute(&mut *tx)
    .await
    .map_err(|e| e.to_string())?;

    tx.commit().await.map_err(|e| e.to_string())?;
    Ok(token)
}

pub(crate) async fn bind_coupon_reservation(
    pool: &MySqlPool,
    token: Option<&str>,
    provider: &str,
    provider_reference: &str,
) {
    let Some(tok) = token.filter(|s| !s.is_empty()) else {
        return;
    };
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

pub(crate) async fn release_coupon_reservation(pool: &MySqlPool, token: Option<&str>) {
    let Some(tok) = token.filter(|s| !s.is_empty()) else {
        return;
    };
    let _ = sqlx::query(
        "UPDATE subscription_coupon_reservations \
         SET status = 'released', updated_at = UTC_TIMESTAMP() \
         WHERE token = ? AND status = 'pending'",
    )
    .bind(tok)
    .execute(pool)
    .await;
}

#[derive(FromRow)]
struct ReservationRow {
    id: i64,
    coupon_id: i64,
    user_id: i64,
    status: String,
    subscription_id: Option<i64>,
}

async fn consume_coupon_reservation_tx(
    tx: &mut Transaction<'_, MySql>,
    token: Option<&str>,
    mut coupon_id: i64,
    user_id: i64,
    subscription_id: i64,
) -> Result<(), String> {
    let mut reservation_id: Option<i64> = None;
    if let Some(tok) = token.filter(|s| !s.is_empty()) {
        let res: Option<ReservationRow> = sqlx::query_as(
            "SELECT id, coupon_id, user_id, status, subscription_id \
             FROM subscription_coupon_reservations WHERE token = ? FOR UPDATE",
        )
        .bind(tok)
        .fetch_optional(&mut **tx)
        .await
        .map_err(|e| e.to_string())?;

        let Some(res) = res else {
            return Err(
                "Coupon checkout reservation does not match the verified subscription payment."
                    .to_string(),
            );
        };
        if res.user_id != user_id || (coupon_id > 0 && res.coupon_id != coupon_id) {
            return Err(
                "Coupon checkout reservation does not match the verified subscription payment."
                    .to_string(),
            );
        }
        if res.status == "redeemed" {
            if res.subscription_id == Some(subscription_id) {
                return Ok(());
            }
            return Err(
                "Coupon reservation was already used for another subscription.".to_string(),
            );
        }
        if res.status != "pending" {
            return Err("Coupon checkout reservation is no longer available.".to_string());
        }
        coupon_id = res.coupon_id;
        reservation_id = Some(res.id);
    }

    if coupon_id <= 0 {
        return Ok(());
    }

    let coupon: Option<(i64, String, f64)> = sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount FROM coupons WHERE id = ? FOR UPDATE",
    )
    .bind(coupon_id)
    .fetch_optional(&mut **tx)
    .await
    .map_err(|e| e.to_string())?;

    let Some((cid, code, discount)) = coupon else {
        return Err("The coupon associated with this payment no longer exists.".to_string());
    };

    sqlx::query(
        "INSERT INTO user_coupon_redeem \
         (coupon_code, discount, user_id, coupon_id, booking_id, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&code)
    .bind(discount)
    .bind(user_id)
    .bind(cid)
    .bind(subscription_id)
    .execute(&mut **tx)
    .await
    .map_err(|e| e.to_string())?;

    if let Some(rid) = reservation_id {
        sqlx::query(
            "UPDATE subscription_coupon_reservations \
             SET status = 'redeemed', redeemed_at = UTC_TIMESTAMP(), subscription_id = ?, updated_at = UTC_TIMESTAMP() \
             WHERE id = ?",
        )
        .bind(subscription_id)
        .bind(rid)
        .execute(&mut **tx)
        .await
        .map_err(|e| e.to_string())?;
    }

    Ok(())
}

fn calculate_plan_expiration(
    start: NaiveDateTime,
    duration: Option<&str>,
    val: i32,
) -> NaiveDateTime {
    let days = match duration.unwrap_or("day") {
        "month" => val * 30,
        "year" => val * 365,
        "week" => val * 7,
        _ => val,
    };
    start + Duration::days(days.max(1) as i64)
}

async fn activate_user_subscription_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: i64,
    plan: &PlanRow,
    amount: f64,
    payment_type: &str,
    transaction_id: &str,
    promotion_id: Option<i64>,
    currency: &str,
) -> Result<i64, String> {
    sqlx::query(
        "UPDATE subscriptions SET status = 'inactive', updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND status = 'active'",
    )
    .bind(user_id)
    .execute(&mut **tx)
    .await
    .map_err(|e| e.to_string())?;

    let start_date = Utc::now().naive_utc();
    let end_date = calculate_plan_expiration(
        start_date,
        plan.duration.as_deref(),
        plan.duration_value.unwrap_or(1),
    );
    let snapshot = json!([{
        "plan_id": plan.id,
        "name": plan.name,
        "identifier": plan.identifier,
        "price": plan.price,
        "level": plan.level,
    }])
    .to_string();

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
    .bind(&snapshot)
    .bind(promotion_id)
    .execute(&mut **tx)
    .await
    .map_err(|e| e.to_string())?;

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
    .await
    .map_err(|e| e.to_string())?;

    sqlx::query("UPDATE users SET is_subscribe = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(user_id)
        .execute(&mut **tx)
        .await
        .map_err(|e| e.to_string())?;

    Ok(sub_id)
}

async fn activate_ppv_tx(
    tx: &mut Transaction<'_, MySql>,
    user_id: i64,
    content: &PpvContentRow,
    content_type: &str,
    amount: f64,
    payment_type: &str,
    transaction_id: &str,
) -> Result<i64, String> {
    let access_duration = content
        .available_for
        .or(content.access_duration)
        .unwrap_or(2);
    let view_expiry = Utc::now().naive_utc() + Duration::days(access_duration as i64);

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
    .await
    .map_err(|e| e.to_string())?;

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
    .await
    .map_err(|e| e.to_string())?;

    Ok(ppv_id)
}

#[derive(FromRow)]
struct VerifiedPaymentRow {
    id: i64,
    user_id: i64,
    purchase_type: String,
    purchase_id: i64,
    amount_minor: i64,
    currency: String,
    fulfillment_id: Option<i64>,
    fulfilled_at: Option<NaiveDateTime>,
}

#[allow(clippy::too_many_arguments)]
pub(crate) async fn fulfill_verified_payment(
    pool: &MySqlPool,
    gateway: &str,
    provider_reference: &str,
    user_id: i64,
    purchase_type: &str,
    purchase_id: i64,
    amount_minor: i64,
    currency: &str,
    promotion_id: Option<i64>,
    content_type: Option<&str>,
    coupon_reservation_token: Option<&str>,
) -> Result<i64, String> {
    let upper_currency = currency.to_ascii_uppercase();
    let _ = sqlx::query(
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
    .bind(&upper_currency)
    .execute(pool)
    .await
    .map_err(|e| e.to_string())?;

    let mut tx = pool.begin().await.map_err(|e| e.to_string())?;
    let receipt: VerifiedPaymentRow = sqlx::query_as(
        "SELECT id, user_id, purchase_type, purchase_id, amount_minor, currency, fulfillment_id, fulfilled_at \
         FROM verified_payments WHERE gateway = ? AND provider_reference = ? FOR UPDATE",
    )
    .bind(gateway)
    .bind(provider_reference)
    .fetch_one(&mut *tx)
    .await
    .map_err(|e| e.to_string())?;

    if receipt.user_id != user_id
        || receipt.purchase_type != purchase_type
        || receipt.purchase_id != purchase_id
        || receipt.amount_minor != amount_minor
        || receipt.currency.to_ascii_uppercase() != upper_currency
    {
        return Err(
            "Provider transaction was already associated with a different purchase.".to_string(),
        );
    }

    if receipt.fulfilled_at.is_some() {
        let fid = receipt.fulfillment_id.unwrap_or(0);
        tx.commit().await.map_err(|e| e.to_string())?;
        return Ok(fid);
    }

    let amount = amount_minor as f64 / currency_multiplier(&upper_currency, gateway) as f64;
    let (fulfillment_type, fulfillment_id) = if purchase_type == "subscription" {
        let plan: PlanRow = sqlx::query_as(
            "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                    identifier, android_identifier, apple_identifier, CAST(price AS DOUBLE) AS price, \
                    discount, CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                    CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                    trial_days, description, status \
             FROM plan WHERE id = ? AND status = 1 AND deleted_at IS NULL LIMIT 1",
        )
        .bind(purchase_id)
        .fetch_one(&mut *tx)
        .await
        .map_err(|e| e.to_string())?;

        let sub_id = activate_user_subscription_tx(
            &mut tx,
            user_id,
            &plan,
            amount,
            gateway,
            provider_reference,
            promotion_id,
            &upper_currency,
        )
        .await?;

        if promotion_id.is_some() || coupon_reservation_token.is_some() {
            consume_coupon_reservation_tx(
                &mut tx,
                coupon_reservation_token,
                promotion_id.unwrap_or(0),
                user_id,
                sub_id,
            )
            .await?;
        }
        ("subscription", sub_id)
    } else if purchase_type == "pay_per_view" {
        let ctype = content_type.unwrap_or("");
        let content = resolve_ppv_content(pool, ctype, purchase_id)
            .await
            .map_err(|e| e.to_string())?
            .ok_or_else(|| {
                "The content associated with the verified payment no longer exists.".to_string()
            })?;
        let ppv_id = activate_ppv_tx(
            &mut tx,
            user_id,
            &content,
            ctype,
            amount,
            gateway,
            provider_reference,
        )
        .await?;
        ("pay_per_view", ppv_id)
    } else {
        return Err("Unsupported verified payment purchase type.".to_string());
    };

    sqlx::query(
        "UPDATE verified_payments \
         SET fulfillment_type = ?, fulfillment_id = ?, fulfilled_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(fulfillment_type)
    .bind(fulfillment_id)
    .bind(receipt.id)
    .execute(&mut *tx)
    .await
    .map_err(|e| e.to_string())?;

    tx.commit().await.map_err(|e| e.to_string())?;
    Ok(fulfillment_id)
}

async fn start_eligible_trial(
    pool: &MySqlPool,
    user_id: i64,
    plan: &PlanRow,
) -> Result<Option<SubscriptionRow>, ApiError> {
    let mut tx = pool.begin().await?;
    let _: Option<i64> = sqlx::query_scalar("SELECT id FROM users WHERE id = ? FOR UPDATE")
        .bind(user_id)
        .fetch_optional(&mut *tx)
        .await?;

    let existing: Option<SubscriptionRow> = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE user_id = ? AND plan_id = ? AND is_trial = 1 AND status = 'active' LIMIT 1",
    )
    .bind(user_id)
    .bind(plan.id)
    .fetch_optional(&mut *tx)
    .await?;
    if let Some(sub) = existing {
        tx.commit().await?;
        return Ok(Some(sub));
    }

    let prior_count: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM subscriptions WHERE user_id = ?")
            .bind(user_id)
            .fetch_one(&mut *tx)
            .await?;
    if prior_count > 0 {
        return Ok(None);
    }

    let trial_days = plan.trial_days.unwrap_or(0).max(1);
    let start = Utc::now().naive_utc();
    let end = start + Duration::days(trial_days as i64);
    let snapshot = json!([{
        "plan_id": plan.id,
        "name": plan.name,
        "identifier": plan.identifier,
        "price": plan.price,
        "level": plan.level,
    }])
    .to_string();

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
    .bind(&snapshot)
    .execute(&mut *tx)
    .await?;

    let sub_id = res.last_insert_id() as i64;
    sqlx::query("UPDATE users SET is_subscribe = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?")
        .bind(user_id)
        .execute(&mut *tx)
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
    .fetch_one(&mut *tx)
    .await?;

    tx.commit().await?;
    Ok(Some(sub))
}

// ---------------------------------------------------------------------------
// 10. POST /api/v3/subscription/process-payment
// ---------------------------------------------------------------------------
#[derive(Deserialize)]
struct ProcessSubscriptionPaymentReq {
    plan_id: Value,
    payment_method: String,
    coupon_code: Option<String>,
    coupon_id: Option<i64>,
}

async fn process_subscription_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<ProcessSubscriptionPaymentReq>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    let user_id = user.id as i64;
    let plan = match find_plan_by_identifier(&state.pool, &req.plan_id).await {
        Ok(Some(p)) if p.status == 1 => p,
        Ok(_) => {
            return error_response(StatusCode::NOT_FOUND, "Invalid or inactive plan.")
                .into_response();
        }
        Err(_) => {
            return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                .into_response();
        }
    };

    if plan.trial_days.unwrap_or(0) > 0 {
        return match start_eligible_trial(&state.pool, user_id, &plan).await {
            Ok(Some(trial)) => ok_response(
                "Free trial activated successfully.",
                json!({
                    "success": true,
                    "is_trial": true,
                    "trial_days": plan.trial_days.unwrap_or(0),
                    "subscription": format_subscription_row(&trial),
                }),
            )
            .into_response(),
            Ok(None) => error_response(
                StatusCode::CONFLICT,
                "This free trial is available only to accounts with no prior subscription.",
            )
            .into_response(),
            Err(e) => e.into_response(),
        };
    }

    let calc_data = match compute_subscription_pricing(
        &state.pool,
        &headers,
        &plan,
        req.coupon_code.as_deref(),
        req.coupon_id,
        Some(user_id),
    )
    .await
    {
        Ok(d) => d,
        Err((_, Json(val))) => {
            let msg = val
                .get("message")
                .and_then(|m| m.as_str())
                .unwrap_or("Pricing error");
            return error_response(StatusCode::BAD_REQUEST, msg).into_response();
        }
    };

    let final_price = calc_data
        .get("total_amount")
        .and_then(|v| v.as_f64())
        .unwrap_or(0.0);
    let promotion_id = calc_data
        .get("coupon")
        .and_then(|c| c.get("id"))
        .and_then(|v| v.as_i64());
    let currency = calc_data
        .get("currency")
        .and_then(|v| v.as_str())
        .unwrap_or("USD")
        .to_ascii_uppercase();
    let payment_method = req.payment_method.trim().to_ascii_lowercase();

    let mut reservation_token: Option<String> = None;
    if let Some(pid) = promotion_id {
        match reserve_coupon_for_checkout(&state.pool, pid, user_id).await {
            Ok(tok) => reservation_token = Some(tok),
            Err(msg) => return error_response(StatusCode::CONFLICT, &msg).into_response(),
        }
    }

    if payment_method == "free" && final_price > 0.0 {
        release_coupon_reservation(&state.pool, reservation_token.as_deref()).await;
        return error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This plan is not eligible for free checkout.",
        )
        .into_response();
    }

    if final_price <= 0.0 {
        let free_ref = format!("FREE-{}", Uuid::new_v4().to_string().to_uppercase());
        let mut tx = match state.pool.begin().await {
            Ok(tx) => tx,
            Err(_) => {
                release_coupon_reservation(&state.pool, reservation_token.as_deref()).await;
                return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                    .into_response();
            }
        };
        let sub_id = match activate_user_subscription_tx(
            &mut tx,
            user_id,
            &plan,
            0.0,
            "free",
            &free_ref,
            promotion_id,
            &currency,
        )
        .await
        {
            Ok(id) => id,
            Err(e) => {
                release_coupon_reservation(&state.pool, reservation_token.as_deref()).await;
                return error_response(StatusCode::INTERNAL_SERVER_ERROR, &e).into_response();
            }
        };
        if let Some(pid) = promotion_id {
            if let Err(e) = consume_coupon_reservation_tx(
                &mut tx,
                reservation_token.as_deref(),
                pid,
                user_id,
                sub_id,
            )
            .await
            {
                return error_response(StatusCode::CONFLICT, &e).into_response();
            }
        }
        let sub: Option<SubscriptionRow> = sqlx::query_as(
            "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                    CAST(amount AS DOUBLE) AS amount, \
                    CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                    CAST(total_amount AS DOUBLE) AS total_amount, \
                    name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
             FROM subscriptions WHERE id = ?",
        )
        .bind(sub_id)
        .fetch_optional(&mut *tx)
        .await
        .ok()
        .flatten();
        let _ = tx.commit().await;

        return ok_response(
            "Subscription activated successfully.",
            json!({
                "success": true,
                "is_free": true,
                "subscription": sub.as_ref().map(format_subscription_row),
            }),
        )
        .into_response();
    }

    let frontend_url = std::env::var("FRONTEND_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_else(|_| "http://localhost:3000".to_string());
    let frontend_url = frontend_url.trim_end_matches('/');
    let amount_minor = to_minor_units(final_price, &currency, &payment_method);

    match create_gateway_checkout_session(
        &state.pool,
        &payment_method,
        "subscription",
        plan.id,
        &plan.name,
        None,
        amount_minor,
        &currency,
        &user,
        promotion_id,
        frontend_url,
        reservation_token.as_deref(),
    )
    .await
    {
        Ok((msg, data)) => ok_response(&msg, data).into_response(),
        Err((status, msg)) => {
            release_coupon_reservation(&state.pool, reservation_token.as_deref()).await;
            error_response(status, &msg).into_response()
        }
    }
}

#[allow(clippy::too_many_arguments)]
async fn create_gateway_checkout_session(
    pool: &MySqlPool,
    gateway: &str,
    purchase_type: &str,
    purchase_id: i64,
    item_name: &str,
    content_type: Option<&str>,
    amount_minor: i64,
    currency: &str,
    user: &AuthUser,
    promotion_id: Option<i64>,
    frontend_url: &str,
    reservation_token: Option<&str>,
) -> Result<(String, Value), (StatusCode, String)> {
    let client = Client::new();
    let is_ppv = purchase_type == "pay_per_view";

    match gateway {
        "stripe" => {
            let secret = get_setting(pool, "stripe_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            if secret.is_empty() {
                return Err((
                    StatusCode::SERVICE_UNAVAILABLE,
                    "Stripe is not configured.".to_string(),
                ));
            }
            let success_url = if is_ppv {
                format!(
                    "{frontend_url}/payment/success?gateway=stripe&type=ppv&session_id={{CHECKOUT_SESSION_ID}}"
                )
            } else {
                format!(
                    "{frontend_url}/payment/success?gateway=stripe&session_id={{CHECKOUT_SESSION_ID}}"
                )
            };
            let cancel_url = format!("{frontend_url}/payment/cancel");

            let mut params = vec![
                ("payment_method_types[0]".to_string(), "card".to_string()),
                ("mode".to_string(), "payment".to_string()),
                (
                    "line_items[0][price_data][currency]".to_string(),
                    currency.to_ascii_lowercase(),
                ),
                (
                    "line_items[0][price_data][product_data][name]".to_string(),
                    item_name.to_string(),
                ),
                (
                    "line_items[0][price_data][unit_amount]".to_string(),
                    amount_minor.to_string(),
                ),
                ("line_items[0][quantity]".to_string(), "1".to_string()),
                ("customer_email".to_string(), user.email.clone()),
                ("success_url".to_string(), success_url),
                ("cancel_url".to_string(), cancel_url),
                ("metadata[user_id]".to_string(), user.id.to_string()),
                ("metadata[currency]".to_string(), currency.to_string()),
                ("metadata[amount_minor]".to_string(), amount_minor.to_string()),
            ];
            if is_ppv {
                params.push(("metadata[is_ppv]".to_string(), "1".to_string()));
                params.push(("metadata[movie_id]".to_string(), purchase_id.to_string()));
                params.push((
                    "metadata[type]".to_string(),
                    content_type.unwrap_or("").to_string(),
                ));
            } else {
                params.push(("metadata[plan_id]".to_string(), purchase_id.to_string()));
                if let Some(pid) = promotion_id {
                    params.push(("metadata[promotion_id]".to_string(), pid.to_string()));
                }
                if let Some(tok) = reservation_token {
                    params.push(("metadata[coupon_reservation]".to_string(), tok.to_string()));
                }
            }

            let resp = client
                .post("https://api.stripe.com/v1/checkout/sessions")
                .bearer_auth(&secret)
                .form(&params)
                .send()
                .await
                .map_err(|_| {
                    (
                        StatusCode::BAD_GATEWAY,
                        "Unable to reach Stripe.".to_string(),
                    )
                })?;

            let body: Value = resp.json().await.unwrap_or(Value::Null);
            let session_id = body
                .get("id")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .to_string();
            let checkout_url = body
                .get("url")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .to_string();
            if session_id.is_empty() || checkout_url.is_empty() {
                return Err((
                    StatusCode::BAD_GATEWAY,
                    "Failed to create Stripe checkout session.".to_string(),
                ));
            }
            bind_coupon_reservation(pool, reservation_token, "stripe", &session_id).await;
            Ok((
                "Stripe checkout session created.".to_string(),
                json!({
                    "gateway": "stripe",
                    "session_id": session_id,
                    "checkout_url": checkout_url,
                }),
            ))
        }
        "razorpay" => {
            let key_id = get_setting(pool, "razorpay_publickey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let secret = get_setting(pool, "razorpay_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            if key_id.is_empty() || secret.is_empty() {
                return Err((
                    StatusCode::SERVICE_UNAVAILABLE,
                    "Razorpay is not configured.".to_string(),
                ));
            }

            let mut notes = json!({
                "user_id": user.id.to_string(),
                "purchase_type": purchase_type,
                "currency": currency,
                "amount_minor": amount_minor.to_string(),
            });
            if is_ppv {
                notes["content_id"] = json!(purchase_id.to_string());
                notes["content_type"] = json!(content_type.unwrap_or(""));
            } else {
                notes["plan_id"] = json!(purchase_id.to_string());
                if let Some(pid) = promotion_id {
                    notes["promotion_id"] = json!(pid.to_string());
                }
                if let Some(tok) = reservation_token {
                    notes["coupon_reservation"] = json!(tok);
                }
            }

            let resp = client
                .post("https://api.razorpay.com/v1/orders")
                .basic_auth(&key_id, Some(&secret))
                .json(&json!({
                    "amount": amount_minor,
                    "currency": currency,
                    "receipt": format!("rcpt_{}_{}", user.id, Utc::now().timestamp()),
                    "payment_capture": 1,
                    "notes": notes,
                }))
                .send()
                .await
                .map_err(|_| {
                    (
                        StatusCode::BAD_GATEWAY,
                        "Unable to reach Razorpay.".to_string(),
                    )
                })?;

            let body: Value = resp.json().await.unwrap_or(Value::Null);
            let order_id = body
                .get("id")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .to_string();
            if order_id.is_empty() {
                return Err((
                    StatusCode::BAD_GATEWAY,
                    "Failed to create Razorpay order.".to_string(),
                ));
            }
            bind_coupon_reservation(pool, reservation_token, "razorpay", &order_id).await;
            Ok((
                "Razorpay order created.".to_string(),
                json!({
                    "gateway": "razorpay",
                    "order_id": order_id,
                    "amount": amount_minor,
                    "currency": currency,
                    "key": key_id,
                }),
            ))
        }
        "paystack" => {
            let secret = get_setting(pool, "paystack_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            if secret.is_empty() {
                return Err((
                    StatusCode::SERVICE_UNAVAILABLE,
                    "Paystack is not configured.".to_string(),
                ));
            }
            let callback_url = format!("{frontend_url}/payment/success?gateway=paystack");
            let mut metadata = json!({
                "user_id": user.id.to_string(),
                "purchase_type": purchase_type,
                "currency": currency,
                "amount_minor": amount_minor.to_string(),
            });
            if is_ppv {
                metadata["content_id"] = json!(purchase_id.to_string());
                metadata["content_type"] = json!(content_type.unwrap_or(""));
            } else {
                metadata["plan_id"] = json!(purchase_id.to_string());
                if let Some(pid) = promotion_id {
                    metadata["promotion_id"] = json!(pid.to_string());
                }
                if let Some(tok) = reservation_token {
                    metadata["coupon_reservation"] = json!(tok);
                }
            }

            let resp = client
                .post("https://api.paystack.co/transaction/initialize")
                .bearer_auth(&secret)
                .json(&json!({
                    "email": user.email,
                    "amount": amount_minor,
                    "currency": currency,
                    "callback_url": callback_url,
                    "metadata": metadata,
                }))
                .send()
                .await
                .map_err(|_| {
                    (
                        StatusCode::BAD_GATEWAY,
                        "Unable to reach Paystack.".to_string(),
                    )
                })?;

            let body: Value = resp.json().await.unwrap_or(Value::Null);
            let auth_url = body
                .pointer("/data/authorization_url")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .to_string();
            let reference = body
                .pointer("/data/reference")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .to_string();
            if auth_url.is_empty() || reference.is_empty() {
                return Err((
                    StatusCode::BAD_GATEWAY,
                    "Failed to initialize Paystack transaction.".to_string(),
                ));
            }
            bind_coupon_reservation(pool, reservation_token, "paystack", &reference).await;
            Ok((
                "Paystack transaction initialized.".to_string(),
                json!({
                    "gateway": "paystack",
                    "authorization_url": auth_url,
                    "reference": reference,
                }),
            ))
        }
        "paypal" => Err((
            StatusCode::BAD_REQUEST,
            "PayPal direct approval redirect requires standard client-side PayPal SDK order ID integration."
                .to_string(),
        )),
        other => Err((
            StatusCode::BAD_REQUEST,
            format!("Payment method [{other}] is not supported for web checkout."),
        )),
    }
}

// ---------------------------------------------------------------------------
// 11. POST /api/v3/subscription/verify-payment
// ---------------------------------------------------------------------------
#[derive(Deserialize)]
struct VerifyGatewayPaymentReq {
    gateway: String,
    session_id: Option<String>,
    order_id: Option<String>,
    payment_id: Option<String>,
    signature: Option<String>,
    reference: Option<String>,
    plan_id: Option<i64>,
    movie_id: Option<i64>,
    #[serde(rename = "type")]
    content_type: Option<String>,
}

async fn verify_subscription_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<VerifyGatewayPaymentReq>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    let gateway = req.gateway.trim().to_ascii_lowercase();
    let user_id = user.id as i64;
    let client = Client::new();

    match gateway.as_str() {
        "stripe" => {
            let Some(session_id) = req.session_id.as_deref().filter(|s| !s.is_empty()) else {
                return error_response(StatusCode::UNPROCESSABLE_ENTITY, "session_id is required.")
                    .into_response();
            };
            let secret = get_setting(&state.pool, "stripe_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let resp = match client
                .get(format!(
                    "https://api.stripe.com/v1/checkout/sessions/{session_id}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
            {
                Ok(r) => r,
                Err(_) => {
                    return error_response(StatusCode::BAD_GATEWAY, "Unable to verify with Stripe.")
                        .into_response()
                }
            };
            let session: Value = resp.json().await.unwrap_or(Value::Null);
            let payment_status = session
                .get("payment_status")
                .and_then(|v| v.as_str())
                .unwrap_or("");
            let meta = session.get("metadata").unwrap_or(&Value::Null);
            let meta_uid = meta.get("user_id").and_then(|v| v.as_str()).unwrap_or("");
            let session_currency = session
                .get("currency")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .to_ascii_uppercase();
            let amount_total = session
                .get("amount_total")
                .and_then(|v| v.as_i64())
                .unwrap_or(0);

            if payment_status != "paid" || meta_uid != user_id.to_string() {
                return error_response(
                    StatusCode::BAD_REQUEST,
                    "Stripe payment is incomplete or does not match this account.",
                )
                .into_response();
            }

            let plan_id = meta
                .get("plan_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok())
                .unwrap_or(0);
            let promotion_id = meta
                .get("promotion_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok());
            let reservation = meta.get("coupon_reservation").and_then(|v| v.as_str());
            let provider_ref = session
                .get("payment_intent")
                .and_then(|v| v.as_str())
                .unwrap_or(session_id);

            match fulfill_verified_payment(
                &state.pool,
                "stripe",
                provider_ref,
                user_id,
                "subscription",
                plan_id,
                amount_total,
                &session_currency,
                promotion_id,
                None,
                reservation,
            )
            .await
            {
                Ok(sub_id) => {
                    let sub = fetch_subscription_by_id(&state.pool, sub_id).await;
                    ok_response(
                        "Subscription activated successfully.",
                        json!({ "subscription": sub }),
                    )
                    .into_response()
                }
                Err(e) => error_response(StatusCode::BAD_REQUEST, &e).into_response(),
            }
        }
        "razorpay" => {
            let (Some(order_id), Some(payment_id), Some(signature)) = (
                req.order_id.as_deref(),
                req.payment_id.as_deref(),
                req.signature.as_deref(),
            ) else {
                return error_response(
                    StatusCode::UNPROCESSABLE_ENTITY,
                    "order_id, payment_id, and signature are required.",
                )
                .into_response();
            };
            let key_id = get_setting(&state.pool, "razorpay_publickey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let secret = get_setting(&state.pool, "razorpay_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            if !verify_hmac_sha256_hex(&secret, &format!("{order_id}|{payment_id}"), signature) {
                return error_response(StatusCode::BAD_REQUEST, "Invalid Razorpay signature.")
                    .into_response();
            }
            let order: Value = match client
                .get(format!("https://api.razorpay.com/v1/orders/{order_id}"))
                .basic_auth(&key_id, Some(&secret))
                .send()
                .await
            {
                Ok(r) => r.json().await.unwrap_or(Value::Null),
                Err(_) => {
                    return error_response(
                        StatusCode::BAD_GATEWAY,
                        "Unable to fetch Razorpay order.",
                    )
                    .into_response()
                }
            };
            let notes = order.get("notes").unwrap_or(&Value::Null);
            if notes.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string()) {
                return error_response(
                    StatusCode::FORBIDDEN,
                    "Razorpay order does not belong to this account.",
                )
                .into_response();
            }
            let payment: Value = match client
                .get(format!("https://api.razorpay.com/v1/payments/{payment_id}"))
                .basic_auth(&key_id, Some(&secret))
                .send()
                .await
            {
                Ok(r) => r.json().await.unwrap_or(Value::Null),
                Err(_) => {
                    return error_response(
                        StatusCode::BAD_GATEWAY,
                        "Unable to fetch Razorpay payment.",
                    )
                    .into_response()
                }
            };
            if payment.get("status").and_then(|v| v.as_str()) != Some("captured") {
                return error_response(
                    StatusCode::BAD_REQUEST,
                    "Razorpay payment is not captured for this order.",
                )
                .into_response();
            }
            let plan_id = notes
                .get("plan_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok())
                .unwrap_or(0);
            let amount = payment.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
            let currency = payment
                .get("currency")
                .and_then(|v| v.as_str())
                .unwrap_or("INR")
                .to_ascii_uppercase();
            let promotion_id = notes
                .get("promotion_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok());
            let reservation = notes.get("coupon_reservation").and_then(|v| v.as_str());

            match fulfill_verified_payment(
                &state.pool,
                "razorpay",
                payment_id,
                user_id,
                "subscription",
                plan_id,
                amount,
                &currency,
                promotion_id,
                None,
                reservation,
            )
            .await
            {
                Ok(sub_id) => {
                    let sub = fetch_subscription_by_id(&state.pool, sub_id).await;
                    ok_response(
                        "Subscription activated successfully.",
                        json!({ "subscription": sub }),
                    )
                    .into_response()
                }
                Err(e) => error_response(StatusCode::BAD_REQUEST, &e).into_response(),
            }
        }
        "paystack" => {
            let Some(reference) = req.reference.as_deref().filter(|s| !s.is_empty()) else {
                return error_response(StatusCode::UNPROCESSABLE_ENTITY, "reference is required.")
                    .into_response();
            };
            let secret = get_setting(&state.pool, "paystack_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let body: Value = match client
                .get(format!(
                    "https://api.paystack.co/transaction/verify/{reference}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
            {
                Ok(r) => r.json().await.unwrap_or(Value::Null),
                Err(_) => {
                    return error_response(
                        StatusCode::BAD_GATEWAY,
                        "Unable to verify with Paystack.",
                    )
                    .into_response()
                }
            };
            let data = body.get("data").unwrap_or(&Value::Null);
            let meta = data.get("metadata").unwrap_or(&Value::Null);
            if !body
                .get("status")
                .and_then(|v| v.as_bool())
                .unwrap_or(false)
                || data.get("status").and_then(|v| v.as_str()) != Some("success")
                || meta.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string())
            {
                return error_response(
                    StatusCode::BAD_REQUEST,
                    "Paystack payment could not be verified.",
                )
                .into_response();
            }
            let plan_id = meta
                .get("plan_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok())
                .unwrap_or(0);
            let amount = data.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
            let currency = data
                .get("currency")
                .and_then(|v| v.as_str())
                .unwrap_or("NGN")
                .to_ascii_uppercase();
            let promotion_id = meta
                .get("promotion_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok());
            let reservation = meta.get("coupon_reservation").and_then(|v| v.as_str());

            match fulfill_verified_payment(
                &state.pool,
                "paystack",
                reference,
                user_id,
                "subscription",
                plan_id,
                amount,
                &currency,
                promotion_id,
                None,
                reservation,
            )
            .await
            {
                Ok(sub_id) => {
                    let sub = fetch_subscription_by_id(&state.pool, sub_id).await;
                    ok_response(
                        "Subscription activated successfully.",
                        json!({ "subscription": sub }),
                    )
                    .into_response()
                }
                Err(e) => error_response(StatusCode::BAD_REQUEST, &e).into_response(),
            }
        }
        _ => {
            error_response(StatusCode::BAD_REQUEST, "Unsupported payment gateway.").into_response()
        }
    }
}

async fn fetch_subscription_by_id(pool: &MySqlPool, id: i64) -> Value {
    let sub: Option<SubscriptionRow> = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, is_trial, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level, CAST(plan_type AS CHAR) AS plan_type, payment_id \
         FROM subscriptions WHERE id = ?",
    )
    .bind(id)
    .fetch_optional(pool)
    .await
    .ok()
    .flatten();
    sub.as_ref()
        .map(format_subscription_row)
        .unwrap_or(Value::Null)
}

async fn fetch_ppv_by_id(pool: &MySqlPool, id: i64) -> Value {
    let row: Option<(i64, i64, i64, String, f64, Option<NaiveDateTime>)> = sqlx::query_as(
        "SELECT id, user_id, movie_id, `type`, CAST(price AS DOUBLE) AS price, view_expiry_date \
         FROM pay_per_views WHERE id = ?",
    )
    .bind(id)
    .fetch_optional(pool)
    .await
    .ok()
    .flatten();
    match row {
        Some((id, user_id, movie_id, ctype, price, expiry)) => json!({
            "id": id,
            "user_id": user_id,
            "movie_id": movie_id,
            "type": ctype,
            "price": price,
            "view_expiry_date": expiry.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
        }),
        None => Value::Null,
    }
}

// ---------------------------------------------------------------------------
// 12 & 13. Mobile Stripe PaymentIntent
// ---------------------------------------------------------------------------
#[derive(Deserialize)]
struct CreateMobileIntentReq {
    purchase_type: String,
    plan_id: Option<i64>,
    movie_id: Option<i64>,
    #[serde(rename = "type")]
    content_type: Option<String>,
    coupon_code: Option<String>,
    coupon_id: Option<i64>,
}

async fn create_mobile_payment_intent(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<CreateMobileIntentReq>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    let user_id = user.id as i64;

    let (purchase_id, promotion_id, pricing_data) = if req.purchase_type == "subscription" {
        let pid = req.plan_id.unwrap_or(0);
        let plan = match find_plan_by_identifier(&state.pool, &json!(pid)).await {
            Ok(Some(p)) if p.status == 1 => p,
            _ => {
                return error_response(
                    StatusCode::NOT_FOUND,
                    "Selected plan is invalid or inactive.",
                )
                .into_response()
            }
        };
        if plan.trial_days.unwrap_or(0) > 0 {
            return match start_eligible_trial(&state.pool, user_id, &plan).await {
                Ok(Some(trial)) => ok_response(
                    "Free trial activated successfully.",
                    json!({
                        "purchase_type": "subscription",
                        "is_trial": true,
                        "trial_days": plan.trial_days.unwrap_or(0),
                        "subscription": format_subscription_row(&trial),
                    }),
                )
                .into_response(),
                Ok(None) => error_response(
                    StatusCode::CONFLICT,
                    "This free trial is available only to accounts with no prior subscription.",
                )
                .into_response(),
                Err(e) => e.into_response(),
            };
        }
        let pricing = match compute_subscription_pricing(
            &state.pool,
            &headers,
            &plan,
            req.coupon_code.as_deref(),
            req.coupon_id,
            Some(user_id),
        )
        .await
        {
            Ok(d) => d,
            Err(err) => return err.into_response(),
        };
        let promo = pricing
            .get("coupon")
            .and_then(|c| c.get("id"))
            .and_then(|v| v.as_i64());
        (plan.id, promo, pricing)
    } else {
        let mid = req.movie_id.unwrap_or(0);
        let ctype = req.content_type.as_deref().unwrap_or("");
        let content = match resolve_ppv_content(&state.pool, ctype, mid).await {
            Ok(Some(c)) => c,
            _ => {
                return error_response(StatusCode::UNPROCESSABLE_ENTITY, "Content not found.")
                    .into_response()
            }
        };
        let pricing = match compute_ppv_pricing(&state.pool, &content, ctype).await {
            Ok(d) => d,
            Err(err) => return err.into_response(),
        };
        (mid, None, pricing)
    };

    let amount = pricing_data
        .get("total_amount")
        .and_then(|v| v.as_f64())
        .unwrap_or(0.0);
    let currency = pricing_data
        .get("currency")
        .and_then(|v| v.as_str())
        .unwrap_or("USD")
        .to_ascii_uppercase();
    let amount_minor = to_minor_units(amount, &currency, "stripe");
    if amount_minor <= 0 {
        return error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "A payment intent is not required for a zero-cost purchase.",
        )
        .into_response();
    }

    let mut reservation_token: Option<String> = None;
    if let Some(pid) = promotion_id {
        match reserve_coupon_for_checkout(&state.pool, pid, user_id).await {
            Ok(tok) => reservation_token = Some(tok),
            Err(msg) => return error_response(StatusCode::CONFLICT, &msg).into_response(),
        }
    }

    let secret = get_setting(&state.pool, "stripe_secretkey")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();
    let pub_key = get_setting(&state.pool, "stripe_publickey")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();

    let params = vec![
        ("amount", amount_minor.to_string()),
        ("currency", currency.to_ascii_lowercase()),
        ("automatic_payment_methods[enabled]", "true".to_string()),
        ("receipt_email", user.email.clone()),
        ("metadata[user_id]", user_id.to_string()),
        ("metadata[purchase_type]", req.purchase_type.clone()),
        ("metadata[purchase_id]", purchase_id.to_string()),
        (
            "metadata[content_type]",
            req.content_type.clone().unwrap_or_default(),
        ),
        (
            "metadata[promotion_id]",
            promotion_id.map(|p| p.to_string()).unwrap_or_default(),
        ),
        (
            "metadata[coupon_reservation]",
            reservation_token.clone().unwrap_or_default(),
        ),
    ];

    let resp = match Client::new()
        .post("https://api.stripe.com/v1/payment_intents")
        .bearer_auth(&secret)
        .form(&params)
        .send()
        .await
    {
        Ok(r) => r,
        Err(_) => {
            release_coupon_reservation(&state.pool, reservation_token.as_deref()).await;
            return error_response(
                StatusCode::BAD_GATEWAY,
                "Unable to start payment. Please try again.",
            )
            .into_response();
        }
    };

    let intent: Value = resp.json().await.unwrap_or(Value::Null);
    let intent_id = intent.get("id").and_then(|v| v.as_str()).unwrap_or("");
    let client_secret = intent
        .get("client_secret")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    if intent_id.is_empty() || client_secret.is_empty() {
        release_coupon_reservation(&state.pool, reservation_token.as_deref()).await;
        return error_response(
            StatusCode::BAD_GATEWAY,
            "Unable to start payment. Please try again.",
        )
        .into_response();
    }

    bind_coupon_reservation(
        &state.pool,
        reservation_token.as_deref(),
        "stripe",
        intent_id,
    )
    .await;
    let _ = sqlx::query(
        "INSERT IGNORE INTO verified_payments \
         (gateway, provider_reference, user_id, purchase_type, purchase_id, amount_minor, currency, created_at, updated_at) \
         VALUES ('stripe', ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(intent_id)
    .bind(user_id)
    .bind(&req.purchase_type)
    .bind(purchase_id)
    .bind(amount_minor)
    .bind(&currency)
    .execute(&state.pool)
    .await;

    ok_response(
        "Payment intent created.",
        json!({
            "payment_intent_id": intent_id,
            "client_secret": client_secret,
            "publishable_key": pub_key,
            "amount": amount_minor,
            "currency": currency,
        }),
    )
    .into_response()
}

#[derive(Deserialize)]
struct VerifyMobileIntentReq {
    payment_intent_id: String,
}

async fn verify_mobile_payment_intent(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<VerifyMobileIntentReq>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    let user_id = user.id as i64;
    let secret = get_setting(&state.pool, "stripe_secretkey")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();

    let resp = match Client::new()
        .get(format!(
            "https://api.stripe.com/v1/payment_intents/{}",
            req.payment_intent_id
        ))
        .bearer_auth(&secret)
        .send()
        .await
    {
        Ok(r) => r,
        Err(_) => {
            return error_response(
                StatusCode::BAD_REQUEST,
                "Payment verification failed. Please contact support if you were charged.",
            )
            .into_response()
        }
    };
    let intent: Value = resp.json().await.unwrap_or(Value::Null);
    let intent_id = intent.get("id").and_then(|v| v.as_str()).unwrap_or("");
    let status = intent.get("status").and_then(|v| v.as_str()).unwrap_or("");
    let amount = intent.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
    let currency = intent
        .get("currency")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_uppercase();
    let meta = intent.get("metadata").unwrap_or(&Value::Null);

    let receipt: Option<VerifiedPaymentRow> = sqlx::query_as(
        "SELECT id, user_id, purchase_type, purchase_id, amount_minor, currency, fulfillment_id, fulfilled_at \
         FROM verified_payments WHERE gateway = 'stripe' AND provider_reference = ? AND user_id = ? LIMIT 1",
    )
    .bind(intent_id)
    .bind(user_id)
    .fetch_optional(&state.pool)
    .await
    .ok()
    .flatten();

    let Some(receipt) = receipt else {
        return error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Payment is incomplete or does not match this account and purchase.",
        )
        .into_response();
    };

    if status != "succeeded"
        || meta.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string())
        || meta.get("purchase_type").and_then(|v| v.as_str()) != Some(&receipt.purchase_type)
        || meta
            .get("purchase_id")
            .and_then(|v| v.as_str())
            .and_then(|s| s.parse::<i64>().ok())
            != Some(receipt.purchase_id)
        || amount != receipt.amount_minor
        || currency != receipt.currency.to_ascii_uppercase()
    {
        return error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Payment is incomplete or does not match this account and purchase.",
        )
        .into_response();
    }

    let promotion_id = meta
        .get("promotion_id")
        .and_then(|v| v.as_str())
        .and_then(|s| s.parse::<i64>().ok());
    let content_type = meta.get("content_type").and_then(|v| v.as_str());
    let reservation = meta.get("coupon_reservation").and_then(|v| v.as_str());

    match fulfill_verified_payment(
        &state.pool,
        "stripe",
        intent_id,
        user_id,
        &receipt.purchase_type,
        receipt.purchase_id,
        receipt.amount_minor,
        &receipt.currency,
        promotion_id,
        content_type,
        reservation,
    )
    .await
    {
        Ok(fid) => {
            let data = if receipt.purchase_type == "subscription" {
                json!({
                    "purchase_type": "subscription",
                    "subscription": fetch_subscription_by_id(&state.pool, fid).await,
                })
            } else {
                json!({
                    "purchase_type": "pay_per_view",
                    "ppv": fetch_ppv_by_id(&state.pool, fid).await,
                })
            };
            ok_response("Payment verified and purchase fulfilled.", data).into_response()
        }
        Err(_) => error_response(
            StatusCode::BAD_REQUEST,
            "Payment verification failed. Please contact support if you were charged.",
        )
        .into_response(),
    }
}

// ---------------------------------------------------------------------------
// 14 & 15. Pay-Per-View Checkout & Verification
// ---------------------------------------------------------------------------
#[derive(Deserialize)]
struct ProcessPpvPaymentReq {
    #[serde(rename = "type")]
    content_type: String,
    movie_id: i64,
    payment_method: String,
}

async fn process_pay_per_view_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<ProcessPpvPaymentReq>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    let user_id = user.id as i64;
    let content = match resolve_ppv_content(&state.pool, &req.content_type, req.movie_id).await {
        Ok(Some(c)) => c,
        Ok(None) => {
            return error_response(StatusCode::NOT_FOUND, "Content not found.").into_response()
        }
        Err(_) => {
            return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                .into_response()
        }
    };

    let price_data = match compute_ppv_pricing(&state.pool, &content, &req.content_type).await {
        Ok(d) => d,
        Err(err) => return err.into_response(),
    };
    let final_price = price_data
        .get("total_amount")
        .and_then(|v| v.as_f64())
        .unwrap_or(0.0);
    let currency = price_data
        .get("currency")
        .and_then(|v| v.as_str())
        .unwrap_or("USD")
        .to_ascii_uppercase();
    let payment_method = req.payment_method.trim().to_ascii_lowercase();

    if payment_method == "free" && final_price > 0.0 {
        return error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This content is not eligible for free checkout.",
        )
        .into_response();
    }

    if final_price <= 0.0 {
        let free_ref = format!("FREE-{}", Uuid::new_v4().to_string().to_uppercase());
        let mut tx = match state.pool.begin().await {
            Ok(t) => t,
            Err(_) => {
                return error_response(StatusCode::SERVICE_UNAVAILABLE, "Database error")
                    .into_response()
            }
        };
        let ppv_id = match activate_ppv_tx(
            &mut tx,
            user_id,
            &content,
            &req.content_type,
            0.0,
            "free",
            &free_ref,
        )
        .await
        {
            Ok(id) => id,
            Err(e) => return error_response(StatusCode::INTERNAL_SERVER_ERROR, &e).into_response(),
        };
        let _ = tx.commit().await;
        return ok_response(
            "Content rented successfully.",
            json!({
                "success": true,
                "ppv": fetch_ppv_by_id(&state.pool, ppv_id).await,
            }),
        )
        .into_response();
    }

    let frontend_url = std::env::var("FRONTEND_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_else(|_| "http://localhost:3000".to_string());
    let frontend_url = frontend_url.trim_end_matches('/');
    let amount_minor = to_minor_units(final_price, &currency, &payment_method);

    match create_gateway_checkout_session(
        &state.pool,
        &payment_method,
        "pay_per_view",
        content.id,
        &content.name,
        Some(&req.content_type),
        amount_minor,
        &currency,
        &user,
        None,
        frontend_url,
        None,
    )
    .await
    {
        Ok((msg, data)) => ok_response(&msg, data).into_response(),
        Err((status, msg)) => error_response(status, &msg).into_response(),
    }
}

async fn verify_pay_per_view_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<VerifyGatewayPaymentReq>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    let user_id = user.id as i64;
    let gateway = req.gateway.trim().to_ascii_lowercase();
    let client = Client::new();

    match gateway.as_str() {
        "stripe" => {
            let Some(session_id) = req.session_id.as_deref().filter(|s| !s.is_empty()) else {
                return error_response(StatusCode::UNPROCESSABLE_ENTITY, "session_id is required.")
                    .into_response();
            };
            let secret = get_setting(&state.pool, "stripe_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let session: Value = match client
                .get(format!(
                    "https://api.stripe.com/v1/checkout/sessions/{session_id}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
            {
                Ok(r) => r.json().await.unwrap_or(Value::Null),
                Err(_) => {
                    return error_response(StatusCode::BAD_GATEWAY, "Unable to verify with Stripe.")
                        .into_response()
                }
            };
            let meta = session.get("metadata").unwrap_or(&Value::Null);
            if session.get("payment_status").and_then(|v| v.as_str()) != Some("paid")
                || meta.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string())
            {
                return error_response(
                    StatusCode::BAD_REQUEST,
                    "Stripe payment is incomplete or does not match this account.",
                )
                .into_response();
            }
            let movie_id = meta
                .get("movie_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok())
                .or(req.movie_id)
                .unwrap_or(0);
            let ctype = meta
                .get("type")
                .and_then(|v| v.as_str())
                .or(req.content_type.as_deref())
                .unwrap_or("movie");
            let amount_total = session
                .get("amount_total")
                .and_then(|v| v.as_i64())
                .unwrap_or(0);
            let currency = session
                .get("currency")
                .and_then(|v| v.as_str())
                .unwrap_or("USD")
                .to_ascii_uppercase();
            let provider_ref = session
                .get("payment_intent")
                .and_then(|v| v.as_str())
                .unwrap_or(session_id);

            match fulfill_verified_payment(
                &state.pool,
                "stripe",
                provider_ref,
                user_id,
                "pay_per_view",
                movie_id,
                amount_total,
                &currency,
                None,
                Some(ctype),
                None,
            )
            .await
            {
                Ok(ppv_id) => ok_response(
                    "Pay-per-view content unlocked.",
                    json!({ "ppv": fetch_ppv_by_id(&state.pool, ppv_id).await }),
                )
                .into_response(),
                Err(e) => error_response(StatusCode::BAD_REQUEST, &e).into_response(),
            }
        }
        "razorpay" => {
            let (Some(order_id), Some(payment_id), Some(signature)) = (
                req.order_id.as_deref(),
                req.payment_id.as_deref(),
                req.signature.as_deref(),
            ) else {
                return error_response(
                    StatusCode::UNPROCESSABLE_ENTITY,
                    "order_id, payment_id, and signature are required.",
                )
                .into_response();
            };
            let key_id = get_setting(&state.pool, "razorpay_publickey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let secret = get_setting(&state.pool, "razorpay_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            if !verify_hmac_sha256_hex(&secret, &format!("{order_id}|{payment_id}"), signature) {
                return error_response(StatusCode::BAD_REQUEST, "Invalid Razorpay signature.")
                    .into_response();
            }
            let order: Value = match client
                .get(format!("https://api.razorpay.com/v1/orders/{order_id}"))
                .basic_auth(&key_id, Some(&secret))
                .send()
                .await
            {
                Ok(r) => r.json().await.unwrap_or(Value::Null),
                Err(_) => {
                    return error_response(
                        StatusCode::BAD_GATEWAY,
                        "Unable to fetch Razorpay order.",
                    )
                    .into_response()
                }
            };
            let notes = order.get("notes").unwrap_or(&Value::Null);
            if notes.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string()) {
                return error_response(
                    StatusCode::FORBIDDEN,
                    "Razorpay order does not belong to this account.",
                )
                .into_response();
            }
            let payment: Value = match client
                .get(format!("https://api.razorpay.com/v1/payments/{payment_id}"))
                .basic_auth(&key_id, Some(&secret))
                .send()
                .await
            {
                Ok(r) => r.json().await.unwrap_or(Value::Null),
                Err(_) => {
                    return error_response(
                        StatusCode::BAD_GATEWAY,
                        "Unable to fetch Razorpay payment.",
                    )
                    .into_response()
                }
            };
            if payment.get("status").and_then(|v| v.as_str()) != Some("captured") {
                return error_response(
                    StatusCode::BAD_REQUEST,
                    "Razorpay payment is not captured.",
                )
                .into_response();
            }
            let content_id = notes
                .get("content_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok())
                .unwrap_or(0);
            let ctype = notes
                .get("content_type")
                .and_then(|v| v.as_str())
                .unwrap_or("movie");
            let amount = payment.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
            let currency = payment
                .get("currency")
                .and_then(|v| v.as_str())
                .unwrap_or("INR")
                .to_ascii_uppercase();

            match fulfill_verified_payment(
                &state.pool,
                "razorpay",
                payment_id,
                user_id,
                "pay_per_view",
                content_id,
                amount,
                &currency,
                None,
                Some(ctype),
                None,
            )
            .await
            {
                Ok(ppv_id) => ok_response(
                    "Pay-per-view content unlocked.",
                    json!({ "ppv": fetch_ppv_by_id(&state.pool, ppv_id).await }),
                )
                .into_response(),
                Err(e) => error_response(StatusCode::BAD_REQUEST, &e).into_response(),
            }
        }
        "paystack" => {
            let Some(reference) = req.reference.as_deref().filter(|s| !s.is_empty()) else {
                return error_response(StatusCode::UNPROCESSABLE_ENTITY, "reference is required.")
                    .into_response();
            };
            let secret = get_setting(&state.pool, "paystack_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let body: Value = match client
                .get(format!(
                    "https://api.paystack.co/transaction/verify/{reference}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
            {
                Ok(r) => r.json().await.unwrap_or(Value::Null),
                Err(_) => {
                    return error_response(
                        StatusCode::BAD_GATEWAY,
                        "Unable to verify with Paystack.",
                    )
                    .into_response()
                }
            };
            let data = body.get("data").unwrap_or(&Value::Null);
            let meta = data.get("metadata").unwrap_or(&Value::Null);
            if !body
                .get("status")
                .and_then(|v| v.as_bool())
                .unwrap_or(false)
                || data.get("status").and_then(|v| v.as_str()) != Some("success")
                || meta.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string())
            {
                return error_response(
                    StatusCode::BAD_REQUEST,
                    "Paystack payment could not be verified.",
                )
                .into_response();
            }
            let content_id = meta
                .get("content_id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok())
                .unwrap_or(0);
            let ctype = meta
                .get("content_type")
                .and_then(|v| v.as_str())
                .unwrap_or("movie");
            let amount = data.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
            let currency = data
                .get("currency")
                .and_then(|v| v.as_str())
                .unwrap_or("NGN")
                .to_ascii_uppercase();

            match fulfill_verified_payment(
                &state.pool,
                "paystack",
                reference,
                user_id,
                "pay_per_view",
                content_id,
                amount,
                &currency,
                None,
                Some(ctype),
                None,
            )
            .await
            {
                Ok(ppv_id) => ok_response(
                    "Pay-per-view content unlocked.",
                    json!({ "ppv": fetch_ppv_by_id(&state.pool, ppv_id).await }),
                )
                .into_response(),
                Err(e) => error_response(StatusCode::BAD_REQUEST, &e).into_response(),
            }
        }
        _ => {
            error_response(StatusCode::BAD_REQUEST, "Unsupported payment gateway.").into_response()
        }
    }
}

pub(crate) fn verify_hmac_sha256_hex(secret: &str, payload: &str, expected_hex: &str) -> bool {
    let Ok(expected_bytes) = hex::decode(expected_hex.trim()) else {
        return false;
    };
    let Ok(mut mac) = HmacSha256::new_from_slice(secret.as_bytes()) else {
        return false;
    };
    mac.update(payload.as_bytes());
    mac.verify_slice(&expected_bytes).is_ok()
}

// ---------------------------------------------------------------------------
// 16-26. PPV Lists & Unlocked / Rented Content
// ---------------------------------------------------------------------------
#[derive(Default, Deserialize)]
struct PpvListQuery {
    page: Option<u64>,
    per_page: Option<u64>,
    is_restricted: Option<i8>,
}

#[derive(FromRow)]
struct PpvEntertainmentItem {
    id: i64,
    name: String,
    #[sqlx(rename = "type")]
    content_type: String,
    slug: Option<String>,
    price: Option<f64>,
    discount: Option<f64>,
    access_duration: Option<i32>,
    available_for: Option<i32>,
    description: Option<String>,
    poster_url: Option<String>,
    thumbnail_url: Option<String>,
    is_restricted: Option<i8>,
    movie_access: Option<String>,
}

#[derive(FromRow)]
struct PpvVideoItem {
    id: i64,
    name: String,
    slug: Option<String>,
    price: Option<f64>,
    discount: Option<f64>,
    access_duration: Option<i32>,
    available_for: Option<i32>,
    poster_url: Option<String>,
    is_restricted: Option<i8>,
    access: Option<String>,
}

#[derive(FromRow)]
struct PpvEpisodeItem {
    id: i64,
    name: String,
    slug: Option<String>,
    price: Option<f64>,
    discount: Option<f64>,
    access_duration: Option<i32>,
    available_for: Option<i32>,
    poster_url: Option<String>,
    is_restricted: Option<i8>,
    access: Option<String>,
}

fn map_ppv_entertainment(e: PpvEntertainmentItem) -> Value {
    let folder = if e.content_type == "tvshow" {
        "tvshow"
    } else {
        "movie"
    };
    json!({
        "id": e.id,
        "name": e.name,
        "type": e.content_type,
        "slug": e.slug,
        "price": e.price.unwrap_or(0.0),
        "discount": e.discount.unwrap_or(0.0),
        "access_duration": e.access_duration,
        "available_for": e.available_for,
        "description": e.description,
        "poster_image": storage_url(e.poster_url.as_deref(), folder, ""),
        "thumbnail_image": storage_url(e.thumbnail_url.as_deref(), folder, ""),
        "is_restricted": e.is_restricted.unwrap_or(0),
        "movie_access": e.movie_access,
    })
}

fn map_ppv_video(v: PpvVideoItem) -> Value {
    json!({
        "id": v.id,
        "name": v.name,
        "type": "video",
        "slug": v.slug,
        "price": v.price.unwrap_or(0.0),
        "discount": v.discount.unwrap_or(0.0),
        "access_duration": v.access_duration,
        "available_for": v.available_for,
        "poster_image": storage_url(v.poster_url.as_deref(), "video", ""),
        "is_restricted": v.is_restricted.unwrap_or(0),
        "access": v.access,
    })
}

fn map_ppv_episode(e: PpvEpisodeItem) -> Value {
    json!({
        "id": e.id,
        "name": e.name,
        "type": "episode",
        "slug": e.slug,
        "price": e.price.unwrap_or(0.0),
        "discount": e.discount.unwrap_or(0.0),
        "access_duration": e.access_duration,
        "available_for": e.available_for,
        "poster_image": storage_url(e.poster_url.as_deref(), "episode", ""),
        "is_restricted": e.is_restricted.unwrap_or(0),
        "access": e.access,
    })
}

async fn pay_per_view_list_v2_v3(
    State(state): State<AppState>,
    Query(query): Query<PpvListQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);

    let movies: Vec<PpvEntertainmentItem> = sqlx::query_as(
        "SELECT id, name, `type`, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, description, poster_url, thumbnail_url, is_restricted, movie_access \
         FROM entertainments WHERE status = 1 AND movie_access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(query.is_restricted)
    .bind(query.is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let videos: Vec<PpvVideoItem> = sqlx::query_as(
        "SELECT id, name, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, poster_url, is_restricted, access \
         FROM videos WHERE status = 1 AND access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(query.is_restricted)
    .bind(query.is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let episodes: Vec<PpvEpisodeItem> = sqlx::query_as(
        "SELECT id, name, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, poster_url, is_restricted, access \
         FROM episodes WHERE status = 1 AND access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(query.is_restricted)
    .bind(query.is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    Ok(ok_response(
        "Pay-per-view content retrieved successfully.",
        json!({
            "movies": movies.into_iter().map(map_ppv_entertainment).collect::<Vec<_>>(),
            "videos": videos.into_iter().map(map_ppv_video).collect::<Vec<_>>(),
            "episodes": episodes.into_iter().map(map_ppv_episode).collect::<Vec<_>>(),
        }),
    ))
}

async fn ppv_movies_list(
    State(state): State<AppState>,
    Query(query): Query<PpvListQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let movies: Vec<PpvEntertainmentItem> = sqlx::query_as(
        "SELECT id, name, `type`, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, description, poster_url, thumbnail_url, is_restricted, movie_access \
         FROM entertainments WHERE status = 1 AND `type` = 'movie' AND movie_access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(query.is_restricted)
    .bind(query.is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    Ok(ok_response(
        "Pay-per-view movies retrieved successfully.",
        Value::Array(movies.into_iter().map(map_ppv_entertainment).collect()),
    ))
}

async fn ppv_videos_list(
    State(state): State<AppState>,
    Query(query): Query<PpvListQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let videos: Vec<PpvVideoItem> = sqlx::query_as(
        "SELECT id, name, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, poster_url, is_restricted, access \
         FROM videos WHERE status = 1 AND access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(query.is_restricted)
    .bind(query.is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    Ok(ok_response(
        "Pay-per-view videos retrieved successfully.",
        Value::Array(videos.into_iter().map(map_ppv_video).collect()),
    ))
}

async fn ppv_episodes_list(
    State(state): State<AppState>,
    Query(query): Query<PpvListQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let episodes: Vec<PpvEpisodeItem> = sqlx::query_as(
        "SELECT id, name, slug, CAST(price AS DOUBLE) AS price, CAST(discount AS DOUBLE) AS discount, \
                access_duration, available_for, poster_url, is_restricted, access \
         FROM episodes WHERE status = 1 AND access = 'pay-per-view' AND deleted_at IS NULL \
           AND (? IS NULL OR is_restricted = ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(query.is_restricted)
    .bind(query.is_restricted)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    Ok(ok_response(
        "Pay-per-view episodes retrieved successfully.",
        Value::Array(episodes.into_iter().map(map_ppv_episode).collect()),
    ))
}

async fn unlocked_content_for_user(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let movies: Vec<PpvEntertainmentItem> = sqlx::query_as(
        "SELECT e.id, e.name, e.`type`, e.slug, CAST(e.price AS DOUBLE) AS price, \
                CAST(e.discount AS DOUBLE) AS discount, e.access_duration, e.available_for, \
                e.description, e.poster_url, e.thumbnail_url, e.is_restricted, e.movie_access \
         FROM entertainments e \
         WHERE e.movie_access = 'pay-per-view' AND e.`type` = 'movie' AND e.status = 1 AND e.deleted_at IS NULL \
           AND EXISTS ( \
             SELECT 1 FROM pay_per_views p WHERE p.movie_id = e.id AND p.user_id = ? AND p.`type` = 'movie' \
               AND (p.view_expiry_date IS NULL OR p.view_expiry_date > UTC_TIMESTAMP()) \
               AND (p.first_play_date IS NULL OR DATE_ADD(p.first_play_date, INTERVAL p.access_duration DAY) > UTC_TIMESTAMP()) \
           )",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;

    let tvshows: Vec<PpvEntertainmentItem> = sqlx::query_as(
        "SELECT e.id, e.name, e.`type`, e.slug, CAST(e.price AS DOUBLE) AS price, \
                CAST(e.discount AS DOUBLE) AS discount, e.access_duration, e.available_for, \
                e.description, e.poster_url, e.thumbnail_url, e.is_restricted, e.movie_access \
         FROM entertainments e \
         WHERE e.movie_access = 'pay-per-view' AND e.`type` = 'tvshow' AND e.status = 1 AND e.deleted_at IS NULL \
           AND EXISTS ( \
             SELECT 1 FROM pay_per_views p WHERE p.movie_id = e.id AND p.user_id = ? AND p.`type` = 'tvshow' \
               AND (p.view_expiry_date IS NULL OR p.view_expiry_date > UTC_TIMESTAMP()) \
               AND (p.first_play_date IS NULL OR DATE_ADD(p.first_play_date, INTERVAL p.access_duration DAY) > UTC_TIMESTAMP()) \
           )",
    )
    .bind(user_id)
    .fetch_all(pool)
    .await?;

    let videos: Vec<PpvVideoItem> = sqlx::query_as(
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

    let episodes: Vec<PpvEpisodeItem> = sqlx::query_as(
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

    Ok(json!({
        "movies": movies.into_iter().map(map_ppv_entertainment).collect::<Vec<_>>(),
        "tvshows": tvshows.into_iter().map(map_ppv_entertainment).collect::<Vec<_>>(),
        "videos": videos.into_iter().map(map_ppv_video).collect::<Vec<_>>(),
        "episodes": episodes.into_iter().map(map_ppv_episode).collect::<Vec<_>>(),
    }))
}

async fn unlocked_content(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = unlocked_content_for_user(&state.pool, user.id).await?;
    Ok(ok_response(
        "Unlocked content retrieved successfully.",
        data,
    ))
}

async fn rented_content_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = unlocked_content_for_user(&state.pool, user.id).await?;
    Ok(ok_response("Rented content retrieved successfully.", data))
}

// ---------------------------------------------------------------------------
// 27. POST /api/save-payment-pay-per-view (410 Gone)
// ---------------------------------------------------------------------------
async fn save_payment_pay_per_view(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    let _user = authenticate(&state, &headers).await?;
    Ok(error_response(
        StatusCode::GONE,
        "Direct client payment recording is no longer supported.",
    ))
}

// ---------------------------------------------------------------------------
// 28. POST /api/start-date
// ---------------------------------------------------------------------------
#[derive(Deserialize)]
struct SetStartDateReq {
    entertainment_id: i64,
    entertainment_type: String,
}

async fn set_start_date(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<SetStartDateReq>,
) -> Result<impl IntoResponse, ApiError> {
    let user = authenticate(&state, &headers).await?;
    sqlx::query(
        "UPDATE pay_per_views \
         SET first_play_date = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE user_id = ? AND movie_id = ? AND `type` = ? \
           AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP()) \
           AND first_play_date IS NULL",
    )
    .bind(user.id)
    .bind(req.entertainment_id)
    .bind(&req.entertainment_type)
    .execute(&state.pool)
    .await?;

    Ok((StatusCode::OK, Json(json!({ "success": true }))))
}

// ---------------------------------------------------------------------------
// 29. GET /api/transaction-history
// ---------------------------------------------------------------------------
#[derive(Default, Deserialize)]
struct TransactionHistoryQuery {
    page: Option<u64>,
    per_page: Option<u64>,
}

#[derive(FromRow)]
struct PpvTxHistoryRow {
    id: i64,
    movie_id: i64,
    #[sqlx(rename = "type")]
    content_type: String,
    price: Option<f64>,
    content_price: Option<f64>,
    discount_percentage: Option<f64>,
    view_expiry_date: Option<NaiveDateTime>,
    access_duration: Option<i32>,
    created_at: Option<NaiveDateTime>,
    payment_type: Option<String>,
    payment_status: Option<String>,
    transaction_id: Option<String>,
}

async fn transaction_history(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<TransactionHistoryQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);

    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM pay_per_views WHERE user_id = ?")
        .bind(user.id)
        .fetch_one(&state.pool)
        .await?;

    let rows: Vec<PpvTxHistoryRow> = sqlx::query_as(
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
    .bind(user.id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let items: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            json!({
                "id": r.id,
                "movie_id": r.movie_id,
                "type": r.content_type,
                "price": r.price.unwrap_or(0.0),
                "content_price": r.content_price.unwrap_or(0.0),
                "discount_percentage": r.discount_percentage.unwrap_or(0.0),
                "view_expiry_date": r.view_expiry_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "access_duration": r.access_duration,
                "payment_type": r.payment_type,
                "payment_status": r.payment_status,
                "transaction_id": r.transaction_id,
                "created_at": r.created_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
            })
        })
        .collect();

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": Value::Null,
            "data": items,
            "pagination": {
                "total": total,
                "per_page": per_page,
                "current_page": page,
                "last_page": last_page,
            }
        })),
    ))
}

// ---------------------------------------------------------------------------
// 30 & 31. Check Episode / Movie Purchase
// ---------------------------------------------------------------------------
#[derive(Deserialize)]
struct EpisodePurchaseQuery {
    episode_id: i64,
}

async fn check_episode_purchase(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<EpisodePurchaseQuery>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(_) => {
            return (
                StatusCode::OK,
                Json(json!({
                    "status": false,
                    "message": "User not authenticated",
                    "is_purchased": false,
                })),
            )
        }
    };

    let access: Option<Option<String>> = sqlx::query_scalar(
        "SELECT access FROM episodes WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(query.episode_id)
    .fetch_optional(&state.pool)
    .await
    .ok();

    let Some(access) = access else {
        return (
            StatusCode::OK,
            Json(json!({
                "status": false,
                "message": "Episode not found",
                "is_purchased": false,
            })),
        );
    };

    if access.as_deref() != Some("pay-per-view") {
        return (
            StatusCode::OK,
            Json(json!({
                "status": true,
                "message": "Episode is not pay-per-view",
                "is_purchased": true,
            })),
        );
    }

    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM pay_per_views \
         WHERE user_id = ? AND movie_id = ? AND `type` = 'episode' \
           AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP()) \
           AND (first_play_date IS NULL OR DATE_ADD(first_play_date, INTERVAL access_duration DAY) > UTC_TIMESTAMP())",
    )
    .bind(user.id)
    .bind(query.episode_id)
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    let has_purchased = count > 0;
    (
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": if has_purchased { "Episode is purchased" } else { "Episode is not purchased" },
            "is_purchased": has_purchased,
            "is_pay_per_view": true,
            "episode_id": query.episode_id,
        })),
    )
}

#[derive(Deserialize)]
struct MoviePurchaseQuery {
    movie_id: i64,
}

async fn check_movie_purchase(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<MoviePurchaseQuery>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(_) => {
            return (
                StatusCode::OK,
                Json(json!({
                    "status": false,
                    "message": "User not authenticated",
                    "is_purchased": false,
                })),
            )
        }
    };

    let access: Option<Option<String>> = sqlx::query_scalar(
        "SELECT movie_access FROM entertainments WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(query.movie_id)
    .fetch_optional(&state.pool)
    .await
    .ok();

    let Some(access) = access else {
        return (
            StatusCode::OK,
            Json(json!({
                "status": false,
                "message": "Movie not found",
                "is_purchased": false,
            })),
        );
    };

    if access.as_deref() != Some("pay-per-view") {
        return (
            StatusCode::OK,
            Json(json!({
                "status": true,
                "message": "Movie is not pay-per-view",
                "is_purchased": true,
            })),
        );
    }

    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM pay_per_views \
         WHERE user_id = ? AND movie_id = ? AND `type` = 'movie' \
           AND (view_expiry_date IS NULL OR view_expiry_date > UTC_TIMESTAMP()) \
           AND (first_play_date IS NULL OR DATE_ADD(first_play_date, INTERVAL access_duration DAY) > UTC_TIMESTAMP())",
    )
    .bind(user.id)
    .bind(query.movie_id)
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    let has_purchased = count > 0;
    (
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": if has_purchased { "Movie is purchased" } else { "Movie is not purchased" },
            "is_purchased": has_purchased,
            "is_pay_per_view": true,
            "movie_id": query.movie_id,
        })),
    )
}
