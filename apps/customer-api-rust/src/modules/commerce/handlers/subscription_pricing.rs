use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use uuid::Uuid;

use crate::modules::authentication::resolve_authenticated_customer;

use super::trial_eligibility;

#[laravel::input]
#[derive(Default)]
struct CalculatePriceInput {
    plan_id: Option<Value>,
    coupon_code: Option<Value>,
    coupon_id: Option<Value>,
}

#[derive(db::FromRow)]
struct PlanPrice {
    id: i64,
    public_id: Option<String>,
    name: String,
    status: i64,
    price: Option<f64>,
    discount_percentage: Option<f64>,
    trial_days: Option<i64>,
}

#[derive(db::FromRow)]
struct RegionalPrice {
    currency_code: String,
    amount: f64,
}

#[derive(db::FromRow)]
struct CurrencyInfo {
    currency_code: Option<String>,
    no_of_decimal: Option<i64>,
}

#[derive(db::FromRow)]
struct ActiveTax {
    title: Option<String>,
    tax_type: Option<String>,
    value: Option<f64>,
}

#[derive(db::FromRow)]
struct ActiveCoupon {
    id: i64,
    code: String,
    discount: f64,
    discount_type: String,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
}

/// Resolve subscription pricing entirely from server-side plan, coupon, tax, and currency data.
pub async fn calculate(request: Request) -> laravel::Result<Response> {
    let input: CalculatePriceInput = request.parse()?;
    let Some(raw_plan_id) = input.plan_id.as_ref() else {
        return Ok(validation_error("plan_id", "The plan id field is required."));
    };
    let Some(identifier) = parse_plan_identifier(raw_plan_id) else {
        return Ok(validation_error("plan_id", "The selected plan id is invalid."));
    };
    let coupon_code = match input.coupon_code.as_ref() {
        Some(Value::String(code)) if !code.trim().is_empty() => Some(code.trim().to_owned()),
        Some(Value::Null) | None => None,
        Some(Value::String(_)) => None,
        Some(_) => return Ok(validation_error("coupon_code", "The coupon code must be a string.")),
    };
    let coupon_id = match input.coupon_id.as_ref() {
        Some(Value::Null) | None => None,
        Some(Value::String(value)) if value.trim().is_empty() => None,
        Some(value) => match positive_integer(value) {
            Some(id) => Some(id),
            None => return Ok(validation_error("coupon_id", "The coupon id must be an integer.")),
        },
    };
    let user_id = resolve_authenticated_customer(&request).await?;
    let quote = match quote_for_checkout(&identifier, coupon_code.as_deref(), coupon_id, user_id, &request).await? {
        Ok(quote) => quote,
        Err(response) => return Ok(response),
    };
    Ok(Json(json!({ "status": true, "message": "Price calculated successfully", "data": quote })).into_response())
}

