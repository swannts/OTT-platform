use std::collections::{HashMap, HashSet};

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Value, json};
use uuid::Uuid;

use crate::modules::authentication::resolve_authenticated_customer;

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
const SSLCOMMERZ_ENV_KEYS: [&str; 9] = [
    "SSLCOMMERZ_ENABLED",
    "SSLCOMMERZ_SANDBOX",
    "SSLCOMMERZ_STORE_ID",
    "SSLCOMMERZ_STORE_PASSWORD",
    "SSLCOMMERZ_SANDBOX_STORE_ID",
    "SSLCOMMERZ_SANDBOX_STORE_PASSWORD",
    "SSLCOMMERZ_LIVE_STORE_ID",
    "SSLCOMMERZ_LIVE_STORE_PASSWORD",
    "OTT_DISPLAY_TIMEZONE",
];

#[derive(db::FromRow)]
struct PlanRecord {
    id: i64,
    public_id: Option<String>,
    name: String,
    name_translations: Option<String>,
    identifier: Option<String>,
    price: Option<f64>,
    discount: Option<i64>,
    discount_percentage: Option<f64>,
    total_price: Option<f64>,
    level: Option<i64>,
    duration: Option<String>,
    duration_value: Option<i64>,
    trial_days: Option<i64>,
    description: Option<String>,
    android_identifier: Option<String>,
    apple_identifier: Option<String>,
}

#[derive(db::FromRow)]
struct PlanLimitationRecord {
    plan_id: i64,
    limitation_slug: Option<String>,
    limit: Option<String>,
    limitation_value: Option<i64>,
}

#[derive(db::FromRow)]
struct SettingRow {
    name: String,
    val: Option<String>,
}

#[derive(Serialize)]
struct PlanLimitationItem {
    slug: Option<String>,
    limit: Option<String>,
    limitation_value: Option<i64>,
}

#[derive(Serialize)]
struct PlanItem {
    plan_id: i64,
    public_id: Option<String>,
    name: String,
    name_translations: serde_json::Value,
    localized_name: String,
    identifier: Option<String>,
    price: f64,
    currency: &'static str,
    pricing_country: &'static str,
    discount: Option<i64>,
    discount_percentage: f64,
    total_price: f64,
    level: Option<i64>,
    duration: Option<String>,
    duration_value: Option<i64>,
    trial_days: i64,
    description: String,
    plan_type: Vec<PlanLimitationItem>,
    android_identifier: Option<String>,
    apple_identifier: Option<String>,
}

#[laravel::query]
pub struct PlanFilters {
    pub per_page: Option<u32>,
}

#[derive(Serialize)]
struct SslcommerzPublicStatus {
    enabled: bool,
    sandbox: bool,
    currency: &'static str,
}

#[derive(Serialize)]
struct PaymentMethodsPayload {
    sslcommerz: SslcommerzPublicStatus,
    default_gateway: &'static str,
    currency: &'static str,
    country: &'static str,
    timezone: String,
}

#[laravel::input]
#[derive(Default)]
struct PayPerViewPriceInput {
    movie_id: Option<Value>,
    r#type: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct CouponValidationInput {
    coupon_code: Option<String>,
    plan_id: Option<Value>,
    content_id: Option<Value>,
}

#[derive(db::FromRow)]
struct PayPerViewContent {
    content_id: String,
    name: Option<String>,
    name_bn: Option<String>,
    price: Option<f64>,
    available_for: Option<i64>,
    access_duration: Option<i64>,
}

#[derive(db::FromRow)]
struct ActiveTax {
    title: Option<String>,
    tax_type: Option<String>,
    value: Option<f64>,
}

#[derive(db::FromRow)]
struct CurrencyCode {
    currency_code: Option<String>,
}

#[derive(db::FromRow)]
struct CouponRecord {
    id: i64,
    code: String,
    discount: f64,
    discount_type: String,
    expire_date: Option<String>,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
}

#[derive(db::FromRow)]
struct PlanIdentity {
    id: i64,
}

