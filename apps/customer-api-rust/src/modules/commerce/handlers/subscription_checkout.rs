use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use uuid::Uuid;

use crate::http::handlers::commercial;
use crate::modules::authentication::resolve_authenticated_customer;

use super::{
    pay_per_view_checkout, subscription_pricing,
    trial_eligibility,
};

const SSLCOMMERZ_SETTING_KEYS: [&str; 8] = [
    "sslcommerz_payment_method",
    "sslcommerz_sandbox",
    "sslcommerz_store_id",
    "sslcommerz_store_password",
    "sslcommerz_sandbox_store_id",
    "sslcommerz_sandbox_store_password",
    "sslcommerz_live_store_id",
    "sslcommerz_live_store_password",
];

#[laravel::input]
#[derive(Default)]
struct CheckoutInput {
    plan_id: Option<Value>,
    payment_method: Option<String>,
    coupon_code: Option<String>,
    coupon_id: Option<Value>,
    use_trial: Option<bool>,
    enroll_trial_only: Option<bool>,
    cus_phone: Option<String>,
}

#[derive(db::FromRow)]
struct Customer {
    first_name: Option<String>,
    last_name: Option<String>,
    email: Option<String>,
    mobile: Option<String>,
}

#[derive(db::FromRow)]
struct Setting {
    name: String,
    val: Option<String>,
}

#[derive(db::FromRow)]
struct UserLock {
    id: i64,
}

#[derive(db::FromRow)]
struct ActiveSubscription {
    id: i64,
    identifier: Option<String>,
}

#[derive(db::FromRow)]
struct ExistingTrial {
    id: i64,
    plan_id: Option<i64>,
    name: Option<String>,
    start_date: Option<String>,
    end_date: Option<String>,
    duration: Option<i64>,
}

#[derive(db::FromRow)]
struct CouponReservation {
    id: i64,
    coupon_id: i64,
    user_id: i64,
    status: String,
    subscription_id: Option<i64>,
}

#[derive(db::FromRow)]
struct CouponDetails {
    code: String,
    discount: f64,
}