/// Recalculate a subscription quote from authoritative database data so
/// checkout and the public pricing endpoint cannot drift apart.
pub async fn quote_for_checkout(
    identifier: &str,
    coupon_code: Option<&str>,
    coupon_id: Option<i64>,
    user_id: Option<i64>,
    request: &Request,
) -> laravel::Result<Result<Value, Response>> {
    let Some(plan) = find_plan(identifier).await? else {
        return Ok(Err(validation_error("plan_id", "The selected plan id is invalid.")));
    };
    if plan.status != 1 {
        return Ok(Err(api_error(
            StatusCode::NOT_FOUND,
            "Selected plan is invalid or inactive.",
        )));
    }

    let default_currency = current_currency().await?;
    let regional_count = db::table("plan_regional_prices")
        .filter(col("plan_id").eq(plan.id))
        .count()
        .await?;
    let (original_price, currency, decimal_places, pricing_country, regional) = if regional_count > 0 {
        let Some(country) = trial_eligibility::trusted_country(request).await? else {
            return Ok(Err(validation_error(
                "pricing",
                "Regional pricing requires a trusted country signal from the configured edge.",
            )));
        };
        let regional_price: Option<RegionalPrice> = db::table("plan_regional_prices")
            .select(["currency_code", "amount"])
            .filter(col("plan_id").eq(plan.id))
            .filter(col("country_code").eq(country.as_str()))
            .first()
            .await?;
        let Some(regional_price) = regional_price else {
            return Ok(Err(validation_error(
                "pricing",
                "A price is not configured for this territory.",
            )));
        };
        let currency_info = currency_info(&regional_price.currency_code).await?;
        let Some((currency, decimal_places)) = currency_info else {
            return Ok(Err(validation_error(
                "pricing",
                "The configured regional currency precision is not supported by the payment providers.",
            )));
        };
        if decimal_places == 0 && regional_price.amount.fract() != 0.0 {
            return Ok(Err(validation_error(
                "pricing",
                "The configured regional price is invalid for its zero-decimal currency.",
            )));
        }
        (regional_price.amount, currency, decimal_places, Some(country), true)
    } else {
        let decimal_places = currency_info(&default_currency)
            .await?
            .map_or(2, |(_, decimals)| decimals);
        if !matches!(decimal_places, 0 | 2) {
            return Ok(Err(validation_error(
                "pricing",
                "The configured currency precision is not supported by the payment providers.",
            )));
        }
        let price = plan.price.unwrap_or(0.0);
        if decimal_places == 0 && price.fract() != 0.0 {
            return Ok(Err(validation_error(
                "pricing",
                "The plan price is invalid for the configured zero-decimal currency.",
            )));
        }
        (price, default_currency.clone(), decimal_places, None, false)
    };

    let mut base_after_plan_discount = original_price;
    let mut plan_discount_amount = 0.0;
    let plan_discount_percentage = plan.discount_percentage.unwrap_or(0.0);
    if plan_discount_percentage > 0.0 {
        plan_discount_amount = round_currency(original_price * plan_discount_percentage / 100.0, decimal_places);
        base_after_plan_discount = round_currency(original_price - plan_discount_amount, decimal_places);
    }

    let coupon = if coupon_code.is_some() || coupon_id.is_some() {
        find_active_coupon(coupon_code.as_deref(), coupon_id, plan.id).await?
    } else {
        None
    };
    if coupon.is_none() && coupon_code.is_some() {
        return Ok(Err(api_error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The provided coupon code is invalid or has expired.",
        )));
    }

    let mut coupon_discount_amount = 0.0;
    let mut coupon_payload = Value::Null;
    if let Some(coupon) = coupon {
        if coupon.discount_type == "fixed" && regional && currency != default_currency {
            return Ok(Err(api_error(
                StatusCode::UNPROCESSABLE_ENTITY,
                "Fixed-amount coupons are not configured for this regional currency.",
            )));
        }
        if !coupon_usage_available(&coupon, user_id).await? {
            return Ok(Err(api_error(
                StatusCode::UNPROCESSABLE_ENTITY,
                "This coupon has reached its redemption limit.",
            )));
        }
        coupon_discount_amount = match coupon.discount_type.as_str() {
            "fixed" => round_currency(base_after_plan_discount.min(coupon.discount), decimal_places),
            _ => round_currency(base_after_plan_discount * coupon.discount / 100.0, decimal_places),
        };
        coupon_payload = json!({
            "id": coupon.id,
            "coupon_code": coupon.code,
            "discount_type": coupon.discount_type,
            "discount": coupon.discount,
            "discount_amount": coupon_discount_amount,
        });
    }

    let subtotal = 0.0_f64.max(round_currency(
        base_after_plan_discount - coupon_discount_amount,
        decimal_places,
    ));
    let taxes: Vec<ActiveTax> = db::table("taxes")
        .select(["title", "type as tax_type", "value"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    if regional
        && currency != default_currency
        && taxes.iter().any(|tax| {
            tax.tax_type
                .as_deref()
                .is_some_and(|kind| kind.eq_ignore_ascii_case("fixed"))
        })
    {
        return Ok(Err(api_error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Fixed taxes are not configured for this regional currency.",
        )));
    }
    let mut total_tax = 0.0;
    let tax_breakdown: Vec<Value> = taxes
        .into_iter()
        .map(|tax| {
            let kind = tax.tax_type.unwrap_or_else(|| "percent".to_owned());
            let value = tax.value.unwrap_or(0.0);
            let amount = if kind.eq_ignore_ascii_case("fixed") {
                round_currency(value, decimal_places)
            } else {
                round_currency(subtotal * value / 100.0, decimal_places)
            };
            total_tax += amount;
            json!({ "title": tax.title, "type": kind, "value": tax.value, "tax_amount": amount })
        })
        .collect();
    let total_amount = round_currency(subtotal + total_tax, decimal_places);
    total_tax = round_currency(total_tax, decimal_places);

    let mut data = json!({
        "plan_id": plan.id,
        "public_id": plan.public_id,
        "plan_name": plan.name,
        "original_price": original_price,
        "pricing_country": pricing_country,
        "plan_discount_percentage": plan_discount_percentage,
        "plan_discount_amount": round_currency(plan_discount_amount, decimal_places),
        "price_after_plan_discount": round_currency(base_after_plan_discount, decimal_places),
        "coupon": coupon_payload,
        "coupon_discount_amount": round_currency(coupon_discount_amount, decimal_places),
        "subtotal": subtotal,
        "total_tax": total_tax,
        "taxes": tax_breakdown,
        "total_amount": total_amount,
        "currency": currency,
    });
    if let Some(user_id) = user_id {
        data["trial_eligibility"] = trial_eligibility::evaluate_for_checkout(
            plan.id,
            plan.price.unwrap_or(0.0),
            plan.trial_days.unwrap_or(0),
            user_id,
            request,
        )
        .await?;
    }

    Ok(Ok(data))
}