pub async fn plans(Query(filters): Query<PlanFilters>, request: Request) -> laravel::Result<Json<serde_json::Value>> {
    let locale = resolve_locale(&request);
    let per_page = u64::from(filters.per_page.unwrap_or(50).clamp(1, 50));

    let records: Vec<PlanRecord> = db::table("plan")
        .select([
            "id",
            "public_id",
            "name",
            "name_translations",
            "identifier",
            "price",
            "discount",
            "discount_percentage",
            "total_price",
            "level",
            "duration",
            "duration_value",
            "trial_days",
            "description",
            "android_identifier",
            "apple_identifier",
        ])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .order_by(col("level").asc())
        .order_by(col("id").asc())
        .paginate::<PlanRecord>(per_page)
        .await?
        .into_items();

    let plan_ids: Vec<i64> = records.iter().map(|plan| plan.id).collect();
    let mut limitations_by_plan: HashMap<i64, Vec<PlanLimitationItem>> = HashMap::new();
    if !plan_ids.is_empty() {
        let rows: Vec<PlanLimitationRecord> = db::table("planlimitation_mapping")
            .select(["plan_id", "limitation_slug", "limit", "limitation_value"])
            .filter(col("plan_id").is_in(plan_ids))
            .filter(col("deleted_at").is_null())
            .order_by(col("id").asc())
            .get()
            .await?;

        for row in rows {
            limitations_by_plan
                .entry(row.plan_id)
                .or_default()
                .push(PlanLimitationItem {
                    slug: row.limitation_slug,
                    limit: row.limit,
                    limitation_value: row.limitation_value,
                });
        }
    }

    let items: Vec<PlanItem> = records
        .into_iter()
        .map(|plan| {
            let limitations = limitations_by_plan.remove(&plan.id).unwrap_or_default();
            map_plan(plan, limitations, &locale)
        })
        .collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Plans retrieved successfully",
        "data": items,
    })))
}

/// Build the persisted subscription plan snapshot used by PHP entitlement
/// checks when a customer starts a trial or activates a free subscription.
pub async fn snapshot_for_plan(plan_id: i64, locale: &str) -> laravel::Result<Option<Value>> {
    let plan: Option<PlanRecord> = db::table("plan")
        .select([
            "id",
            "public_id",
            "name",
            "name_translations",
            "identifier",
            "price",
            "discount",
            "discount_percentage",
            "total_price",
            "level",
            "duration",
            "duration_value",
            "trial_days",
            "description",
            "android_identifier",
            "apple_identifier",
        ])
        .filter(col("id").eq(plan_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(plan) = plan else {
        return Ok(None);
    };
    let rows: Vec<PlanLimitationRecord> = db::table("planlimitation_mapping")
        .select(["plan_id", "limitation_slug", "limit", "limitation_value"])
        .filter(col("plan_id").eq(plan_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .get()
        .await?;
    let limitations = rows
        .into_iter()
        .map(|row| PlanLimitationItem {
            slug: row.limitation_slug,
            limit: row.limit,
            limitation_value: row.limitation_value,
        })
        .collect();
    let snapshot = map_plan(plan, limitations, locale);
    Ok(Some(serde_json::to_value(snapshot).map_err(|error| {
        laravel::Error::msg(format!("Plan snapshot could not be serialized: {error}"))
    })?))
}

pub async fn payment_methods() -> laravel::Result<Json<serde_json::Value>> {
    let rows: Vec<SettingRow> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(SSLCOMMERZ_SETTING_KEYS))
        .get()
        .await?;

    let settings: HashMap<String, Option<String>> = rows.into_iter().map(|row| (row.name, row.val)).collect();
    let environment: HashMap<String, String> = SSLCOMMERZ_ENV_KEYS
        .into_iter()
        .filter_map(|key| std::env::var(key).ok().map(|value| (key.to_owned(), value)))
        .collect();
    let timezone = environment
        .get("OTT_DISPLAY_TIMEZONE")
        .cloned()
        .filter(|timezone| !timezone.trim().is_empty())
        .unwrap_or_else(|| "Asia/Dhaka".to_owned());
    let app_key = std::env::var("APP_KEY").ok();
    let payload = build_payment_methods(&settings, &environment, timezone, app_key.as_deref());

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Payment methods retrieved successfully",
        "data": payload,
    })))
}