/// Create a native SSLCOMMERZ subscription checkout session or activate a
/// no-card trial/free subscription. The quote is always recalculated from the
/// shared subscription pricing rules.
pub async fn process(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_database_configured() {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let input: CheckoutInput = request.parse()?;
    let Some(raw_plan_id) = input.plan_id.as_ref() else {
        return Ok(validation("plan_id", "The plan id field is required."));
    };
    let Some(plan_id) = subscription_pricing::parse_plan_identifier(raw_plan_id) else {
        return Ok(validation("plan_id", "The selected plan id is invalid."));
    };
    let coupon_id = match input.coupon_id.as_ref() {
        None | Some(Value::Null) => None,
        Some(Value::String(value)) if value.trim().is_empty() => None,
        Some(value) => match positive_integer(value) {
            Some(id) => Some(id),
            None => return Ok(validation("coupon_id", "The coupon id must be an integer.")),
        },
    };
    let quote = match subscription_pricing::quote_for_checkout(
        &plan_id,
        input.coupon_code.as_deref(),
        coupon_id,
        Some(user_id),
        &request,
    )
    .await?
    {
        Ok(quote) => quote,
        Err(response) => return Ok(response),
    };
    let Some(plan_numeric_id) = quote.get("plan_id").and_then(Value::as_i64) else {
        return Ok(error(StatusCode::NOT_FOUND, "Selected plan is invalid or inactive."));
    };
    let final_price = quote.get("total_amount").and_then(Value::as_f64).unwrap_or(0.0);
    let currency = quote
        .get("currency")
        .and_then(Value::as_str)
        .unwrap_or("BDT")
        .to_ascii_uppercase();
    let promotion_id = quote
        .get("coupon")
        .and_then(|coupon| coupon.get("id"))
        .and_then(Value::as_i64);

    let use_trial = input.use_trial.unwrap_or(true);
    let enroll_trial_only = input.enroll_trial_only.unwrap_or(false);
    let trial = quote.get("trial_eligibility").cloned().unwrap_or(Value::Null);
    if use_trial && trial.get("eligible").and_then(Value::as_bool) == Some(true) {
        let requires_method = trial
            .get("requires_payment_method")
            .and_then(Value::as_bool)
            .unwrap_or(false);
        if !requires_method {
            if let Some(subscription) = start_trial(
                user_id,
                plan_numeric_id,
                quote.get("original_price").and_then(Value::as_f64).unwrap_or(0.0),
                trial.get("trial_days").and_then(Value::as_i64).unwrap_or(0),
                trial.get("policy_id").and_then(Value::as_i64),
                &request,
            )
            .await?
            {
                let days = subscription
                    .get("duration")
                    .and_then(Value::as_i64)
                    .or_else(|| trial.get("trial_days").and_then(Value::as_i64))
                    .unwrap_or(0);
                return Ok(Json(json!({
                    "status": true,
                    "message": "Free trial activated successfully.",
                    "data": {"success": true, "is_trial": true, "trial_days": days, "subscription": subscription}
                }))
                .into_response());
            }
        }
    }
    if enroll_trial_only || (use_trial && final_price <= 0.0) {
        let reason = trial
            .get("reason")
            .and_then(Value::as_str)
            .filter(|reason| !reason.trim().is_empty())
            .unwrap_or("This account is not eligible for a free trial.");
        return Ok(error(StatusCode::UNPROCESSABLE_ENTITY, reason));
    }

    let payment_method = input
        .payment_method
        .as_deref()
        .unwrap_or("")
        .trim()
        .to_ascii_lowercase();
    if !matches!(payment_method.as_str(), "sslcommerz" | "free") {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Only SSLCOMMERZ is active for Bangladesh web checkout.",
        ));
    }
    if payment_method == "free" && final_price > 0.0 {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This plan is not eligible for free checkout.",
        ));
    }

    let customer: Option<Customer> = db::table("users")
        .select(["first_name", "last_name", "email", "mobile"])
        .filter(col("id").eq(user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(customer) = customer else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let coupon_reservation = if let Some(coupon_id) = promotion_id {
        match reserve_coupon(coupon_id, user_id).await? {
            Some(token) => Some(token),
            None => {
                return Ok(error(
                    StatusCode::CONFLICT,
                    "This coupon is no longer available or has reached its usage limit.",
                ));
            }
        }
    } else {
        None
    };

    if final_price <= 0.0 {
        let transaction_id = format!("FREE-{}", Uuid::new_v4().simple());
        let subscription = activate_free_subscription(
            user_id,
            plan_numeric_id,
            promotion_id,
            coupon_reservation.as_deref(),
            &transaction_id,
            &currency,
        )
        .await?;
        return Ok(Json(json!({
            "status": true,
            "message": "Subscription activated successfully.",
            "data": {"success": true, "is_free": true, "subscription": subscription}
        }))
        .into_response());
    }

    if currency != "BDT" {
        if let Some(token) = coupon_reservation.as_deref() {
            release_coupon(token).await?;
        }
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "SSLCOMMERZ subscription checkout is only configured for BDT pricing.",
        ));
    }
    let settings: Vec<Setting> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(SSLCOMMERZ_SETTING_KEYS))
        .get()
        .await?;
    let settings: HashMap<String, String> = settings
        .into_iter()
        .filter_map(|row| row.val.map(|value| (row.name, value)))
        .collect();
    let enabled = settings
        .get("sslcommerz_payment_method")
        .map(|value| truthy(value))
        .or_else(|| std::env::var("SSLCOMMERZ_ENABLED").ok().map(|value| truthy(&value)))
        .unwrap_or(true);
    if !enabled {
        if let Some(token) = coupon_reservation.as_deref() {
            release_coupon(token).await?;
        }
        return Ok(error(StatusCode::UNPROCESSABLE_ENTITY, "SSLCOMMERZ checkout is currently unavailable."));
    }
    let sandbox = settings
        .get("sslcommerz_sandbox")
        .map(|value| truthy(value))
        .or_else(|| std::env::var("SSLCOMMERZ_SANDBOX").ok().map(|value| truthy(&value)))
        .unwrap_or(true);
    let (store_id, store_password) = match pay_per_view_checkout::resolve_credentials(&settings, sandbox) {
        Some(credentials) => credentials,
        None => {
            if let Some(token) = coupon_reservation.as_deref() {
                release_coupon(token).await?;
            }
            return Ok(error(StatusCode::SERVICE_UNAVAILABLE, "SSLCOMMERZ checkout is not configured."));
        }
    };
    let phone = match pay_per_view_checkout::normalize_bangladesh_phone(
        input
            .cus_phone
            .as_deref()
            .or(customer.mobile.as_deref())
            .unwrap_or(""),
    ) {
        Some(phone) => phone,
        None => {
            if let Some(token) = coupon_reservation.as_deref() {
                release_coupon(token).await?;
            }
            return Ok(validation(
                "cus_phone",
                "A valid Bangladesh mobile number is required for SSLCOMMERZ checkout.",
            ));
        }
    };
    let Some(amount_minor) = decimal_to_minor(final_price) else {
        if let Some(token) = coupon_reservation.as_deref() {
            release_coupon(token).await?;
        }
        return Ok(validation("plan_id", "The calculated subscription amount is invalid."));
    };
    let transaction_id = format!("SSLCZ-{}", Uuid::new_v4().simple().to_string().to_ascii_uppercase());
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let metadata = json!({
        "status": "initiated",
        "sandbox": sandbox,
        "store_id": store_id,
        "promotion_id": promotion_id,
        "coupon_reservation": coupon_reservation,
    });
    db::table("verified_payments")
        .insert(db::values! {
            gateway: "sslcommerz",
            provider_reference: transaction_id.clone(),
            user_id: user_id,
            purchase_type: "subscription",
            purchase_id: plan_numeric_id,
            amount_minor: amount_minor,
            currency: "BDT",
            gateway_metadata: metadata.clone(),
            created_at: now.clone(),
            updated_at: now.clone(),
        })
        .await?;

    let base_url = std::env::var("PHP_API_PUBLIC_URL")
        .or_else(|_| std::env::var("PUBLIC_ASSET_BASE_URL"))
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_else(|_| "http://localhost:8000".to_owned());
    let frontend = base_url.trim_end_matches('/');
    let full_name = [customer.first_name.as_deref(), customer.last_name.as_deref()]
        .into_iter()
        .flatten()
        .filter(|part| !part.trim().is_empty())
        .collect::<Vec<_>>()
        .join(" ");
    let mut form = HashMap::new();
    form.insert("store_id", store_id.clone());
    form.insert("store_passwd", store_password);
    form.insert("total_amount", format!("{final_price:.2}"));
    form.insert("currency", "BDT".to_owned());
    form.insert("tran_id", transaction_id.clone());
    form.insert("success_url", format!("{frontend}/api/v3/payments/sslcommerz/success"));
    form.insert("fail_url", format!("{frontend}/api/v3/payments/sslcommerz/fail"));
    form.insert("cancel_url", format!("{frontend}/api/v3/payments/sslcommerz/cancel"));
    form.insert("ipn_url", format!("{frontend}/api/webhooks/sslcommerz/ipn"));
    form.insert("cus_name", if full_name.is_empty() { "Customer".to_owned() } else { full_name });
    form.insert("cus_email", customer.email.unwrap_or_default());
    form.insert("cus_phone", phone);
    form.insert("product_name", format!("{} Subscription", quote.get("plan_name").and_then(Value::as_str).unwrap_or("OTT Plan")));
    form.insert("product_category", "OTT Subscription".to_owned());
    form.insert("value_a", "subscription".to_owned());
    form.insert("value_b", plan_numeric_id.to_string());
    form.insert("value_c", user_id.to_string());

    let endpoint = if sandbox {
        "https://sandbox.sslcommerz.com/gwprocess/v4/api.php"
    } else {
        "https://securepay.sslcommerz.com/gwprocess/v4/api.php"
    };
    let gateway = reqwest::Client::builder()
        .timeout(std::time::Duration::from_secs(20))
        .build()
        .map_err(|_| laravel::Error::msg("Could not initialize payment gateway client."))?
        .post(endpoint)
        .form(&form)
        .send()
        .await;
    let session = match gateway {
        Ok(response) if response.status().is_success() => response
            .text()
            .await
            .ok()
            .and_then(|body| serde_json::from_str::<Value>(&body).ok())
            .filter(|body| body.get("status").and_then(Value::as_str) == Some("SUCCESS"))
            .and_then(|body| {
                let key = body.get("sessionkey")?.as_str()?.to_owned();
                let url = body.get("GatewayPageURL")?.as_str()?.to_owned();
                (!key.is_empty() && !url.is_empty()).then_some((key, url))
            }),
        _ => None,
    };
    let Some((session_key, redirect_url)) = session else {
        update_payment_state(&transaction_id, json!({
            "status": "init_failed", "sandbox": sandbox, "store_id": store_id,
            "promotion_id": promotion_id, "coupon_reservation": coupon_reservation,
        }))
        .await?;
        if let Some(token) = coupon_reservation.as_deref() {
            release_coupon(token).await?;
        }
        return Ok(error(StatusCode::BAD_GATEWAY, "Unable to initialize SSLCOMMERZ payment. Please try again."));
    };
    if let Some(token) = coupon_reservation.as_deref() {
        bind_coupon(token, "sslcommerz", &transaction_id).await?;
    }
    update_payment_state(&transaction_id, json!({
        "status": "pending", "sandbox": sandbox, "store_id": store_id,
        "promotion_id": promotion_id, "coupon_reservation": coupon_reservation,
        "sessionkey": session_key,
    }))
    .await?;
    Ok(Json(json!({
        "status": true,
        "message": "SSLCOMMERZ checkout session created.",
        "data": {"gateway": "sslcommerz", "tran_id": transaction_id, "sessionkey": session_key, "redirect_url": redirect_url}
    }))
    .into_response())
}

