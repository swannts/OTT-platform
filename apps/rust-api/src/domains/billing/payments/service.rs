use chrono::{DateTime, Duration, NaiveDateTime, Utc};
use hmac::{Hmac, Mac};
use reqwest::Client;
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use sqlx::{MySql, MySqlPool, Transaction};
use uuid::Uuid;

use crate::{
    shared::{get_setting, get_settings, pagination_bounds, storage_url, AuthUser},
    ApiError,
};

use super::{
    models::{
        CalculatePpvPriceReq, CalculateSubscriptionPriceReq, CouponRow, CreateMobileIntentReq,
        EpisodePurchaseQuery, MoviePurchaseQuery, PaymentError, PlanRow, PpvContentRow,
        PpvEntertainmentItem, PpvEpisodeItem, PpvListQuery, PpvVideoItem, ProcessPpvPaymentReq,
        ProcessSubscriptionPaymentReq, ResolvedPricing, SetStartDateReq, SubscriptionRow,
        TransactionHistoryQuery, ValidateCouponReq, VerifyGatewayPaymentReq, VerifyMobileIntentReq,
    },
    repository,
};

type HmacSha256 = Hmac<Sha256>;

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

pub(crate) async fn resolve_ppv_content(
    pool: &MySqlPool,
    content_type: &str,
    id: i64,
) -> Result<Option<PpvContentRow>, ApiError> {
    repository::resolve_ppv_content(pool, content_type, id).await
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
    repository::bind_coupon_reservation_row(pool, tok, provider, provider_reference).await;
}

pub(crate) async fn release_coupon_reservation(pool: &MySqlPool, token: Option<&str>) {
    let Some(tok) = token.filter(|s| !s.is_empty()) else {
        return;
    };
    repository::release_coupon_reservation_row(pool, tok).await;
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
    if let Ok(id_num) = id_str.parse::<i64>() {
        repository::find_plan_by_id(pool, id_num).await
    } else {
        repository::find_plan_by_public_id(pool, &id_str).await
    }
}