/// Validate an active coupon and enforce global and per-customer redemption limits.
pub async fn validate_coupon(request: Request) -> laravel::Result<Response> {
    let input: CouponValidationInput = request.parse()?;
    let Some(coupon_code) = input
        .coupon_code
        .as_deref()
        .map(str::trim)
        .filter(|code| !code.is_empty())
    else {
        return Ok(validation_error("coupon_code", "The coupon code field is required."));
    };
    if input.content_id.as_ref().is_some_and(|value| {
        value.as_i64().is_none() && value.as_str().and_then(|raw| raw.parse::<i64>().ok()).is_none()
    }) {
        return Ok(validation_error("content_id", "The content id must be an integer."));
    }

    let plan_id = if let Some(value) = input.plan_id.as_ref() {
        let plan: Option<PlanIdentity> = match value {
            Value::Number(number) => match number.as_i64().filter(|id| *id > 0) {
                Some(id) => {
                    db::table("plan")
                        .select(["id"])
                        .filter(col("id").eq(id))
                        .filter(col("deleted_at").is_null())
                        .first()
                        .await?
                }
                None => None,
            },
            Value::String(value) => {
                let value = value.trim();
                if let Some(id) = value.parse::<i64>().ok().filter(|id| *id > 0) {
                    db::table("plan")
                        .select(["id"])
                        .filter(col("id").eq(id))
                        .filter(col("deleted_at").is_null())
                        .first()
                        .await?
                } else if Uuid::parse_str(value).is_ok() {
                    db::table("plan")
                        .select(["id"])
                        .filter(col("public_id").eq(value))
                        .filter(col("deleted_at").is_null())
                        .first()
                        .await?
                } else {
                    None
                }
            }
            _ => None,
        };
        let Some(plan) = plan else {
            return Ok(validation_error("plan_id", "The selected plan id is invalid."));
        };
        Some(plan.id)
    } else {
        None
    };

    let today = laravel::now().format("%Y-%m-%d").to_string();
    let coupon: Option<CouponRecord> = db::table("coupons")
        .select([
            "id",
            "code",
            "discount",
            "discount_type",
            "expire_date",
            "max_redemptions",
            "per_user_limit",
        ])
        .filter(col("code").eq(coupon_code))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("start_date").is_null() | col("start_date").le(today.clone()))
        .filter(col("expire_date").is_null() | col("expire_date").ge(today))
        .first()
        .await?;
    let Some(coupon) = coupon else {
        return Ok(api_error(StatusCode::NOT_FOUND, "Invalid or expired coupon code."));
    };

    if let Some(plan_id) = plan_id {
        let applicable = db::table("coupon_subscription_plan")
            .filter(col("coupon_id").eq(coupon.id))
            .filter(col("subscription_plan_id").eq(plan_id))
            .count()
            .await?
            > 0;
        if !applicable {
            return Ok(api_error(
                StatusCode::UNPROCESSABLE_ENTITY,
                "This coupon is not applicable to the selected subscription plan.",
            ));
        }
    }

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let redeemed_count = db::table("user_coupon_redeem")
        .filter(col("coupon_id").eq(coupon.id))
        .count()
        .await?;
    let pending_count = db::table("subscription_coupon_reservations")
        .filter(col("coupon_id").eq(coupon.id))
        .filter(col("status").eq("pending"))
        .filter(col("expires_at").gt(now.clone()))
        .count()
        .await?;
    let user_id = resolve_authenticated_customer(&request).await?;
    let global_limit_reached = coupon
        .max_redemptions
        .is_some_and(|limit| redeemed_count + pending_count >= limit as u64);
    let user_limit_reached = if let (Some(user_id), Some(limit)) = (user_id, coupon.per_user_limit) {
        let user_redeemed = db::table("user_coupon_redeem")
            .filter(col("coupon_id").eq(coupon.id))
            .filter(col("user_id").eq(user_id))
            .count()
            .await?;
        let user_pending = db::table("subscription_coupon_reservations")
            .filter(col("coupon_id").eq(coupon.id))
            .filter(col("status").eq("pending"))
            .filter(col("expires_at").gt(now))
            .filter(col("user_id").eq(user_id))
            .count()
            .await?;
        user_redeemed + user_pending >= limit as u64
    } else {
        false
    };
    if global_limit_reached || user_limit_reached {
        return Ok(api_error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This coupon has reached its redemption limit.",
        ));
    }

    Ok(Json(json!({
        "status": true,
        "message": "Coupon is valid.",
        "data": {
            "id": coupon.id,
            "coupon_code": coupon.code,
            "discount": coupon.discount,
            "discount_type": coupon.discount_type,
            "expire_date": coupon.expire_date,
        },
    }))
    .into_response())
}