async fn start_trial(
    user_id: i64,
    plan_id: i64,
    plan_price: f64,
    trial_days: i64,
    policy_id: Option<i64>,
    request: &Request,
) -> laravel::Result<Option<Value>> {
    if trial_days <= 0 {
        return Ok(None);
    }
    let Some(plan_snapshot) = commercial::snapshot_for_plan(plan_id, &locale(request)).await? else {
        return Ok(None);
    };
    let result = db::transaction(async |_| {
        let locked_user: Option<UserLock> = db::table("users")
            .select(["id"])
            .filter(col("id").eq(user_id))
            .lock_for_update()
            .first()
            .await?;
        if locked_user.as_ref().is_none_or(|user| user.id != user_id) {
            return Ok(None);
        }
        if let Some(policy_id) = policy_id {
            let _locked_policy: Option<UserLock> = db::table("trial_policies")
                .select(["id"])
                .filter(col("id").eq(policy_id))
                .filter(col("is_active").eq(1))
                .lock_for_update()
                .first()
                .await?;
        }
        let current: Option<ExistingTrial> = db::table("subscriptions")
            .select(["id", "plan_id", "name", "start_date", "end_date", "duration"])
            .filter(col("user_id").eq(user_id))
            .filter(col("plan_id").eq(plan_id))
            .filter(col("is_trial").eq(1))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        if let Some(current) = current {
            return Ok(Some(trial_resource(
                current.id,
                current.plan_id,
                current.name,
                current.start_date,
                current.end_date,
                current.duration,
            )));
        }
        let latest_eligibility =
            trial_eligibility::evaluate_for_checkout(plan_id, plan_price, trial_days, user_id, request).await?;
        if latest_eligibility.get("eligible").and_then(Value::as_bool) != Some(true)
            || latest_eligibility
                .get("requires_payment_method")
                .and_then(Value::as_bool)
                .unwrap_or(false)
        {
            return Ok(None);
        }
        let latest_policy_id = latest_eligibility.get("policy_id").and_then(Value::as_i64);
        let days = latest_eligibility
            .get("trial_days")
            .and_then(Value::as_i64)
            .unwrap_or(trial_days)
            .max(1);
        let start = laravel::now();
        let end = start
            .checked_add(laravel::time::SignedDuration::from_secs(days.saturating_mul(86_400)))
            .map_err(|error| laravel::Error::msg(format!("Trial expiration could not be calculated: {error}")))?;
        let now = start.format("%Y-%m-%d %H:%M:%S").to_string();
        let end_text = end.format("%Y-%m-%d %H:%M:%S").to_string();
        let snapshot = json!([plan_snapshot]);
        let subscription_id = db::table("subscriptions")
            .insert_get_id(db::values! {
                plan_id: plan_id,
                user_id: user_id,
                start_date: now.clone(),
                end_date: end_text.clone(),
                status: "active",
                is_trial: true,
                amount: plan_price,
                total_amount: 0.0_f64,
                name: plan_snapshot.get("name").and_then(Value::as_str).unwrap_or("Subscription"),
                identifier: plan_snapshot.get("identifier").and_then(Value::as_str),
                r#type: "trial",
                duration: days,
                level: plan_snapshot.get("level").and_then(Value::as_i64).unwrap_or(0),
                plan_type: snapshot.to_string(),
                created_at: now.clone(),
                updated_at: now.clone(),
            }, "id")
            .await?;
        db::table("trial_redemptions")
            .insert(db::values! {
                policy_id: latest_policy_id,
                user_id: user_id,
                plan_id: plan_id,
                subscription_id: subscription_id,
                enrollment_id: Option::<String>::None,
                created_at: now.clone(),
            })
            .await?;
        db::table("users")
            .filter(col("id").eq(user_id))
            .update(db::values! { is_subscribe: 1 })
            .await?;
        Ok(Some(trial_resource(
            subscription_id,
            Some(plan_id),
            plan_snapshot.get("name").and_then(Value::as_str).map(str::to_owned),
            Some(now),
            Some(end_text),
            Some(days),
        )))
    })
    .await?;
    Ok(result)
}