async fn find_plan(identifier: &str) -> laravel::Result<Option<PlanPrice>> {
    let query = db::table("plan").select([
        "id",
        "public_id",
        "name",
        "status",
        "price",
        "discount_percentage",
        "trial_days",
    ]);
    if let Ok(id) = identifier.parse::<i64>() {
        if id <= 0 {
            return Ok(None);
        }
        return query
            .filter(col("id").eq(id))
            .filter(col("deleted_at").is_null())
            .first()
            .await;
    }
    query
        .filter(col("public_id").eq(identifier))
        .filter(col("deleted_at").is_null())
        .first()
        .await
}

async fn current_currency() -> laravel::Result<String> {
    let current: Option<CurrencyInfo> = db::table("currencies")
        .select(["currency_code", "no_of_decimal"])
        .filter(col("deleted_at").is_null())
        .order_by(col("is_primary").desc())
        .order_by(col("id").asc())
        .first()
        .await?;
    Ok(current
        .and_then(|value| value.currency_code)
        .filter(|value| !value.trim().is_empty())
        .or_else(|| {
            std::env::var("SSLCOMMERZ_CURRENCY")
                .ok()
                .filter(|value| !value.trim().is_empty())
        })
        .unwrap_or_else(|| "BDT".to_owned())
        .to_ascii_uppercase())
}

async fn currency_info(code: &str) -> laravel::Result<Option<(String, i64)>> {
    let currency: Option<CurrencyInfo> = db::table("currencies")
        .select(["currency_code", "no_of_decimal"])
        .filter(col("deleted_at").is_null())
        .filter(col("currency_code").eq(code))
        .first()
        .await?;
    Ok(currency.and_then(|currency| {
        let code = currency.currency_code?;
        let decimals = currency.no_of_decimal?;
        Some((code.to_ascii_uppercase(), decimals))
    }))
}

