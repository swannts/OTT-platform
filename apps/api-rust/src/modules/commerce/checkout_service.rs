use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Map, Value, json};
use uuid::Uuid;

use crate::modules::commerce::{
    checkout_requests::{
        CheckoutPaymentMethod, CheckoutValidationError, ValidatedPayPerViewCheckout, ValidatedSubscriptionCheckout,
        decimal_to_minor, normalize_bangladesh_phone,
    },
    coupons::{bind_coupon, consume_coupon, release_coupon, reserve_coupon},
    handlers::{commercial, trial_eligibility},
    payment_policy::decimal_amount,
    payment_repository::{insert_initiated_payment, update_payment_state},
    sslcommerz,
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

pub(super) struct SslcommerzSession {
    pub(super) tran_id: String,
    pub(super) sessionkey: String,
    pub(super) redirect_url: String,
}

pub(super) enum CheckoutError {
    Validation(CheckoutValidationError),
    Http(StatusCode, String),
}

impl CheckoutError {
    fn http(status: StatusCode, message: impl Into<String>) -> Self {
        Self::Http(status, message.into())
    }
}

pub(super) enum SubscriptionCheckoutOutcome {
    TrialActivated { trial_days: i64, subscription: Value },
    FreeActivated { subscription: Value },
    SslcommerzInitiated(SslcommerzSession),
}

pub(super) enum PayPerViewCheckoutOutcome {
    FreeActivated { ppv: Value },
    SslcommerzInitiated(SslcommerzSession),
}

struct SslcommerzCheckoutParams<'a> {
    user_id: i64,
    customer: Customer,
    cus_phone: Option<&'a str>,
    purchase_type: &'static str,
    purchase_id: String,
    amount: f64,
    amount_error_field: &'static str,
    amount_error_message: &'static str,
    product_name: String,
    product_category: &'static str,
    value_d: Option<String>,
    extra_metadata: Vec<(&'static str, Value)>,
    coupon_reservation: Option<String>,
}

pub(super) fn write_database_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

pub(super) async fn process_subscription_checkout(
    user_id: i64,
    input: ValidatedSubscriptionCheckout,
    quote: Value,
    request: &Request,
) -> laravel::Result<Result<SubscriptionCheckoutOutcome, CheckoutError>> {
    let Some(plan_numeric_id) = quote.get("plan_id").and_then(Value::as_i64) else {
        return Ok(Err(CheckoutError::http(
            StatusCode::NOT_FOUND,
            "Selected plan is invalid or inactive.",
        )));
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

    let trial = quote.get("trial_eligibility").cloned().unwrap_or(Value::Null);
    if input.use_trial && trial.get("eligible").and_then(Value::as_bool) == Some(true) {
        let requires_method = trial
            .get("requires_payment_method")
            .and_then(Value::as_bool)
            .unwrap_or(false);
        if !requires_method
            && let Some(subscription) = start_trial(
                user_id,
                plan_numeric_id,
                quote.get("original_price").and_then(Value::as_f64).unwrap_or(0.0),
                trial.get("trial_days").and_then(Value::as_i64).unwrap_or(0),
                trial.get("policy_id").and_then(Value::as_i64),
                request,
            )
            .await?
        {
            let days = subscription
                .get("duration")
                .and_then(Value::as_i64)
                .or_else(|| trial.get("trial_days").and_then(Value::as_i64))
                .unwrap_or(0);
            return Ok(Ok(SubscriptionCheckoutOutcome::TrialActivated {
                trial_days: days,
                subscription,
            }));
        }
    }
    if input.enroll_trial_only || (input.use_trial && final_price <= 0.0) {
        let reason = trial
            .get("reason")
            .and_then(Value::as_str)
            .filter(|reason| !reason.trim().is_empty())
            .unwrap_or("This account is not eligible for a free trial.");
        return Ok(Err(CheckoutError::http(StatusCode::UNPROCESSABLE_ENTITY, reason)));
    }

    let Some(payment_method) = CheckoutPaymentMethod::parse(&input.payment_method) else {
        return Ok(Err(CheckoutError::http(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Only SSLCOMMERZ is active for Bangladesh web checkout.",
        )));
    };
    if payment_method == CheckoutPaymentMethod::Free && final_price > 0.0 {
        return Ok(Err(CheckoutError::http(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This plan is not eligible for free checkout.",
        )));
    }

    let Some(customer) = load_customer(user_id).await? else {
        return Ok(Err(CheckoutError::http(StatusCode::UNAUTHORIZED, "Unauthenticated.")));
    };

    let coupon_reservation = if let Some(coupon_id) = promotion_id {
        match reserve_coupon(coupon_id, user_id).await? {
            Some(token) => Some(token),
            None => {
                return Ok(Err(CheckoutError::http(
                    StatusCode::CONFLICT,
                    "This coupon is no longer available or has reached its usage limit.",
                )));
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
        return Ok(Ok(SubscriptionCheckoutOutcome::FreeActivated { subscription }));
    }

    if currency != "BDT" {
        if let Some(token) = coupon_reservation.as_deref() {
            release_coupon(token).await?;
        }
        return Ok(Err(CheckoutError::http(
            StatusCode::UNPROCESSABLE_ENTITY,
            "SSLCOMMERZ subscription checkout is only configured for BDT pricing.",
        )));
    }

    let plan_name = quote.get("plan_name").and_then(Value::as_str).unwrap_or("OTT Plan");
    let extra_metadata = vec![
        ("promotion_id", json!(promotion_id)),
        ("coupon_reservation", json!(coupon_reservation)),
    ];
    let session = initiate_sslcommerz_checkout(SslcommerzCheckoutParams {
        user_id,
        customer,
        cus_phone: input.cus_phone.as_deref(),
        purchase_type: "subscription",
        purchase_id: plan_numeric_id.to_string(),
        amount: final_price,
        amount_error_field: "plan_id",
        amount_error_message: "The calculated subscription amount is invalid.",
        product_name: format!("{plan_name} Subscription"),
        product_category: "OTT Subscription",
        value_d: None,
        extra_metadata,
        coupon_reservation,
    })
    .await?;

    Ok(session.map(SubscriptionCheckoutOutcome::SslcommerzInitiated))
}

pub(super) async fn process_pay_per_view_checkout(
    user_id: i64,
    input: ValidatedPayPerViewCheckout,
    quote: Value,
) -> laravel::Result<Result<PayPerViewCheckoutOutcome, CheckoutError>> {
    let amount = quote.get("total_amount").and_then(Value::as_f64).unwrap_or(0.0);
    let Some(payment_method) = CheckoutPaymentMethod::parse(&input.payment_method) else {
        return Ok(Err(CheckoutError::http(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Only SSLCOMMERZ is active for Bangladesh web checkout.",
        )));
    };
    if payment_method == CheckoutPaymentMethod::Free && amount > 0.0 {
        return Ok(Err(CheckoutError::http(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This content is not eligible for free checkout.",
        )));
    }

    let Some(customer) = load_customer(user_id).await? else {
        return Ok(Err(CheckoutError::http(StatusCode::UNAUTHORIZED, "Unauthenticated.")));
    };

    if amount <= 0.0 {
        let ppv = activate_free_rental(user_id, &input.content_id, input.content_type, &quote).await?;
        return Ok(Ok(PayPerViewCheckoutOutcome::FreeActivated { ppv }));
    }

    let title = quote.get("content_title").and_then(Value::as_str).unwrap_or("Content");
    let session = initiate_sslcommerz_checkout(SslcommerzCheckoutParams {
        user_id,
        customer,
        cus_phone: input.cus_phone.as_deref(),
        purchase_type: "pay_per_view",
        purchase_id: input.content_id,
        amount,
        amount_error_field: "movie_id",
        amount_error_message: "The calculated rental amount is invalid.",
        product_name: format!("Pay-Per-View: {title}"),
        product_category: "OTT PPV",
        value_d: Some(input.content_type.to_owned()),
        extra_metadata: vec![("content_type", json!(input.content_type))],
        coupon_reservation: None,
    })
    .await?;

    Ok(session.map(PayPerViewCheckoutOutcome::SslcommerzInitiated))
}

async fn initiate_sslcommerz_checkout(
    params: SslcommerzCheckoutParams<'_>,
) -> laravel::Result<Result<SslcommerzSession, CheckoutError>> {
    let settings = load_sslcommerz_settings().await?;
    let enabled = settings
        .get("sslcommerz_payment_method")
        .map(|value| is_truthy(value))
        .or_else(|| std::env::var("SSLCOMMERZ_ENABLED").ok().map(|value| is_truthy(&value)))
        .unwrap_or(true);
    if !enabled {
        release_reservation_if_present(params.coupon_reservation.as_deref()).await?;
        return Ok(Err(CheckoutError::http(
            StatusCode::UNPROCESSABLE_ENTITY,
            "SSLCOMMERZ checkout is currently unavailable.",
        )));
    }

    let sandbox = settings
        .get("sslcommerz_sandbox")
        .map(|value| is_truthy(value))
        .or_else(|| std::env::var("SSLCOMMERZ_SANDBOX").ok().map(|value| is_truthy(&value)))
        .unwrap_or(true);
    let Some((store_id, store_password)) = resolve_credentials(&settings, sandbox) else {
        release_reservation_if_present(params.coupon_reservation.as_deref()).await?;
        return Ok(Err(CheckoutError::http(
            StatusCode::SERVICE_UNAVAILABLE,
            "SSLCOMMERZ checkout is not configured.",
        )));
    };

    let Some(phone) = normalize_bangladesh_phone(params.cus_phone.or(params.customer.mobile.as_deref()).unwrap_or(""))
    else {
        release_reservation_if_present(params.coupon_reservation.as_deref()).await?;
        return Ok(Err(CheckoutError::Validation(CheckoutValidationError::new(
            "cus_phone",
            "A valid Bangladesh mobile number is required for SSLCOMMERZ checkout.",
        ))));
    };

    let Some(amount_minor) = decimal_to_minor(params.amount) else {
        release_reservation_if_present(params.coupon_reservation.as_deref()).await?;
        return Ok(Err(CheckoutError::Validation(CheckoutValidationError::new(
            params.amount_error_field,
            params.amount_error_message,
        ))));
    };

    let transaction_id = format!("SSLCZ-{}", Uuid::new_v4().simple().to_string().to_ascii_uppercase());
    let initiated_metadata = build_gateway_metadata("initiated", sandbox, &store_id, &params.extra_metadata, None);
    insert_initiated_payment(
        &transaction_id,
        params.user_id,
        params.purchase_type,
        &params.purchase_id,
        amount_minor,
        "BDT",
        initiated_metadata,
    )
    .await?;

    let base_url = ["PHP_API_PUBLIC_URL", "PUBLIC_ASSET_BASE_URL", "APP_URL"]
        .into_iter()
        .find_map(|name| {
            std::env::var(name)
                .ok()
                .map(|value| value.trim().to_owned())
                .filter(|value| !value.is_empty())
        })
        .unwrap_or_default();
    let frontend = base_url.trim_end_matches('/');
    let full_name = [
        params.customer.first_name.as_deref(),
        params.customer.last_name.as_deref(),
    ]
    .into_iter()
    .flatten()
    .filter(|part| !part.trim().is_empty())
    .collect::<Vec<_>>()
    .join(" ");

    let mut form = HashMap::new();
    form.insert("store_id", store_id.clone());
    form.insert("store_passwd", store_password);
    form.insert("total_amount", decimal_amount(amount_minor));
    form.insert("currency", "BDT".to_owned());
    form.insert("tran_id", transaction_id.clone());
    form.insert("success_url", format!("{frontend}/api/v3/payments/sslcommerz/success"));
    form.insert("fail_url", format!("{frontend}/api/v3/payments/sslcommerz/fail"));
    form.insert("cancel_url", format!("{frontend}/api/v3/payments/sslcommerz/cancel"));
    form.insert("ipn_url", format!("{frontend}/api/webhooks/sslcommerz/ipn"));
    form.insert(
        "cus_name",
        if full_name.is_empty() {
            "Customer".to_owned()
        } else {
            full_name
        },
    );
    form.insert("cus_email", params.customer.email.unwrap_or_default());
    form.insert("cus_phone", phone);
    form.insert("product_name", params.product_name);
    form.insert("product_category", params.product_category.to_owned());
    form.insert("value_a", params.purchase_type.to_owned());
    form.insert("value_b", params.purchase_id);
    form.insert("value_c", params.user_id.to_string());
    if let Some(value_d) = params.value_d {
        form.insert("value_d", value_d);
    }

    // External SSLCOMMERZ HTTP request executes strictly outside any DB transaction.
    let session = sslcommerz::start_checkout(sandbox, &form).await?;
    let Some((session_key, redirect_url)) = session else {
        let failed_metadata = build_gateway_metadata("init_failed", sandbox, &store_id, &params.extra_metadata, None);
        update_payment_state(&transaction_id, failed_metadata).await?;
        release_reservation_if_present(params.coupon_reservation.as_deref()).await?;
        return Ok(Err(CheckoutError::http(
            StatusCode::BAD_GATEWAY,
            "Unable to initialize SSLCOMMERZ payment. Please try again.",
        )));
    };

    if let Some(token) = params.coupon_reservation.as_deref() {
        bind_coupon(token, "sslcommerz", &transaction_id).await?;
    }
    let pending_metadata = build_gateway_metadata(
        "pending",
        sandbox,
        &store_id,
        &params.extra_metadata,
        Some(&session_key),
    );
    update_payment_state(&transaction_id, pending_metadata).await?;

    Ok(Ok(SslcommerzSession {
        tran_id: transaction_id,
        sessionkey: session_key,
        redirect_url,
    }))
}

async fn load_customer(user_id: i64) -> laravel::Result<Option<Customer>> {
    db::table("users")
        .select(["first_name", "last_name", "email", "mobile"])
        .filter(col("id").eq(user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await
}

async fn load_sslcommerz_settings() -> laravel::Result<HashMap<String, String>> {
    let rows: Vec<Setting> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(SSLCOMMERZ_SETTING_KEYS))
        .get()
        .await?;
    Ok(rows
        .into_iter()
        .filter_map(|row| row.val.map(|value| (row.name, value)))
        .collect())
}

async fn release_reservation_if_present(token: Option<&str>) -> laravel::Result<()> {
    if let Some(token) = token {
        release_coupon(token).await?;
    }
    Ok(())
}

fn build_gateway_metadata(
    status: &str,
    sandbox: bool,
    store_id: &str,
    extra: &[(&'static str, Value)],
    session_key: Option<&str>,
) -> Value {
    let mut map = Map::new();
    map.insert("status".into(), json!(status));
    map.insert("sandbox".into(), json!(sandbox));
    map.insert("store_id".into(), json!(store_id));
    for (key, value) in extra {
        map.insert((*key).into(), value.clone());
    }
    if let Some(session_key) = session_key {
        map.insert("sessionkey".into(), json!(session_key));
    }
    Value::Object(map)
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
            .insert_get_id(
                db::values! {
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
                },
                "id",
            )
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
    json!({
        "id": id,
        "plan_id": plan_id,
        "name": name,
        "status": "active",
        "is_trial": true,
        "start_date": start_date,
        "end_date": end_date,
        "duration": duration,
    })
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
            !subscription
                .identifier
                .as_deref()
                .is_some_and(|identifier| identifier.starts_with("governed:"))
        }) {
            db::table("subscriptions")
                .filter(col("id").eq(subscription.id))
                .update(db::values! { status: "inactive", updated_at: start_date.clone() })
                .await?;
        }
        let id = db::table("subscriptions")
            .insert_get_id(
                db::values! {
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
                },
                "id",
            )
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

async fn activate_free_rental(user_id: i64, content_id: &str, kind: &str, quote: &Value) -> laravel::Result<Value> {
    let availability = quote
        .get("available_for_days")
        .and_then(Value::as_i64)
        .unwrap_or(2)
        .max(1);
    let access_duration = quote
        .get("access_duration_days")
        .and_then(Value::as_i64)
        .unwrap_or(availability)
        .max(1);
    db::transaction(async |_| {
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let expiry = laravel::now()
            .checked_add(laravel::time::SignedDuration::from_secs(availability * 86_400))
            .map_err(|err| laravel::Error::msg(format!("Rental expiration could not be calculated: {err}")))?
            .format("%Y-%m-%d %H:%M:%S")
            .to_string();
        let content_price = quote.get("original_price").and_then(Value::as_f64).unwrap_or(0.0);
        let available_for = availability.to_string();
        let ppv_id = db::table("pay_per_views")
            .insert_get_id(
                db::values! {
                    user_id: user_id,
                    movie_id: content_id.to_owned(),
                    r#type: kind.to_owned(),
                    content_price: content_price,
                    price: 0.0_f64,
                    discount_percentage: 0.0_f64,
                    view_expiry_date: expiry.clone(),
                    access_duration: access_duration,
                    available_for: available_for.clone(),
                    created_at: now.clone(),
                    updated_at: now.clone(),
                },
                "id",
            )
            .await?;
        let transaction_id = format!("FREE-{}", Uuid::new_v4().simple());
        db::table("payperviewstransactions")
            .insert(db::values! {
                user_id: user_id,
                amount: 0.0_f64,
                payment_type: "free",
                payment_status: "paid",
                transaction_id: transaction_id,
                pay_per_view_id: ppv_id,
                created_at: now.clone(),
                updated_at: now.clone(),
            })
            .await?;
        Ok(json!({
            "id": ppv_id,
            "user_id": user_id,
            "movie_id": content_id,
            "type": kind,
            "content_price": content_price,
            "price": 0,
            "discount_percentage": 0,
            "first_play_date": null,
            "view_expiry_date": expiry,
            "access_duration": access_duration,
            "available_for": available_for,
            "created_at": now,
            "updated_at": now,
        }))
    })
    .await
}

pub(super) fn resolve_credentials(settings: &HashMap<String, String>, sandbox: bool) -> Option<(String, String)> {
    let scope = if sandbox { "sandbox" } else { "live" };
    let prefix = if sandbox {
        "SSLCOMMERZ_SANDBOX"
    } else {
        "SSLCOMMERZ_LIVE"
    };
    let scoped_id = settings
        .get(&format!("sslcommerz_{scope}_store_id"))
        .cloned()
        .or_else(|| std::env::var(format!("{prefix}_STORE_ID")).ok());
    let scoped_password_setting = settings.get(&format!("sslcommerz_{scope}_store_password"));
    let scoped_password = scoped_password_setting
        .cloned()
        .or_else(|| std::env::var(format!("{prefix}_STORE_PASSWORD")).ok());
    let (store_id, raw_password, encrypted_password) = if scoped_id.is_some() || scoped_password.is_some() {
        (scoped_id?, scoped_password?, scoped_password_setting.is_some())
    } else {
        // Legacy credentials belong only to the environment configured by the
        // original Laravel SSLCOMMERZ_SANDBOX setting.
        let configured_environment = std::env::var("SSLCOMMERZ_SANDBOX")
            .ok()
            .map(|value| is_truthy(&value))
            .unwrap_or(true);
        if sandbox != configured_environment {
            return None;
        }
        let legacy_password_setting = settings.get("sslcommerz_store_password");
        (
            settings
                .get("sslcommerz_store_id")
                .cloned()
                .or_else(|| std::env::var("SSLCOMMERZ_STORE_ID").ok())?,
            legacy_password_setting
                .cloned()
                .or_else(|| std::env::var("SSLCOMMERZ_STORE_PASSWORD").ok())?,
            legacy_password_setting.is_some(),
        )
    };
    let password = if encrypted_password {
        crate::config::laravel_encryption::decrypt_string(&raw_password, &std::env::var("APP_KEY").ok()?).ok()?
    } else {
        raw_password
    };
    if store_id.trim().is_empty() || password.trim().is_empty() {
        return None;
    }
    Some((store_id, password))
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

fn is_truthy(value: &str) -> bool {
    matches!(value.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes" | "on")
}

#[cfg(test)]
mod tests {
    use super::resolve_credentials;
    use std::collections::HashMap;

    #[test]
    fn does_not_fall_back_to_live_credentials_when_sandbox_credentials_are_partial() {
        let mut settings = HashMap::new();
        settings.insert("sslcommerz_sandbox_store_id".into(), "sandbox-id".into());
        settings.insert("sslcommerz_live_store_id".into(), "live-id".into());
        assert!(resolve_credentials(&settings, true).is_none());
    }
}