/// Preserve PHP's disabled card-based trial enrollment contract for authenticated users.
pub async fn create_trial_enrollment(request: Request) -> laravel::Result<Response> {
    if resolve_authenticated_customer(&request).await?.is_none() {
        return Ok((
            StatusCode::UNAUTHORIZED,
            Json(json!({ "status": false, "message": "Unauthenticated.", "code": 401 })),
        )
            .into_response());
    }
    Ok(api_error(
        StatusCode::UNPROCESSABLE_ENTITY,
        "International SetupIntent trial enrollment is disabled for Bangladesh checkout. Eligible users can start a free trial without storing a card.",
    ))
}

/// Calculate a pay-per-view total using the same active tax rules and default
/// currency as PHP CheckoutPricingService. No client-supplied price is trusted.
pub async fn calculate_pay_per_view_price(request: Request) -> laravel::Result<Response> {
    let input: PayPerViewPriceInput = request.parse()?;
    let Some(raw_content_id) = input.movie_id.as_ref() else {
        return Ok(validation_error(
            "movie_id",
            "The movie id field is required and must be a valid content ID.",
        ));
    };
    let Some(content_type) = input
        .r#type
        .as_deref()
        .filter(|value| matches!(*value, "movie" | "tvshow" | "video" | "episode" | "season"))
    else {
        return Ok(validation_error(
            "type",
            "The type field is required and must be valid.",
        ));
    };
    let Some(content_id) = parse_content_id(raw_content_id, content_type) else {
        return Ok(validation_error(
            "movie_id",
            "The movie id field is required and must be a valid content ID.",
        ));
    };

    let Some(data) = pay_per_view_quote(&content_id, content_type, &request).await? else {
        return Ok(api_error(StatusCode::NOT_FOUND, "Content not found."));
    };

    Ok(Json(json!({
        "status": true,
        "message": "Pay-per-view price calculated successfully.",
        "data": data,
    }))
    .into_response())
}