fn trial_resource(
    id: i64,
    plan_id: Option<i64>,
    name: Option<String>,
    start_date: Option<String>,
    end_date: Option<String>,
    duration: Option<i64>,
) -> Value {
    json!({"id":id,"plan_id":plan_id,"name":name,"status":"active","is_trial":true,"start_date":start_date,"end_date":end_date,"duration":duration})
}

async fn activate_free_subscription(
    user_id: i64,
    plan_id: i64,
    promotion_id: Option<i64>,
    reservation_token: Option<&str>,
    transaction_id: &str,
    currency: &str,
) -> laravel::Result<Value> {
    let Some(plan_snapshot) = commercial::snapshot_for_plan(plan_id, "en").await? else {
        return Err(laravel::Error::msg("The selected plan could not be found."));
    };
    let now = laravel::now();
    let start_date = now.format("%Y-%m-%d %H:%M:%S").to_string();
    let duration_value = plan_snapshot
        .get("duration_value")
        .and_then(Value::as_i64)
        .unwrap_or(1)
        .max(1);
    let duration = plan_snapshot.get("duration").and_then(Value::as_str).unwrap_or("day");
    let span = match duration {
        "month" => laravel::time::Span::new().months(duration_value),
        "year" => laravel::time::Span::new().years(duration_value),
        "week" => laravel::time::Span::new().weeks(duration_value),
        _ => laravel::time::Span::new().days(duration_value),
    };
    let end = now
        .checked_add(span)
        .map_err(|error| laravel::Error::msg(format!("Subscription expiration could not be calculated: {error}")))?;
    let end_date = end.format("%Y-%m-%d %H:%M:%S").to_string();
    let subscription_id = db::transaction(async |_| {
        let locked_user: Option<UserLock> = db::table("users")
            .select(["id"])
            .filter(col("id").eq(user_id))
            .lock_for_update()
            .first()
            .await?;
        if locked_user.as_ref().is_none_or(|user| user.id != user_id) {
            return Err(laravel::Error::msg("Subscription customer no longer exists."));
        }
        let snapshot = json!([plan_snapshot]);
        let active: Vec<ActiveSubscription> = db::table("subscriptions")
            .select(["id", "identifier"])
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .get()
            .await?;
        for subscription in active.into_iter().filter(|subscription| {
            !subscription.identifier.as_deref().is_some_and(|identifier| identifier.starts_with("governed:"))
        }) {
            db::table("subscriptions")
                .filter(col("id").eq(subscription.id))
                .update(db::values! { status: "inactive", updated_at: start_date.clone() })
                .await?;
        }
        let id = db::table("subscriptions")
            .insert_get_id(db::values! {
                plan_id: plan_id,
                user_id: user_id,
                start_date: start_date.clone(),
                end_date: end_date.clone(),
                status: "active",
                is_trial: false,
                amount: plan_snapshot.get("price").and_then(Value::as_f64).unwrap_or(0.0),
                discount_percentage: plan_snapshot.get("discount_percentage").and_then(Value::as_f64).unwrap_or(0.0),
                total_amount: 0.0_f64,
                name: plan_snapshot.get("name").and_then(Value::as_str).unwrap_or("Subscription"),
                identifier: plan_snapshot.get("identifier").and_then(Value::as_str),
                r#type: duration,
                duration: duration_value,
                level: plan_snapshot.get("level").and_then(Value::as_i64).unwrap_or(0),
                plan_type: snapshot.to_string(),
                coupon_id: promotion_id,
                created_at: start_date.clone(),
                updated_at: start_date.clone(),
            }, "id")
            .await?;
        db::table("subscriptions_transactions")
            .insert(db::values! {
                subscriptions_id: id,
                user_id: user_id,
                amount: 0.0_f64,
                currency_code: currency,
                payment_type: "free",
                payment_status: "paid",
                transaction_id: transaction_id,
                created_at: start_date.clone(),
                updated_at: start_date.clone(),
            })
            .await?;
        db::table("users")
            .filter(col("id").eq(user_id))
            .update(db::values! { is_subscribe: 1 })
            .await?;
        if let Some(token) = reservation_token {
            consume_coupon(Some(token), promotion_id.unwrap_or(0), user_id, id).await?;
        }
        Ok(id)
    })
    .await?;
    Ok(json!({
        "id": subscription_id,
        "plan_id": plan_id,
        "user_id": user_id,
        "name": plan_snapshot.get("name"),
        "status": "active",
        "is_trial": false,
        "start_date": start_date,
        "end_date": end_date,
        "total_amount": 0,
        "plan_type": plan_snapshot.get("plan_type"),
    }))
}