async fn resolve_plan_pricing(
    pool: &MySqlPool,
    plan: &PlanRow,
    country_code: Option<&str>,
) -> Result<ResolvedPricing, PaymentError> {
    let regional_prices = repository::fetch_regional_prices_for_plan(pool, plan.id)
        .await
        .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?;

    let discount_pct = plan.discount_percentage.unwrap_or(0.0).clamp(0.0, 100.0);

    if regional_prices.is_empty() {
        let code = repository::current_currency(pool).await;
        let dp = repository::currency_decimal_places(pool, &code)
            .await
            .unwrap_or(2);
        if dp != 0 && dp != 2 {
            return Err(PaymentError::JsonStatus(
                422,
                "The configured currency precision is not supported by the payment providers."
                    .to_string(),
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

    let country = country_code.ok_or_else(|| {
        PaymentError::JsonStatus(
            422,
            "Regional pricing requires a trusted country signal from the configured edge."
                .to_string(),
        )
    })?;

    let matched = regional_prices
        .into_iter()
        .find(|rp| rp.country_code.eq_ignore_ascii_case(country))
        .ok_or_else(|| {
            PaymentError::JsonStatus(
                422,
                "A price is not configured for this territory.".to_string(),
            )
        })?;

    let code = matched.currency_code.to_ascii_uppercase();
    let dp = repository::currency_decimal_places(pool, &code)
        .await
        .unwrap_or(2);
    let discounted = round_dp(matched.amount - (matched.amount * discount_pct / 100.0), dp);
    Ok(ResolvedPricing {
        amount: matched.amount,
        discounted_amount: discounted,
        currency: code,
        decimal_places: dp,
        country_code: Some(country.to_string()),
        regional: true,
    })
}

async fn plan_limitations_json(pool: &MySqlPool, plan_id: i64) -> Vec<Value> {
    let rows = repository::fetch_plan_limitations(pool, plan_id).await;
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

pub(crate) async fn get_payment_methods(pool: &MySqlPool) -> Result<Value, PaymentError> {
    let settings = get_settings(
        pool,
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

    Ok(json!({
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
    }))
}

pub(crate) async fn get_subscription_plans(
    pool: &MySqlPool,
    country_code: Option<&str>,
) -> Result<Value, PaymentError> {
    let plans = repository::list_active_plans_ordered(pool).await?;
    let mut out = Vec::with_capacity(plans.len());
    for plan in &plans {
        let resolved = match resolve_plan_pricing(pool, plan, country_code).await {
            Ok(r) => r,
            Err(_) => ResolvedPricing {
                amount: plan.price,
                discounted_amount: plan.total_price.unwrap_or(plan.price),
                currency: repository::current_currency(pool).await,
                decimal_places: 2,
                country_code: None,
                regional: false,
            },
        };
        let lims = plan_limitations_json(pool, plan.id).await;
        out.push(plan_to_resource(plan, &resolved, lims));
    }
    Ok(Value::Array(out))
}

async fn is_coupon_usage_available(
    pool: &MySqlPool,
    coupon: &CouponRow,
    user_id: Option<i64>,
) -> Result<bool, ApiError> {
    let redeemed_count = repository::count_coupon_redeems(pool, coupon.id).await?;
    let pending_count = repository::count_coupon_pending_reservations(pool, coupon.id).await?;

    if let Some(max_red) = coupon.max_redemptions {
        if redeemed_count + pending_count >= max_red {
            return Ok(false);
        }
    }
    if let (Some(uid), Some(per_user)) = (user_id, coupon.per_user_limit) {
        let user_redeemed = repository::count_user_coupon_redeems(pool, coupon.id, uid).await?;
        let user_pending =
            repository::count_user_coupon_pending_reservations(pool, coupon.id, uid).await?;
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
) -> Result<(f64, Vec<Value>), PaymentError> {
    let taxes = repository::fetch_active_taxes(pool)
        .await
        .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?;

    if is_regional_non_primary
        && taxes
            .iter()
            .any(|t| t.tax_type.eq_ignore_ascii_case("fixed"))
    {
        return Err(PaymentError::JsonStatus(
            422,
            "Fixed taxes are not configured for this regional currency.".to_string(),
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

async fn compute_subscription_pricing(
    pool: &MySqlPool,
    country_code: Option<&str>,
    plan: &PlanRow,
    coupon_code: Option<&str>,
    coupon_id: Option<i64>,
    user_id: Option<i64>,
) -> Result<Value, PaymentError> {
    let resolved = resolve_plan_pricing(pool, plan, country_code).await?;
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
    let coupon_opt = if let Some(code) = code_trimmed {
        repository::find_active_coupon_for_plan_by_code(pool, plan.id, code)
            .await
            .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?
    } else if let Some(cid) = coupon_id {
        repository::find_active_coupon_for_plan_by_id(pool, plan.id, cid)
            .await
            .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?
    } else {
        None
    };

    if let Some(coupon) = coupon_opt {
        let primary_currency = repository::current_currency(pool).await;
        if coupon.discount_type.eq_ignore_ascii_case("fixed")
            && resolved.regional
            && resolved.currency != primary_currency
        {
            return Err(PaymentError::JsonStatus(
                422,
                "Fixed-amount coupons are not configured for this regional currency.".to_string(),
            ));
        }
        let available = is_coupon_usage_available(pool, &coupon, user_id)
            .await
            .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?;
        if !available {
            return Err(PaymentError::JsonStatus(
                422,
                "This coupon has reached its redemption limit.".to_string(),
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
        return Err(PaymentError::JsonStatus(
            422,
            "The provided coupon code is invalid or has expired.".to_string(),
        ));
    }

    let subtotal = (base_price - coupon_discount_amount).max(0.0);
    let subtotal = round_dp(subtotal, dp);
    let primary_currency = repository::current_currency(pool).await;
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

pub(crate) async fn calculate_subscription_price(
    pool: &MySqlPool,
    country_code: Option<&str>,
    user_id: Option<i64>,
    req: CalculateSubscriptionPriceReq,
) -> Result<Value, PaymentError> {
    let plan = match find_plan_by_identifier(pool, &req.plan_id).await {
        Ok(Some(p)) if p.status == 1 => p,
        Ok(_) => {
            return Err(PaymentError::JsonStatus(
                404,
                "Selected plan is invalid or inactive.".to_string(),
            ));
        }
        Err(_) => return Err(PaymentError::JsonStatus(503, "Database error".to_string())),
    };

    compute_subscription_pricing(
        pool,
        country_code,
        &plan,
        req.coupon_code.as_deref(),
        req.coupon_id,
        user_id,
    )
    .await
}

pub(crate) async fn validate_coupon(
    pool: &MySqlPool,
    user_id: Option<i64>,
    req: ValidateCouponReq,
) -> Result<Value, PaymentError> {
    let code = req.coupon_code.trim();
    if code.is_empty() {
        return Err(PaymentError::JsonStatus(
            422,
            "coupon_code is required.".to_string(),
        ));
    }

    let coupon = repository::find_active_coupon_by_code(pool, code)
        .await
        .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?;

    let Some(coupon) = coupon else {
        return Err(PaymentError::JsonStatus(
            404,
            "Invalid or expired coupon code.".to_string(),
        ));
    };

    match is_coupon_usage_available(pool, &coupon, user_id).await {
        Ok(true) => {}
        Ok(false) => {
            return Err(PaymentError::JsonStatus(
                422,
                "This coupon has reached its redemption limit.".to_string(),
            ));
        }
        Err(_) => return Err(PaymentError::JsonStatus(503, "Database error".to_string())),
    }

    if let Some(ref plan_val) = req.plan_id {
        if !plan_val.is_null() {
            let plan = find_plan_by_identifier(pool, plan_val).await.ok().flatten();
            let mapped = if let Some(p) = plan {
                repository::count_coupon_plan_mapping(pool, coupon.id, p.id).await
            } else {
                0
            };
            if mapped == 0 {
                return Err(PaymentError::JsonStatus(
                    422,
                    "This coupon is not applicable to the selected subscription plan.".to_string(),
                ));
            }
        }
    }

    Ok(json!({
        "id": coupon.id,
        "coupon_code": coupon.code,
        "discount": coupon.discount,
        "discount_type": coupon.discount_type,
        "expire_date": coupon.expire_date,
    }))
}

async fn compute_ppv_pricing(
    pool: &MySqlPool,
    content: &PpvContentRow,
    content_type: &str,
) -> Result<Value, PaymentError> {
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
    let currency = repository::current_currency(pool).await;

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

pub(crate) async fn calculate_pay_per_view_price(
    pool: &MySqlPool,
    req: CalculatePpvPriceReq,
) -> Result<Value, PaymentError> {
    let content = match resolve_ppv_content(pool, &req.content_type, req.movie_id).await {
        Ok(Some(c)) => c,
        Ok(None) => {
            return Err(PaymentError::JsonStatus(
                404,
                "Content not found.".to_string(),
            ))
        }
        Err(_) => return Err(PaymentError::JsonStatus(503, "Database error".to_string())),
    };
    compute_ppv_pricing(pool, &content, &req.content_type).await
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

pub(crate) async fn get_user_subscription(
    pool: &MySqlPool,
    user: &AuthUser,
) -> Result<(String, Value), PaymentError> {
    let sub = repository::fetch_latest_active_subscription(pool, user.id).await?;
    let Some(sub) = sub else {
        return Ok((
            "No active subscription found.".to_string(),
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

    Ok((
        "Active subscription retrieved successfully.".to_string(),
        json!({
            "has_active_subscription": true,
            "days_left": days_left,
            "is_expired": is_expired,
            "subscription": format_subscription_row(&sub),
        }),
    ))
}

pub(crate) async fn get_billing_history(
    pool: &MySqlPool,
    user: &AuthUser,
) -> Result<Value, PaymentError> {
    let subs = repository::fetch_billing_subscriptions(pool, user.id).await?;
    let ppv = repository::fetch_billing_ppvs(pool, user.id).await?;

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

    Ok(json!({
        "subscriptions": sub_json,
        "pay_per_view": ppv_json,
    }))
}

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

    let plan = repository::find_plan_by_store_product(pool, product_id, base_id)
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
        repository::update_subscription_start_date(pool, sub_id, purchase_date.naive_utc()).await;
    }
    if let Some(exp) = expires_at {
        repository::update_subscription_end_date(pool, sub_id, exp.naive_utc()).await;
    }

    let sub = repository::fetch_subscription_row_by_id(pool, sub_id)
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
    let active = repository::deactivate_revenuecat_subscriptions(pool, user_id).await?;
    Ok(json!({
        "has_active_subscription": active.is_some(),
        "subscription": active.as_ref().map(format_subscription_row),
    }))
}

pub(crate) async fn sync_in_app_purchase_subscription(
    pool: &MySqlPool,
    user: &AuthUser,
) -> Result<Value, PaymentError> {
    sync_revenuecat_subscription(pool, user.id as i64)
        .await
        .map_err(|_| {
            PaymentError::JsonStatus(
                502,
                "Unable to verify the current store subscription.".to_string(),
            )
        })
}

pub(crate) async fn cancel_subscription(
    pool: &MySqlPool,
    user: &AuthUser,
) -> Result<(), PaymentError> {
    let mut tx = pool
        .begin()
        .await
        .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?;

    let Some(sub_id) = repository::lock_active_subscription_for_cancel_tx(&mut tx, user.id).await
    else {
        return Err(PaymentError::JsonStatus(
            404,
            "No active subscription found to cancel.".to_string(),
        ));
    };

    repository::deactivate_subscription_and_user_tx(&mut tx, sub_id, user.id)
        .await
        .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?;

    tx.commit()
        .await
        .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?;

    Ok(())
}

async fn reserve_coupon_for_checkout(
    pool: &MySqlPool,
    coupon_id: i64,
    user_id: i64,
) -> Result<String, String> {
    let mut tx = pool.begin().await.map_err(|e| e.to_string())?;
    let coupon = repository::lock_coupon_for_reservation_tx(&mut tx, coupon_id)
        .await
        .map_err(|e| e.to_string())?;

    let Some(coupon) = coupon else {
        return Err(
            "This coupon is no longer available or has reached its usage limit.".to_string(),
        );
    };

    let redeemed_count = repository::count_coupon_redeems_tx(&mut tx, coupon.id)
        .await
        .map_err(|e| e.to_string())?;
    let pending_count = repository::count_coupon_pending_reservations_tx(&mut tx, coupon.id)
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
        let user_red = repository::count_user_coupon_redeems_tx(&mut tx, coupon.id, user_id)
            .await
            .map_err(|e| e.to_string())?;
        let user_pend =
            repository::count_user_coupon_pending_reservations_tx(&mut tx, coupon.id, user_id)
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
    repository::insert_coupon_reservation_tx(&mut tx, &token, coupon.id, user_id, expires_at)
        .await
        .map_err(|e| e.to_string())?;

    tx.commit().await.map_err(|e| e.to_string())?;
    Ok(token)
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
        let res = repository::lock_coupon_reservation_tx(tx, tok)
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

    let coupon = repository::lock_coupon_code_discount_tx(tx, coupon_id)
        .await
        .map_err(|e| e.to_string())?;

    let Some((cid, code, discount)) = coupon else {
        return Err("The coupon associated with this payment no longer exists.".to_string());
    };

    repository::insert_coupon_redeem_tx(tx, &code, discount, user_id, cid, subscription_id)
        .await
        .map_err(|e| e.to_string())?;

    if let Some(rid) = reservation_id {
        repository::mark_coupon_reservation_redeemed_tx(tx, subscription_id, rid)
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

#[allow(clippy::too_many_arguments)]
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

    repository::activate_user_subscription_tx(
        tx,
        user_id,
        plan,
        start_date,
        end_date,
        amount,
        payment_type,
        transaction_id,
        promotion_id,
        currency,
        &snapshot,
    )
    .await
    .map_err(|e| e.to_string())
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

    repository::activate_ppv_tx(
        tx,
        user_id,
        content,
        content_type,
        amount,
        payment_type,
        transaction_id,
        view_expiry,
        access_duration,
    )
    .await
    .map_err(|e| e.to_string())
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
    repository::insert_ignore_verified_payment(
        pool,
        gateway,
        provider_reference,
        user_id,
        purchase_type,
        purchase_id,
        amount_minor,
        &upper_currency,
    )
    .await
    .map_err(|e| e.to_string())?;

    let mut tx = pool.begin().await.map_err(|e| e.to_string())?;
    let receipt = repository::lock_verified_payment_tx(&mut tx, gateway, provider_reference)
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
        let plan = repository::find_active_plan_tx(&mut tx, purchase_id)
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

    repository::mark_verified_payment_fulfilled_tx(
        &mut tx,
        fulfillment_type,
        fulfillment_id,
        receipt.id,
    )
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
    repository::lock_user_for_update_tx(&mut tx, user_id).await?;

    if let Some(sub) = repository::find_active_trial_tx(&mut tx, user_id, plan.id).await? {
        tx.commit().await?;
        return Ok(Some(sub));
    }

    let prior_count = repository::count_user_prior_subscriptions_tx(&mut tx, user_id).await?;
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

    let sub = repository::insert_trial_subscription_tx(
        &mut tx, plan, user_id, start, end, trial_days, &snapshot,
    )
    .await?;

    tx.commit().await?;
    Ok(Some(sub))
}

pub(crate) async fn process_subscription_payment(
    pool: &MySqlPool,
    country_code: Option<&str>,
    user: &AuthUser,
    req: ProcessSubscriptionPaymentReq,
) -> Result<(String, Value), PaymentError> {
    let user_id = user.id as i64;
    let plan = match find_plan_by_identifier(pool, &req.plan_id).await {
        Ok(Some(p)) if p.status == 1 => p,
        Ok(_) => {
            return Err(PaymentError::JsonStatus(
                404,
                "Invalid or inactive plan.".to_string(),
            ));
        }
        Err(_) => return Err(PaymentError::JsonStatus(503, "Database error".to_string())),
    };

    if plan.trial_days.unwrap_or(0) > 0 {
        return match start_eligible_trial(pool, user_id, &plan).await? {
            Some(trial) => Ok((
                "Free trial activated successfully.".to_string(),
                json!({
                    "success": true,
                    "is_trial": true,
                    "trial_days": plan.trial_days.unwrap_or(0),
                    "subscription": format_subscription_row(&trial),
                }),
            )),
            None => Err(PaymentError::JsonStatus(
                409,
                "This free trial is available only to accounts with no prior subscription."
                    .to_string(),
            )),
        };
    }

    let calc_data = match compute_subscription_pricing(
        pool,
        country_code,
        &plan,
        req.coupon_code.as_deref(),
        req.coupon_id,
        Some(user_id),
    )
    .await
    {
        Ok(d) => d,
        Err(PaymentError::JsonStatus(_, msg)) => {
            return Err(PaymentError::JsonStatus(400, msg));
        }
        Err(e) => return Err(e),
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
        match reserve_coupon_for_checkout(pool, pid, user_id).await {
            Ok(tok) => reservation_token = Some(tok),
            Err(msg) => return Err(PaymentError::JsonStatus(409, msg)),
        }
    }

    if payment_method == "free" && final_price > 0.0 {
        release_coupon_reservation(pool, reservation_token.as_deref()).await;
        return Err(PaymentError::JsonStatus(
            422,
            "This plan is not eligible for free checkout.".to_string(),
        ));
    }

    if final_price <= 0.0 {
        let free_ref = format!("FREE-{}", Uuid::new_v4().to_string().to_uppercase());
        let mut tx = match pool.begin().await {
            Ok(tx) => tx,
            Err(_) => {
                release_coupon_reservation(pool, reservation_token.as_deref()).await;
                return Err(PaymentError::JsonStatus(503, "Database error".to_string()));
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
                release_coupon_reservation(pool, reservation_token.as_deref()).await;
                return Err(PaymentError::JsonStatus(500, e));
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
                return Err(PaymentError::JsonStatus(409, e));
            }
        }
        let sub = repository::fetch_subscription_row_tx(&mut tx, sub_id).await;
        let _ = tx.commit().await;

        return Ok((
            "Subscription activated successfully.".to_string(),
            json!({
                "success": true,
                "is_free": true,
                "subscription": sub.as_ref().map(format_subscription_row),
            }),
        ));
    }

    let frontend_url = std::env::var("FRONTEND_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_else(|_| "http://localhost:3000".to_string());
    let frontend_url = frontend_url.trim_end_matches('/');
    let amount_minor = to_minor_units(final_price, &currency, &payment_method);

    match create_gateway_checkout_session(
        pool,
        &payment_method,
        "subscription",
        plan.id,
        &plan.name,
        None,
        amount_minor,
        &currency,
        user,
        promotion_id,
        frontend_url,
        reservation_token.as_deref(),
    )
    .await
    {
        Ok((msg, data)) => Ok((msg, data)),
        Err((status, msg)) => {
            release_coupon_reservation(pool, reservation_token.as_deref()).await;
            Err(PaymentError::JsonStatus(status, msg))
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
) -> Result<(String, Value), (u16, String)> {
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
                return Err((503, "Stripe is not configured.".to_string()));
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
                .map_err(|_| (502, "Unable to reach Stripe.".to_string()))?;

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
                return Err((502, "Failed to create Stripe checkout session.".to_string()));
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
                return Err((503, "Razorpay is not configured.".to_string()));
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
                .map_err(|_| (502, "Unable to reach Razorpay.".to_string()))?;

            let body: Value = resp.json().await.unwrap_or(Value::Null);
            let order_id = body
                .get("id")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .to_string();
            if order_id.is_empty() {
                return Err((502, "Failed to create Razorpay order.".to_string()));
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
                return Err((503, "Paystack is not configured.".to_string()));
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
                .map_err(|_| (502, "Unable to reach Paystack.".to_string()))?;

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
                return Err((502, "Failed to initialize Paystack transaction.".to_string()));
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
            400,
            "PayPal direct approval redirect requires standard client-side PayPal SDK order ID integration."
                .to_string(),
        )),
        other => Err((
            400,
            format!("Payment method [{other}] is not supported for web checkout."),
        )),
    }
}

async fn fetch_subscription_by_id(pool: &MySqlPool, id: i64) -> Value {
    let sub = repository::fetch_subscription_row_by_id(pool, id)
        .await
        .ok()
        .flatten();
    sub.as_ref()
        .map(format_subscription_row)
        .unwrap_or(Value::Null)
}

async fn fetch_ppv_by_id(pool: &MySqlPool, id: i64) -> Value {
    match repository::fetch_ppv_row_by_id(pool, id).await {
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

pub(crate) async fn verify_subscription_payment(
    pool: &MySqlPool,
    user: &AuthUser,
    req: VerifyGatewayPaymentReq,
) -> Result<Value, PaymentError> {
    let gateway = req.gateway.trim().to_ascii_lowercase();
    let user_id = user.id as i64;
    let client = Client::new();

    match gateway.as_str() {
        "stripe" => {
            let Some(session_id) = req.session_id.as_deref().filter(|s| !s.is_empty()) else {
                return Err(PaymentError::JsonStatus(
                    422,
                    "session_id is required.".to_string(),
                ));
            };
            let secret = get_setting(pool, "stripe_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let resp = client
                .get(format!(
                    "https://api.stripe.com/v1/checkout/sessions/{session_id}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
                .map_err(|_| {
                    PaymentError::JsonStatus(502, "Unable to verify with Stripe.".to_string())
                })?;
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
                return Err(PaymentError::JsonStatus(
                    400,
                    "Stripe payment is incomplete or does not match this account.".to_string(),
                ));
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

            let sub_id = fulfill_verified_payment(
                pool,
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
            .map_err(|e| PaymentError::JsonStatus(400, e))?;

            let sub = fetch_subscription_by_id(pool, sub_id).await;
            Ok(json!({ "subscription": sub }))
        }
        "razorpay" => {
            let (Some(order_id), Some(payment_id), Some(signature)) = (
                req.order_id.as_deref(),
                req.payment_id.as_deref(),
                req.signature.as_deref(),
            ) else {
                return Err(PaymentError::JsonStatus(
                    422,
                    "order_id, payment_id, and signature are required.".to_string(),
                ));
            };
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
            if !verify_hmac_sha256_hex(&secret, &format!("{order_id}|{payment_id}"), signature) {
                return Err(PaymentError::JsonStatus(
                    400,
                    "Invalid Razorpay signature.".to_string(),
                ));
            }
            let order: Value = client
                .get(format!("https://api.razorpay.com/v1/orders/{order_id}"))
                .basic_auth(&key_id, Some(&secret))
                .send()
                .await
                .map_err(|_| {
                    PaymentError::JsonStatus(502, "Unable to fetch Razorpay order.".to_string())
                })?
                .json()
                .await
                .unwrap_or(Value::Null);
            let notes = order.get("notes").unwrap_or(&Value::Null);
            if notes.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string()) {
                return Err(PaymentError::JsonStatus(
                    403,
                    "Razorpay order does not belong to this account.".to_string(),
                ));
            }
            let payment: Value = client
                .get(format!("https://api.razorpay.com/v1/payments/{payment_id}"))
                .basic_auth(&key_id, Some(&secret))
                .send()
                .await
                .map_err(|_| {
                    PaymentError::JsonStatus(502, "Unable to fetch Razorpay payment.".to_string())
                })?
                .json()
                .await
                .unwrap_or(Value::Null);
            if payment.get("status").and_then(|v| v.as_str()) != Some("captured") {
                return Err(PaymentError::JsonStatus(
                    400,
                    "Razorpay payment is not captured for this order.".to_string(),
                ));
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

            let sub_id = fulfill_verified_payment(
                pool,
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
            .map_err(|e| PaymentError::JsonStatus(400, e))?;

            let sub = fetch_subscription_by_id(pool, sub_id).await;
            Ok(json!({ "subscription": sub }))
        }
        "paystack" => {
            let Some(reference) = req.reference.as_deref().filter(|s| !s.is_empty()) else {
                return Err(PaymentError::JsonStatus(
                    422,
                    "reference is required.".to_string(),
                ));
            };
            let secret = get_setting(pool, "paystack_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let body: Value = client
                .get(format!(
                    "https://api.paystack.co/transaction/verify/{reference}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
                .map_err(|_| {
                    PaymentError::JsonStatus(502, "Unable to verify with Paystack.".to_string())
                })?
                .json()
                .await
                .unwrap_or(Value::Null);
            let data = body.get("data").unwrap_or(&Value::Null);
            let meta = data.get("metadata").unwrap_or(&Value::Null);
            if !body
                .get("status")
                .and_then(|v| v.as_bool())
                .unwrap_or(false)
                || data.get("status").and_then(|v| v.as_str()) != Some("success")
                || meta.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string())
            {
                return Err(PaymentError::JsonStatus(
                    400,
                    "Paystack payment could not be verified.".to_string(),
                ));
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

            let sub_id = fulfill_verified_payment(
                pool,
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
            .map_err(|e| PaymentError::JsonStatus(400, e))?;

            let sub = fetch_subscription_by_id(pool, sub_id).await;
            Ok(json!({ "subscription": sub }))
        }
        _ => Err(PaymentError::JsonStatus(
            400,
            "Unsupported payment gateway.".to_string(),
        )),
    }
}

pub(crate) async fn create_mobile_payment_intent(
    pool: &MySqlPool,
    country_code: Option<&str>,
    user: &AuthUser,
    req: CreateMobileIntentReq,
) -> Result<(String, Value), PaymentError> {
    let user_id = user.id as i64;

    let (purchase_id, promotion_id, pricing_data) = if req.purchase_type == "subscription" {
        let pid = req.plan_id.unwrap_or(0);
        let plan = match find_plan_by_identifier(pool, &json!(pid)).await {
            Ok(Some(p)) if p.status == 1 => p,
            _ => {
                return Err(PaymentError::JsonStatus(
                    404,
                    "Selected plan is invalid or inactive.".to_string(),
                ));
            }
        };
        if plan.trial_days.unwrap_or(0) > 0 {
            return match start_eligible_trial(pool, user_id, &plan).await? {
                Some(trial) => Ok((
                    "Free trial activated successfully.".to_string(),
                    json!({
                        "purchase_type": "subscription",
                        "is_trial": true,
                        "trial_days": plan.trial_days.unwrap_or(0),
                        "subscription": format_subscription_row(&trial),
                    }),
                )),
                None => Err(PaymentError::JsonStatus(
                    409,
                    "This free trial is available only to accounts with no prior subscription."
                        .to_string(),
                )),
            };
        }
        let pricing = compute_subscription_pricing(
            pool,
            country_code,
            &plan,
            req.coupon_code.as_deref(),
            req.coupon_id,
            Some(user_id),
        )
        .await?;
        let promo = pricing
            .get("coupon")
            .and_then(|c| c.get("id"))
            .and_then(|v| v.as_i64());
        (plan.id, promo, pricing)
    } else {
        let mid = req.movie_id.unwrap_or(0);
        let ctype = req.content_type.as_deref().unwrap_or("");
        let content = match resolve_ppv_content(pool, ctype, mid).await {
            Ok(Some(c)) => c,
            _ => {
                return Err(PaymentError::JsonStatus(
                    422,
                    "Content not found.".to_string(),
                ))
            }
        };
        let pricing = compute_ppv_pricing(pool, &content, ctype).await?;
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
        return Err(PaymentError::JsonStatus(
            422,
            "A payment intent is not required for a zero-cost purchase.".to_string(),
        ));
    }

    let mut reservation_token: Option<String> = None;
    if let Some(pid) = promotion_id {
        match reserve_coupon_for_checkout(pool, pid, user_id).await {
            Ok(tok) => reservation_token = Some(tok),
            Err(msg) => return Err(PaymentError::JsonStatus(409, msg)),
        }
    }

    let secret = get_setting(pool, "stripe_secretkey")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();
    let pub_key = get_setting(pool, "stripe_publickey")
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
            release_coupon_reservation(pool, reservation_token.as_deref()).await;
            return Err(PaymentError::JsonStatus(
                502,
                "Unable to start payment. Please try again.".to_string(),
            ));
        }
    };

    let intent: Value = resp.json().await.unwrap_or(Value::Null);
    let intent_id = intent.get("id").and_then(|v| v.as_str()).unwrap_or("");
    let client_secret = intent
        .get("client_secret")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    if intent_id.is_empty() || client_secret.is_empty() {
        release_coupon_reservation(pool, reservation_token.as_deref()).await;
        return Err(PaymentError::JsonStatus(
            502,
            "Unable to start payment. Please try again.".to_string(),
        ));
    }

    bind_coupon_reservation(pool, reservation_token.as_deref(), "stripe", intent_id).await;
    let _ = repository::insert_ignore_verified_payment(
        pool,
        "stripe",
        intent_id,
        user_id,
        &req.purchase_type,
        purchase_id,
        amount_minor,
        &currency,
    )
    .await;

    Ok((
        "Payment intent created.".to_string(),
        json!({
            "payment_intent_id": intent_id,
            "client_secret": client_secret,
            "publishable_key": pub_key,
            "amount": amount_minor,
            "currency": currency,
        }),
    ))
}

pub(crate) async fn verify_mobile_payment_intent(
    pool: &MySqlPool,
    user: &AuthUser,
    req: VerifyMobileIntentReq,
) -> Result<Value, PaymentError> {
    let user_id = user.id as i64;
    let secret = get_setting(pool, "stripe_secretkey")
        .await
        .ok()
        .flatten()
        .unwrap_or_default();

    let resp = Client::new()
        .get(format!(
            "https://api.stripe.com/v1/payment_intents/{}",
            req.payment_intent_id
        ))
        .bearer_auth(&secret)
        .send()
        .await
        .map_err(|_| {
            PaymentError::JsonStatus(
                400,
                "Payment verification failed. Please contact support if you were charged."
                    .to_string(),
            )
        })?;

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

    let Some(receipt) =
        repository::find_stripe_verified_payment_for_user(pool, intent_id, user_id).await
    else {
        return Err(PaymentError::JsonStatus(
            422,
            "Payment is incomplete or does not match this account and purchase.".to_string(),
        ));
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
        return Err(PaymentError::JsonStatus(
            422,
            "Payment is incomplete or does not match this account and purchase.".to_string(),
        ));
    }

    let promotion_id = meta
        .get("promotion_id")
        .and_then(|v| v.as_str())
        .and_then(|s| s.parse::<i64>().ok());
    let content_type = meta.get("content_type").and_then(|v| v.as_str());
    let reservation = meta.get("coupon_reservation").and_then(|v| v.as_str());

    let fid = fulfill_verified_payment(
        pool,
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
    .map_err(|_| {
        PaymentError::JsonStatus(
            400,
            "Payment verification failed. Please contact support if you were charged.".to_string(),
        )
    })?;

    let data = if receipt.purchase_type == "subscription" {
        json!({
            "purchase_type": "subscription",
            "subscription": fetch_subscription_by_id(pool, fid).await,
        })
    } else {
        json!({
            "purchase_type": "pay_per_view",
            "ppv": fetch_ppv_by_id(pool, fid).await,
        })
    };
    Ok(data)
}

pub(crate) async fn process_pay_per_view_payment(
    pool: &MySqlPool,
    user: &AuthUser,
    req: ProcessPpvPaymentReq,
) -> Result<(String, Value), PaymentError> {
    let user_id = user.id as i64;
    let content = match resolve_ppv_content(pool, &req.content_type, req.movie_id).await {
        Ok(Some(c)) => c,
        Ok(None) => {
            return Err(PaymentError::JsonStatus(
                404,
                "Content not found.".to_string(),
            ))
        }
        Err(_) => return Err(PaymentError::JsonStatus(503, "Database error".to_string())),
    };

    let price_data = compute_ppv_pricing(pool, &content, &req.content_type).await?;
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
        return Err(PaymentError::JsonStatus(
            422,
            "This content is not eligible for free checkout.".to_string(),
        ));
    }

    if final_price <= 0.0 {
        let free_ref = format!("FREE-{}", Uuid::new_v4().to_string().to_uppercase());
        let mut tx = pool
            .begin()
            .await
            .map_err(|_| PaymentError::JsonStatus(503, "Database error".to_string()))?;
        let ppv_id = activate_ppv_tx(
            &mut tx,
            user_id,
            &content,
            &req.content_type,
            0.0,
            "free",
            &free_ref,
        )
        .await
        .map_err(|e| PaymentError::JsonStatus(500, e))?;
        let _ = tx.commit().await;
        return Ok((
            "Content rented successfully.".to_string(),
            json!({
                "success": true,
                "ppv": fetch_ppv_by_id(pool, ppv_id).await,
            }),
        ));
    }

    let frontend_url = std::env::var("FRONTEND_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_else(|_| "http://localhost:3000".to_string());
    let frontend_url = frontend_url.trim_end_matches('/');
    let amount_minor = to_minor_units(final_price, &currency, &payment_method);

    create_gateway_checkout_session(
        pool,
        &payment_method,
        "pay_per_view",
        content.id,
        &content.name,
        Some(&req.content_type),
        amount_minor,
        &currency,
        user,
        None,
        frontend_url,
        None,
    )
    .await
    .map_err(|(status, msg)| PaymentError::JsonStatus(status, msg))
}

pub(crate) async fn verify_pay_per_view_payment(
    pool: &MySqlPool,
    user: &AuthUser,
    req: VerifyGatewayPaymentReq,
) -> Result<Value, PaymentError> {
    let user_id = user.id as i64;
    let gateway = req.gateway.trim().to_ascii_lowercase();
    let client = Client::new();

    match gateway.as_str() {
        "stripe" => {
            let Some(session_id) = req.session_id.as_deref().filter(|s| !s.is_empty()) else {
                return Err(PaymentError::JsonStatus(
                    422,
                    "session_id is required.".to_string(),
                ));
            };
            let secret = get_setting(pool, "stripe_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let session: Value = client
                .get(format!(
                    "https://api.stripe.com/v1/checkout/sessions/{session_id}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
                .map_err(|_| {
                    PaymentError::JsonStatus(502, "Unable to verify with Stripe.".to_string())
                })?
                .json()
                .await
                .unwrap_or(Value::Null);
            let meta = session.get("metadata").unwrap_or(&Value::Null);
            if session.get("payment_status").and_then(|v| v.as_str()) != Some("paid")
                || meta.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string())
            {
                return Err(PaymentError::JsonStatus(
                    400,
                    "Stripe payment is incomplete or does not match this account.".to_string(),
                ));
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

            let ppv_id = fulfill_verified_payment(
                pool,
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
            .map_err(|e| PaymentError::JsonStatus(400, e))?;

            Ok(json!({ "ppv": fetch_ppv_by_id(pool, ppv_id).await }))
        }
        "razorpay" => {
            let (Some(order_id), Some(payment_id), Some(signature)) = (
                req.order_id.as_deref(),
                req.payment_id.as_deref(),
                req.signature.as_deref(),
            ) else {
                return Err(PaymentError::JsonStatus(
                    422,
                    "order_id, payment_id, and signature are required.".to_string(),
                ));
            };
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
            if !verify_hmac_sha256_hex(&secret, &format!("{order_id}|{payment_id}"), signature) {
                return Err(PaymentError::JsonStatus(
                    400,
                    "Invalid Razorpay signature.".to_string(),
                ));
            }
            let order: Value = client
                .get(format!("https://api.razorpay.com/v1/orders/{order_id}"))
                .basic_auth(&key_id, Some(&secret))
                .send()
                .await
                .map_err(|_| {
                    PaymentError::JsonStatus(502, "Unable to fetch Razorpay order.".to_string())
                })?
                .json()
                .await
                .unwrap_or(Value::Null);
            let notes = order.get("notes").unwrap_or(&Value::Null);
            if notes.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string()) {
                return Err(PaymentError::JsonStatus(
                    403,
                    "Razorpay order does not belong to this account.".to_string(),
                ));
            }
            let payment: Value = client
                .get(format!("https://api.razorpay.com/v1/payments/{payment_id}"))
                .basic_auth(&key_id, Some(&secret))
                .send()
                .await
                .map_err(|_| {
                    PaymentError::JsonStatus(502, "Unable to fetch Razorpay payment.".to_string())
                })?
                .json()
                .await
                .unwrap_or(Value::Null);
            if payment.get("status").and_then(|v| v.as_str()) != Some("captured") {
                return Err(PaymentError::JsonStatus(
                    400,
                    "Razorpay payment is not captured.".to_string(),
                ));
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

            let ppv_id = fulfill_verified_payment(
                pool,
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
            .map_err(|e| PaymentError::JsonStatus(400, e))?;

            Ok(json!({ "ppv": fetch_ppv_by_id(pool, ppv_id).await }))
        }
        "paystack" => {
            let Some(reference) = req.reference.as_deref().filter(|s| !s.is_empty()) else {
                return Err(PaymentError::JsonStatus(
                    422,
                    "reference is required.".to_string(),
                ));
            };
            let secret = get_setting(pool, "paystack_secretkey")
                .await
                .ok()
                .flatten()
                .unwrap_or_default();
            let body: Value = client
                .get(format!(
                    "https://api.paystack.co/transaction/verify/{reference}"
                ))
                .bearer_auth(&secret)
                .send()
                .await
                .map_err(|_| {
                    PaymentError::JsonStatus(502, "Unable to verify with Paystack.".to_string())
                })?
                .json()
                .await
                .unwrap_or(Value::Null);
            let data = body.get("data").unwrap_or(&Value::Null);
            let meta = data.get("metadata").unwrap_or(&Value::Null);
            if !body
                .get("status")
                .and_then(|v| v.as_bool())
                .unwrap_or(false)
                || data.get("status").and_then(|v| v.as_str()) != Some("success")
                || meta.get("user_id").and_then(|v| v.as_str()) != Some(&user_id.to_string())
            {
                return Err(PaymentError::JsonStatus(
                    400,
                    "Paystack payment could not be verified.".to_string(),
                ));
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

            let ppv_id = fulfill_verified_payment(
                pool,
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
            .map_err(|e| PaymentError::JsonStatus(400, e))?;

            Ok(json!({ "ppv": fetch_ppv_by_id(pool, ppv_id).await }))
        }
        _ => Err(PaymentError::JsonStatus(
            400,
            "Unsupported payment gateway.".to_string(),
        )),
    }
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

pub(crate) async fn pay_per_view_list_v2_v3(
    pool: &MySqlPool,
    query: PpvListQuery,
) -> Result<Value, PaymentError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let movies =
        repository::list_ppv_entertainments_all(pool, query.is_restricted, per_page, offset)
            .await?;
    let videos = repository::list_ppv_videos(pool, query.is_restricted, per_page, offset).await?;
    let episodes =
        repository::list_ppv_episodes(pool, query.is_restricted, per_page, offset).await?;

    Ok(json!({
        "movies": movies.into_iter().map(map_ppv_entertainment).collect::<Vec<_>>(),
        "videos": videos.into_iter().map(map_ppv_video).collect::<Vec<_>>(),
        "episodes": episodes.into_iter().map(map_ppv_episode).collect::<Vec<_>>(),
    }))
}

pub(crate) async fn ppv_movies_list(
    pool: &MySqlPool,
    query: PpvListQuery,
) -> Result<Value, PaymentError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let movies =
        repository::list_ppv_movies_only(pool, query.is_restricted, per_page, offset).await?;
    Ok(Value::Array(
        movies.into_iter().map(map_ppv_entertainment).collect(),
    ))
}

pub(crate) async fn ppv_videos_list(
    pool: &MySqlPool,
    query: PpvListQuery,
) -> Result<Value, PaymentError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let videos = repository::list_ppv_videos(pool, query.is_restricted, per_page, offset).await?;
    Ok(Value::Array(
        videos.into_iter().map(map_ppv_video).collect(),
    ))
}

pub(crate) async fn ppv_episodes_list(
    pool: &MySqlPool,
    query: PpvListQuery,
) -> Result<Value, PaymentError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let episodes =
        repository::list_ppv_episodes(pool, query.is_restricted, per_page, offset).await?;
    Ok(Value::Array(
        episodes.into_iter().map(map_ppv_episode).collect(),
    ))
}

pub(crate) async fn unlocked_content_for_user(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Value, PaymentError> {
    let movies = repository::list_unlocked_entertainments(pool, user_id, "movie").await?;
    let tvshows = repository::list_unlocked_entertainments(pool, user_id, "tvshow").await?;
    let videos = repository::list_unlocked_videos(pool, user_id).await?;
    let episodes = repository::list_unlocked_episodes(pool, user_id).await?;

    Ok(json!({
        "movies": movies.into_iter().map(map_ppv_entertainment).collect::<Vec<_>>(),
        "tvshows": tvshows.into_iter().map(map_ppv_entertainment).collect::<Vec<_>>(),
        "videos": videos.into_iter().map(map_ppv_video).collect::<Vec<_>>(),
        "episodes": episodes.into_iter().map(map_ppv_episode).collect::<Vec<_>>(),
    }))
}

pub(crate) async fn set_start_date(
    pool: &MySqlPool,
    user: &AuthUser,
    req: SetStartDateReq,
) -> Result<Value, PaymentError> {
    repository::set_ppv_first_play_date(
        pool,
        user.id,
        req.entertainment_id,
        &req.entertainment_type,
    )
    .await?;
    Ok(json!({ "success": true }))
}

pub(crate) async fn transaction_history(
    pool: &MySqlPool,
    user: &AuthUser,
    query: TransactionHistoryQuery,
) -> Result<Value, PaymentError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let total = repository::count_user_ppv_history(pool, user.id).await?;
    let rows = repository::list_user_ppv_history(pool, user.id, per_page, offset).await?;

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

    Ok(json!({
        "status": true,
        "message": Value::Null,
        "data": items,
        "pagination": {
            "total": total,
            "per_page": per_page,
            "current_page": page,
            "last_page": last_page,
        }
    }))
}

pub(crate) async fn check_episode_purchase(
    pool: &MySqlPool,
    user: Option<&AuthUser>,
    query: EpisodePurchaseQuery,
) -> Value {
    let Some(user) = user else {
        return json!({
            "status": false,
            "message": "User not authenticated",
            "is_purchased": false,
        });
    };

    let Some(access) = repository::get_episode_access(pool, query.episode_id).await else {
        return json!({
            "status": false,
            "message": "Episode not found",
            "is_purchased": false,
        });
    };

    if access.as_deref() != Some("pay-per-view") {
        return json!({
            "status": true,
            "message": "Episode is not pay-per-view",
            "is_purchased": true,
        });
    }

    let count =
        repository::count_active_ppv_purchase(pool, user.id, query.episode_id, "episode").await;
    let has_purchased = count > 0;
    json!({
        "status": true,
        "message": if has_purchased { "Episode is purchased" } else { "Episode is not purchased" },
        "is_purchased": has_purchased,
        "is_pay_per_view": true,
        "episode_id": query.episode_id,
    })
}

pub(crate) async fn check_movie_purchase(
    pool: &MySqlPool,
    user: Option<&AuthUser>,
    query: MoviePurchaseQuery,
) -> Value {
    let Some(user) = user else {
        return json!({
            "status": false,
            "message": "User not authenticated",
            "is_purchased": false,
        });
    };

    let Some(access) = repository::get_movie_access(pool, query.movie_id).await else {
        return json!({
            "status": false,
            "message": "Movie not found",
            "is_purchased": false,
        });
    };

    if access.as_deref() != Some("pay-per-view") {
        return json!({
            "status": true,
            "message": "Movie is not pay-per-view",
            "is_purchased": true,
        });
    }

    let count = repository::count_active_ppv_purchase(pool, user.id, query.movie_id, "movie").await;
    let has_purchased = count > 0;
    json!({
        "status": true,
        "message": if has_purchased { "Movie is purchased" } else { "Movie is not purchased" },
        "is_purchased": has_purchased,
        "is_pay_per_view": true,
        "movie_id": query.movie_id,
    })
}