pub(crate) async fn pay_per_view_quote(
    content_id: &str,
    content_type: &str,
    request: &Request,
) -> laravel::Result<Option<Value>> {
    let table = match content_type {
        "movie" | "tvshow" => "entertainments",
        "video" => "videos",
        "episode" => "episodes",
        "season" => "seasons",
        _ => return Ok(None),
    };
    let content: Option<PayPerViewContent> = if content_type == "season" {
        db::table(table)
            .select((
                db::raw!("CAST(id AS CHAR)").alias("content_id"),
                "name",
                db::raw!("NULL").alias("name_bn"),
                "price",
                "available_for",
                "access_duration",
            ))
            .filter(col("id").eq(content_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?
    } else {
        db::table(table)
            .select((
                db::raw!("CAST(id AS CHAR)").alias("content_id"),
                "name",
                "name_bn",
                "price",
                "available_for",
                "access_duration",
            ))
            .filter(col("id").eq(content_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?
    };
    let Some(content) = content else {
        return Ok(None);
    };

    let taxes: Vec<ActiveTax> = db::table("taxes")
        .select(["title", "type as tax_type", "value"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    let currency: Option<CurrencyCode> = db::table("currencies")
        .select(["currency_code"])
        .filter(col("deleted_at").is_null())
        .order_by(col("is_primary").desc())
        .order_by(col("id").asc())
        .first()
        .await?;
    let currency_code = currency
        .and_then(|row| row.currency_code)
        .filter(|code| !code.trim().is_empty())
        .or_else(|| {
            std::env::var("SSLCOMMERZ_CURRENCY")
                .ok()
                .filter(|code| !code.trim().is_empty())
        })
        .unwrap_or_else(|| "BDT".into())
        .to_ascii_lowercase();
    let locale = resolve_locale(request);
    let content_title = if locale == "bn" {
        content
            .name_bn
            .as_deref()
            .filter(|name| !name.trim().is_empty())
            .or(content.name.as_deref())
            .map(str::to_owned)
    } else {
        content.name.clone()
    }
    .unwrap_or_else(|| "Video".into());
    let data = calculate_pay_per_view_total(&content, content_type, &content_title, &currency_code, taxes);

    Ok(Some(data))
}

fn calculate_pay_per_view_total(
    content: &PayPerViewContent,
    content_type: &str,
    content_title: &str,
    currency: &str,
    taxes: Vec<ActiveTax>,
) -> Value {
    let original_price = content.price.unwrap_or(0.0);
    // The PHP pricing service reads discount_percentage; catalog content stores
    // `discount`, so the Eloquent attribute resolves to null and currently yields 0.
    let discount_amount = 0.0;
    let subtotal = (original_price - discount_amount).max(0.0);
    let mut total_tax = 0.0;
    let tax_breakdown: Vec<Value> = taxes
        .into_iter()
        .map(|tax| {
            let tax_type = tax.tax_type.unwrap_or_else(|| "percent".into());
            let value = tax.value.unwrap_or(0.0);
            let tax_amount = round_currency(if tax_type.eq_ignore_ascii_case("fixed") {
                value
            } else {
                subtotal * value / 100.0
            });
            total_tax += tax_amount;
            json!({
                "title": tax.title,
                "type": tax_type,
                "value": tax.value,
                "tax_amount": tax_amount,
            })
        })
        .collect();
    total_tax = round_currency(total_tax);
    let total_amount = round_currency(subtotal + total_tax);
    let content_id = if content_type == "video" {
        content
            .content_id
            .parse::<i64>()
            .map(Value::from)
            .unwrap_or(Value::Null)
    } else {
        Value::String(content.content_id.clone())
    };

    json!({
        "content_id": content_id,
        "content_title": content_title,
        "content_type": content_type,
        "available_for_days": content.available_for.unwrap_or(2),
        "access_duration_days": content.access_duration.unwrap_or(2),
        "original_price": original_price,
        "discount_amount": discount_amount,
        "subtotal": round_currency(subtotal),
        "total_tax": total_tax,
        "taxes": tax_breakdown,
        "total_amount": total_amount,
        "currency": currency,
    })
}

pub(crate) fn parse_content_id(value: &Value, content_type: &str) -> Option<String> {
    if !matches!(content_type, "movie" | "tvshow" | "video" | "episode" | "season") {
        return None;
    }
    let raw = match value {
        Value::String(value) => value.trim().to_owned(),
        Value::Number(value) => value.as_i64()?.to_string(),
        _ => return None,
    };
    if raw.parse::<i64>().ok().is_some_and(|id| id > 0) || uuid::Uuid::parse_str(&raw).is_ok() {
        Some(raw)
    } else {
        None
    }
}

fn round_currency(amount: f64) -> f64 {
    (amount * 100.0).round() / 100.0
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] }, "code": 422 })),
    )
        .into_response()
}

fn api_error(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "status": false, "message": message }))).into_response()
}

fn resolve_locale(request: &Request) -> String {
    let raw = request
        .header("app-locale")
        .or_else(|| request.header("global-localization"))
        .or_else(|| request.header("x-locale"))
        .or_else(|| request.header("accept-language"))
        .unwrap_or("en")
        .to_ascii_lowercase();

    if raw.starts_with("bn") {
        "bn".into()
    } else {
        "en".into()
    }
}

fn strip_tags(raw: &str) -> String {
    ammonia::Builder::new()
        .tags(HashSet::new())
        .clean(raw)
        .to_string()
        .trim()
        .to_owned()
}

fn map_plan(record: PlanRecord, limitations: Vec<PlanLimitationItem>, locale: &str) -> PlanItem {
    let translations = record
        .name_translations
        .as_deref()
        .and_then(|raw| serde_json::from_str::<serde_json::Value>(raw).ok())
        .unwrap_or_else(|| serde_json::json!({}));

    let localized_name = translations
        .get(locale)
        .and_then(|value| value.as_str())
        .filter(|value| !value.trim().is_empty())
        .map(str::to_owned)
        .unwrap_or_else(|| record.name.clone());

    let price = record.price.unwrap_or(0.0);
    let total_price = record.total_price.unwrap_or(price);

    PlanItem {
        plan_id: record.id,
        public_id: record.public_id,
        name: record.name,
        name_translations: translations,
        localized_name,
        identifier: record.identifier,
        price,
        currency: "BDT",
        pricing_country: "BD",
        discount: record.discount,
        discount_percentage: record.discount_percentage.unwrap_or(0.0),
        total_price,
        level: record.level,
        duration: record.duration,
        duration_value: record.duration_value,
        trial_days: record.trial_days.unwrap_or(0),
        description: strip_tags(record.description.as_deref().unwrap_or("")),
        plan_type: limitations,
        android_identifier: record.android_identifier,
        apple_identifier: record.apple_identifier,
    }
}