async fn reserve_coupon(coupon_id: i64, user_id: i64) -> laravel::Result<Option<String>> {
    let token = Uuid::new_v4().to_string();
    db::transaction(async |_| {
        let coupon: Option<Value> = db::table("coupons")
            .select(["id", "max_redemptions", "per_user_limit", "status", "start_date", "expire_date"])
            .filter(col("id").eq(coupon_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let Some(coupon) = coupon else {
            return Ok(None);
        };
        if coupon.get("status").and_then(Value::as_i64) != Some(1) {
            return Ok(None);
        }
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let redeemed = db::table("user_coupon_redeem")
            .filter(col("coupon_id").eq(coupon_id))
            .count()
            .await?;
        let pending = db::table("subscription_coupon_reservations")
            .filter(col("coupon_id").eq(coupon_id))
            .filter(col("status").eq("pending"))
            .filter(col("expires_at").gt(now.clone()))
            .count()
            .await?;
        if coupon
            .get("max_redemptions")
            .and_then(Value::as_i64)
            .is_some_and(|limit| (redeemed + pending) >= limit.max(0) as u64)
        {
            return Ok(None);
        }
        let user_redeemed = db::table("user_coupon_redeem")
            .filter(col("coupon_id").eq(coupon_id))
            .filter(col("user_id").eq(user_id))
            .count()
            .await?;
        let user_pending = db::table("subscription_coupon_reservations")
            .filter(col("coupon_id").eq(coupon_id))
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("pending"))
            .filter(col("expires_at").gt(now.clone()))
            .count()
            .await?;
        if coupon
            .get("per_user_limit")
            .and_then(Value::as_i64)
            .is_some_and(|limit| (user_redeemed + user_pending) >= limit.max(0) as u64)
        {
            return Ok(None);
        }
        let expires_at = laravel::now()
            .checked_add(laravel::time::SignedDuration::from_secs(86_400))
            .map_err(|error| laravel::Error::msg(format!("Coupon reservation expiration could not be calculated: {error}")))?
            .format("%Y-%m-%d %H:%M:%S")
            .to_string();
        db::table("subscription_coupon_reservations")
            .insert(db::values! {
                token: token.clone(),
                coupon_id: coupon_id,
                user_id: user_id,
                status: "pending",
                expires_at: expires_at,
                created_at: now.clone(),
                updated_at: now,
            })
            .await?;
        Ok(Some(token.clone()))
    })
    .await
}

async fn bind_coupon(token: &str, provider: &str, provider_reference: &str) -> laravel::Result<()> {
    db::table("subscription_coupon_reservations")
        .filter(col("token").eq(token))
        .filter(col("status").eq("pending"))
        .update(db::values! {
            provider: provider,
            provider_reference: provider_reference,
            updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
        })
        .await?;
    Ok(())
}

async fn release_coupon(token: &str) -> laravel::Result<()> {
    db::table("subscription_coupon_reservations")
        .filter(col("token").eq(token))
        .filter(col("status").eq("pending"))
        .update(db::values! {
            status: "released",
            updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
        })
        .await?;
    Ok(())
}

pub(super) async fn consume_coupon(
    token: Option<&str>,
    coupon_id: i64,
    user_id: i64,
    subscription_id: i64,
) -> laravel::Result<()> {
    let reservation: Option<CouponReservation> = if let Some(token) = token {
        let reservation: Option<CouponReservation> = db::table("subscription_coupon_reservations")
            .select(["id", "coupon_id", "user_id", "status", "subscription_id"])
            .filter(col("token").eq(token))
            .lock_for_update()
            .first()
            .await?;
        let Some(reservation) = reservation else {
            return Err(laravel::Error::msg("Coupon checkout reservation is missing."));
        };
        if reservation.user_id != user_id || (coupon_id > 0 && reservation.coupon_id != coupon_id) {
            return Err(laravel::Error::msg("Coupon checkout reservation does not match this customer."));
        }
        if reservation.status == "redeemed" && reservation.subscription_id == Some(subscription_id) {
            return Ok(());
        }
        if reservation.status != "pending" {
            return Err(laravel::Error::msg("Coupon checkout reservation is no longer available."));
        }
        Some(reservation)
    } else {
        None
    };
    let coupon_id = reservation.as_ref().map(|reservation| reservation.coupon_id).unwrap_or(coupon_id);
    if coupon_id <= 0 {
        return Ok(());
    }
    let coupon: Option<CouponDetails> = db::table("coupons")
        .select(["code", "discount"])
        .filter(col("id").eq(coupon_id))
        .lock_for_update()
        .first()
        .await?;
    let Some(coupon) = coupon else {
        return Err(laravel::Error::msg("The coupon associated with this checkout no longer exists."));
    };
    db::table("user_coupon_redeem")
        .insert(db::values! {
            coupon_code: coupon.code,
            discount: coupon.discount,
            user_id: user_id,
            coupon_id: coupon_id,
            booking_id: subscription_id,
            created_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
            updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
        })
        .await?;
    if let Some(reservation) = reservation {
        db::table("subscription_coupon_reservations")
            .filter(col("id").eq(reservation.id))
            .update(db::values! {
                status: "redeemed",
                redeemed_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
                subscription_id: subscription_id,
                updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
            })
            .await?;
    }
    Ok(())
}

async fn update_payment_state(transaction_id: &str, metadata: Value) -> laravel::Result<()> {
    db::table("verified_payments")
        .filter(col("provider_reference").eq(transaction_id))
        .update(db::values! {
            gateway_metadata: metadata,
            updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
        })
        .await?;
    Ok(())
}

fn decimal_to_minor(amount: f64) -> Option<i64> {
    (amount.is_finite() && amount >= 0.0 && amount <= (i64::MAX as f64 / 100.0))
        .then(|| (amount * 100.0).round() as i64)
}

fn positive_integer(value: &Value) -> Option<i64> {
    let value = value.as_i64().or_else(|| value.as_str()?.trim().parse().ok())?;
    (value > 0).then_some(value)
}

fn locale(request: &Request) -> String {
    request
        .header("app-locale")
        .or_else(|| request.header("accept-language"))
        .unwrap_or("en")
        .split(',')
        .next()
        .unwrap_or("en")
        .split('-')
        .next()
        .unwrap_or("en")
        .to_ascii_lowercase()
}

fn write_database_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

fn truthy(value: &str) -> bool {
    matches!(value.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes" | "on")
}

fn validation(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({"status":false,"message":message,"errors":{field:[message]},"code":422})),
    )
        .into_response()
}

fn error(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({"status":false,"message":message}))).into_response()
}