async fn find_active_coupon(
    code: Option<&str>,
    id: Option<i64>,
    plan_id: i64,
) -> laravel::Result<Option<ActiveCoupon>> {
    let today = laravel::now().format("%Y-%m-%d").to_string();
    let mut query = db::table("coupons")
        .select([
            "id",
            "code",
            "discount",
            "discount_type",
            "max_redemptions",
            "per_user_limit",
        ])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("start_date").is_null() | col("start_date").le(today.clone()))
        .filter(col("expire_date").is_null() | col("expire_date").ge(today));
    if let Some(code) = code {
        query = query.filter(col("code").eq(code));
    } else if let Some(id) = id {
        query = query.filter(col("id").eq(id));
    } else {
        return Ok(None);
    }
    let coupon: Option<ActiveCoupon> = query.first().await?;
    let Some(coupon) = coupon else {
        return Ok(None);
    };
    let mapped = db::table("coupon_subscription_plan")
        .filter(col("coupon_id").eq(coupon.id))
        .filter(col("subscription_plan_id").eq(plan_id))
        .count()
        .await?
        > 0;
    Ok(mapped.then_some(coupon))
}

async fn coupon_usage_available(coupon: &ActiveCoupon, user_id: Option<i64>) -> laravel::Result<bool> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let redeemed = db::table("user_coupon_redeem")
        .filter(col("coupon_id").eq(coupon.id))
        .count()
        .await?;
    let pending = db::table("subscription_coupon_reservations")
        .filter(col("coupon_id").eq(coupon.id))
        .filter(col("status").eq("pending"))
        .filter(col("expires_at").gt(now.clone()))
        .count()
        .await?;
    if coupon
        .max_redemptions
        .is_some_and(|limit| redeemed + pending >= limit.max(0) as u64)
    {
        return Ok(false);
    }
    if let (Some(user_id), Some(limit)) = (user_id, coupon.per_user_limit) {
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
        if user_redeemed + user_pending >= limit.max(0) as u64 {
            return Ok(false);
        }
    }
    Ok(true)
}

pub(super) fn parse_plan_identifier(value: &Value) -> Option<String> {
    match value {
        Value::Number(_) => positive_integer(value).map(|id| id.to_string()),
        Value::String(value) => {
            let value = value.trim();
            if value.parse::<i64>().is_ok_and(|id| id > 0) || Uuid::parse_str(value).is_ok() {
                Some(value.to_owned())
            } else {
                None
            }
        }
        _ => None,
    }
}

fn positive_integer(value: &Value) -> Option<i64> {
    let value = match value {
        Value::Number(number) => number.as_i64()?,
        Value::String(value) => value.trim().parse::<i64>().ok()?,
        _ => return None,
    };
    (value > 0).then_some(value)
}

fn round_currency(value: f64, decimal_places: i64) -> f64 {
    let multiplier = if decimal_places == 0 { 1.0 } else { 100.0 };
    (value * multiplier).round() / multiplier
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

#[cfg(test)]
mod tests {
    use super::{parse_plan_identifier, positive_integer, round_currency};
    use serde_json::json;

    #[test]
    fn plan_identifier_accepts_numeric_ids_and_public_uuids_only() {
        assert_eq!(parse_plan_identifier(&json!(2)).as_deref(), Some("2"));
        assert_eq!(parse_plan_identifier(&json!("2")).as_deref(), Some("2"));
        assert_eq!(
            parse_plan_identifier(&json!("0194a91b-2fe4-7d1c-a152-1ed811872153")).as_deref(),
            Some("0194a91b-2fe4-7d1c-a152-1ed811872153")
        );
        assert!(parse_plan_identifier(&json!(0)).is_none());
        assert!(parse_plan_identifier(&json!("not-a-plan")).is_none());
    }

    #[test]
    fn integer_inputs_match_laravel_numeric_string_validation() {
        assert_eq!(positive_integer(&json!(5)), Some(5));
        assert_eq!(positive_integer(&json!("5")), Some(5));
        assert_eq!(positive_integer(&json!("5.5")), None);
        assert_eq!(positive_integer(&json!(0)), None);
    }

    #[test]
    fn currency_rounding_matches_laravel_round_for_supported_precisions() {
        assert_eq!(round_currency(12.345, 2), 12.35);
        assert_eq!(round_currency(12.5, 0), 13.0);
    }
}