fn is_truthy(raw: Option<&str>) -> bool {
    matches!(
        raw.map(str::trim).unwrap_or("").to_ascii_lowercase().as_str(),
        "1" | "true" | "yes" | "on"
    )
}

fn environment_flag(environment: &HashMap<String, String>, name: &str, default: bool) -> bool {
    environment
        .get(name)
        .map(|value| is_truthy(Some(value)))
        .unwrap_or(default)
}

fn has_non_empty(raw: Option<&str>) -> bool {
    raw.map(str::trim).is_some_and(|value| !value.is_empty())
}

fn setting_or_environment(
    settings: &HashMap<String, Option<String>>,
    environment: &HashMap<String, String>,
    setting_key: &str,
    environment_key: &str,
) -> Option<String> {
    settings
        .get(setting_key)
        .and_then(|value| value.clone())
        .filter(|value| !value.trim().is_empty())
        .or_else(|| {
            environment
                .get(environment_key)
                .cloned()
                .filter(|value| !value.trim().is_empty())
        })
}

fn secret_setting_or_environment(
    settings: &HashMap<String, Option<String>>,
    environment: &HashMap<String, String>,
    setting_key: &str,
    environment_key: &str,
    app_key: Option<&str>,
) -> Option<String> {
    if let Some(encrypted) = settings
        .get(setting_key)
        .and_then(|value| value.as_deref())
        .filter(|value| !value.trim().is_empty())
    {
        return crate::config::laravel_encryption::decrypt_string(encrypted, app_key?).ok();
    }
    environment
        .get(environment_key)
        .cloned()
        .filter(|value| !value.trim().is_empty())
}

fn build_payment_methods(
    settings: &HashMap<String, Option<String>>,
    environment: &HashMap<String, String>,
    timezone: String,
    app_key: Option<&str>,
) -> PaymentMethodsPayload {
    let sandbox = settings
        .get("sslcommerz_sandbox")
        .and_then(|v| v.as_deref())
        .map(|val| is_truthy(Some(val)))
        .unwrap_or_else(|| environment_flag(environment, "SSLCOMMERZ_SANDBOX", true));
    let enabled_flag = settings
        .get("sslcommerz_payment_method")
        .and_then(|v| v.as_deref())
        .map(|value| is_truthy(Some(value)))
        .unwrap_or_else(|| environment_flag(environment, "SSLCOMMERZ_ENABLED", true));

    let active_prefix = if sandbox { "sandbox" } else { "live" };
    let environment_prefix = if sandbox {
        "SSLCOMMERZ_SANDBOX"
    } else {
        "SSLCOMMERZ_LIVE"
    };
    let active_id = setting_or_environment(
        settings,
        environment,
        &format!("sslcommerz_{active_prefix}_store_id"),
        &format!("{environment_prefix}_STORE_ID"),
    );
    let active_password = secret_setting_or_environment(
        settings,
        environment,
        &format!("sslcommerz_{active_prefix}_store_password"),
        &format!("{environment_prefix}_STORE_PASSWORD"),
        app_key,
    );

    let credentials_configured = match (active_id.as_deref(), active_password.as_deref()) {
        (Some(id), Some(password)) => has_non_empty(Some(id)) && has_non_empty(Some(password)),
        (None, None) if sandbox == environment_flag(environment, "SSLCOMMERZ_SANDBOX", true) => {
            let legacy_id = setting_or_environment(settings, environment, "sslcommerz_store_id", "SSLCOMMERZ_STORE_ID");
            let legacy_password = secret_setting_or_environment(
                settings,
                environment,
                "sslcommerz_store_password",
                "SSLCOMMERZ_STORE_PASSWORD",
                app_key,
            );
            has_non_empty(legacy_id.as_deref()) && has_non_empty(legacy_password.as_deref())
        }
        _ => false,
    };

    PaymentMethodsPayload {
        sslcommerz: SslcommerzPublicStatus {
            enabled: enabled_flag && credentials_configured,
            sandbox,
            currency: "BDT",
        },
        default_gateway: "sslcommerz",
        currency: "BDT",
        country: "BD",
        timezone,
    }
}

#[cfg(test)]
mod tests {
    use std::collections::HashMap;

    use super::{
        ActiveTax, PayPerViewContent, PlanRecord, build_payment_methods, calculate_pay_per_view_total, map_plan,
        parse_content_id,
    };
    use aes::Aes256;
    use aes::cipher::{BlockModeEncrypt, KeyIvInit, block_padding::Pkcs7};
    use base64::Engine;
    use base64::engine::general_purpose::STANDARD;
    use hmac::{Hmac, Mac};
    use serde_json::json;
    use sha2::Sha256;

    fn encrypted_setting(value: &str, key: &[u8], iv: &[u8]) -> String {
        let mut ciphertext = vec![0; value.len() + 16];
        ciphertext[..value.len()].copy_from_slice(value.as_bytes());
        let ciphertext = cbc::Encryptor::<Aes256>::new_from_slices(key, iv)
            .unwrap()
            .encrypt_padded::<Pkcs7>(&mut ciphertext, value.len())
            .unwrap();
        let iv = STANDARD.encode(iv);
        let value = STANDARD.encode(ciphertext);
        let mut mac = <Hmac<Sha256> as hmac::digest::KeyInit>::new_from_slice(key).unwrap();
        mac.update(iv.as_bytes());
        mac.update(value.as_bytes());
        STANDARD.encode(
            json!({"iv": iv, "value": value, "mac": hex::encode(mac.finalize().into_bytes()), "tag": ""}).to_string(),
        )
    }

    #[test]
    fn payment_methods_only_exposes_sslcommerz_booleans_and_no_secrets() {
        let key = [7_u8; 32];
        let app_key = format!("base64:{}", STANDARD.encode(key));
        let mut settings = HashMap::new();
        settings.insert("sslcommerz_payment_method".into(), Some("1".into()));
        settings.insert("sslcommerz_sandbox".into(), Some("1".into()));
        settings.insert("sslcommerz_sandbox_store_id".into(), Some("secret_store_id".into()));
        settings.insert(
            "sslcommerz_sandbox_store_password".into(),
            Some(encrypted_setting("secret_password", &key, &[3_u8; 16])),
        );

        let payload = build_payment_methods(&settings, &HashMap::new(), "Asia/Dhaka".into(), Some(&app_key));
        let serialized = serde_json::to_string(&payload).unwrap();
        assert!(!serialized.contains("secret_store_id"));
        assert!(!serialized.contains("secret_password"));

        let json = serde_json::to_value(payload).unwrap();
        assert_eq!(json["sslcommerz"]["enabled"], true);
        assert_eq!(json["sslcommerz"]["sandbox"], true);
        assert_eq!(json["default_gateway"], "sslcommerz");
        assert_eq!(json["currency"], "BDT");
        assert_eq!(json["timezone"], "Asia/Dhaka");
    }

    #[test]
    fn payment_methods_reports_disabled_when_credentials_are_missing() {
        let mut settings = HashMap::new();
        settings.insert("sslcommerz_payment_method".into(), Some("1".into()));
        let payload = build_payment_methods(&settings, &HashMap::new(), "Asia/Dhaka".into(), None);
        assert!(!payload.sslcommerz.enabled);
    }

    #[test]
    fn payment_methods_fail_closed_for_encrypted_credentials_with_wrong_app_key() {
        let key = [7_u8; 32];
        let mut settings = HashMap::new();
        settings.insert("sslcommerz_payment_method".into(), Some("1".into()));
        settings.insert("sslcommerz_sandbox".into(), Some("1".into()));
        settings.insert("sslcommerz_sandbox_store_id".into(), Some("merchant".into()));
        settings.insert(
            "sslcommerz_sandbox_store_password".into(),
            Some(encrypted_setting("secret_password", &key, &[3_u8; 16])),
        );
        let wrong_key = format!("base64:{}", STANDARD.encode([8_u8; 32]));

        let payload = build_payment_methods(&settings, &HashMap::new(), "Asia/Dhaka".into(), Some(&wrong_key));

        assert!(!payload.sslcommerz.enabled);
    }

    #[test]
    fn payment_methods_resolve_environment_fallbacks_without_returning_credentials() {
        let settings = HashMap::new();
        let environment = HashMap::from([
            ("SSLCOMMERZ_ENABLED".into(), "true".into()),
            ("SSLCOMMERZ_SANDBOX".into(), "false".into()),
            ("SSLCOMMERZ_LIVE_STORE_ID".into(), "live-store".into()),
            ("SSLCOMMERZ_LIVE_STORE_PASSWORD".into(), "live-secret".into()),
        ]);

        let payload = build_payment_methods(&settings, &environment, "Asia/Dhaka".into(), None);
        let json = serde_json::to_value(payload).unwrap();
        assert_eq!(json["sslcommerz"]["enabled"], true);
        assert_eq!(json["sslcommerz"]["sandbox"], false);
        assert!(!json.to_string().contains("live-store"));
        assert!(!json.to_string().contains("live-secret"));
    }

    #[test]
    fn pay_per_view_price_applies_each_active_tax_and_uses_php_defaults() {
        let content = PayPerViewContent {
            content_id: "0194a91b-2fe4-7d1c-a152-1ed811872153".into(),
            name: Some("A Film".into()),
            name_bn: None,
            price: Some(10.0),
            available_for: None,
            access_duration: Some(5),
        };
        let taxes = vec![
            ActiveTax {
                title: Some("VAT".into()),
                tax_type: Some("percent".into()),
                value: Some(7.5),
            },
            ActiveTax {
                title: Some("Service".into()),
                tax_type: Some("fixed".into()),
                value: Some(1.25),
            },
        ];

        let result = calculate_pay_per_view_total(&content, "movie", "A Film", "bdt", taxes);
        assert_eq!(result["content_id"], content.content_id);
        assert_eq!(result["discount_amount"], 0.0);
        assert_eq!(result["available_for_days"], 2);
        assert_eq!(result["access_duration_days"], 5);
        assert_eq!(result["total_tax"], 2.0);
        assert_eq!(result["total_amount"], 12.0);
        assert_eq!(result["currency"], "bdt");
    }

    #[test]
    fn pay_per_view_ids_accept_numeric_and_uuid_catalog_identifiers() {
        let uuid = json!("0194a91b-2fe4-7d1c-a152-1ed811872153");
        for content_type in ["movie", "tvshow", "episode", "season", "video"] {
            assert_eq!(
                parse_content_id(&uuid, content_type).as_deref(),
                Some("0194a91b-2fe4-7d1c-a152-1ed811872153")
            );
            assert_eq!(parse_content_id(&json!(27), content_type).as_deref(), Some("27"));
        }
        assert!(parse_content_id(&json!(0), "movie").is_none());
        assert!(parse_content_id(&json!("not-an-id"), "movie").is_none());
        assert!(parse_content_id(&json!(27), "unknown").is_none());
    }

    #[test]
    fn plan_mapping_strips_html_and_resolves_bangla_name() {
        let item = map_plan(
            PlanRecord {
                id: 3,
                public_id: Some("01a25c18-d790-7424-afbc-df0d16e7f515".into()),
                name: "Standard Monthly".into(),
                name_translations: Some("{\"en\":\"Standard Monthly\",\"bn\":\"স্ট্যান্ডার্ড মাসিক\"}".into()),
                identifier: Some("standard_monthly".into()),
                price: Some(299.0),
                discount: Some(0),
                discount_percentage: Some(0.0),
                total_price: Some(299.0),
                level: Some(2),
                duration: Some("month".into()),
                duration_value: Some(1),
                trial_days: Some(7),
                description: Some("<p>HD streaming</p>".into()),
                android_identifier: None,
                apple_identifier: None,
            },
            Vec::new(),
            "bn",
        );

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["localized_name"], "স্ট্যান্ডার্ড মাসিক");
        assert_eq!(json["description"], "HD streaming");
        assert_eq!(json["currency"], "BDT");
        assert_eq!(json["trial_days"], 7);
    }
}
