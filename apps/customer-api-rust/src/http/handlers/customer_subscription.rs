use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::resolve_authenticated_customer;

#[derive(db::FromRow)]
struct SubscriptionHistoryRow {
    id: i64,
    plan_id: Option<i64>,
    user_id: Option<i64>,
    start_date: Option<String>,
    end_date: Option<String>,
    status: Option<String>,
    is_trial: Option<i64>,
    is_manual: Option<i64>,
    amount: Option<f64>,
    discount_percentage: Option<f64>,
    tax_amount: Option<f64>,
    coupon_discount: Option<f64>,
    total_amount: Option<f64>,
    name: Option<String>,
    identifier: Option<String>,
    r#type: Option<String>,
    duration: Option<i64>,
    level: Option<i64>,
    plan_type: Option<String>,
    payment_id: Option<i64>,
    device_id: Option<String>,
    created_by: Option<i64>,
    updated_by: Option<i64>,
    deleted_by: Option<i64>,
    cancel_at_period_end: Option<i64>,
    cancelled_at: Option<String>,
    cancellation_reason: Option<String>,
    deleted_at: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

#[derive(db::FromRow)]
struct DateFormatSetting {
    val: Option<String>,
}

/// Return the legacy Flutter subscription-history collection, scoped to the
/// authenticated customer. PHP's endpoint ignores pagination parameters, so
/// this intentionally returns the full ordered history as well.
pub async fn history(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let format = db::table("settings")
        .select(["val"])
        .filter(col("name").eq("default_date_format"))
        .filter(col("datatype").eq("misc"))
        .first::<DateFormatSetting>()
        .await?
        .and_then(|setting| setting.val)
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| "Y-m-d".to_owned());

    let rows: Vec<SubscriptionHistoryRow> = db::table("subscriptions")
        .select([
            "id",
            "plan_id",
            "user_id",
            "start_date",
            "end_date",
            "status",
            "is_trial",
            "is_manual",
            "amount",
            "discount_percentage",
            "tax_amount",
            "coupon_discount",
            "total_amount",
            "name",
            "identifier",
            "type",
            "duration",
            "level",
            "plan_type",
            "payment_id",
            "device_id",
            "created_by",
            "updated_by",
            "deleted_by",
            "cancel_at_period_end",
            "cancelled_at",
            "cancellation_reason",
            "deleted_at",
            "created_at",
            "updated_at",
        ])
        .filter(col("user_id").eq(user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("created_at").desc())
        .get()
        .await?;

    let data = rows
        .into_iter()
        .map(|mut row| {
            row.start_date = row.start_date.map(|date| format_date(&date, &format));
            row.end_date = row.end_date.map(|date| format_date(&date, &format));
            let discount_amount = row.amount.unwrap_or_default() * row.discount_percentage.unwrap_or_default() / 100.0;
            json!({
                "id": row.id,
                "plan_id": row.plan_id,
                "user_id": row.user_id,
                "start_date": row.start_date,
                "end_date": row.end_date,
                "status": row.status,
                "is_trial": row.is_trial,
                "is_manual": row.is_manual,
                "amount": row.amount,
                "discount_percentage": row.discount_percentage,
                "discount_amount": discount_amount,
                "tax_amount": row.tax_amount,
                "coupon_discount": row.coupon_discount,
                "total_amount": row.total_amount,
                "name": row.name,
                "identifier": row.identifier,
                "type": row.r#type,
                "duration": row.duration,
                "level": row.level,
                "plan_type": row.plan_type,
                "payment_id": row.payment_id,
                "device_id": row.device_id,
                "created_by": row.created_by,
                "updated_by": row.updated_by,
                "deleted_by": row.deleted_by,
                "cancel_at_period_end": row.cancel_at_period_end,
                "cancelled_at": row.cancelled_at,
                "cancellation_reason": row.cancellation_reason,
                "deleted_at": row.deleted_at,
                "created_at": row.created_at,
                "updated_at": row.updated_at,
            })
        })
        .collect::<Vec<_>>();

    Ok(Json(json!({
        "status": true,
        "data": data,
        "message": "messages.user_subscribe_history"
    }))
    .into_response())
}

pub(super) fn format_date(value: &str, format: &str) -> String {
    let Some(date) = value.get(..10) else {
        return value.to_owned();
    };
    let mut parts = date.split('-');
    let (Some(year), Some(month), Some(day)) = (parts.next(), parts.next(), parts.next()) else {
        return value.to_owned();
    };
    let (Ok(year), Ok(month), Ok(day)) = (year.parse::<i32>(), month.parse::<usize>(), day.parse::<u32>()) else {
        return value.to_owned();
    };
    if !(1..=12).contains(&month) || !(1..=31).contains(&day) {
        return value.to_owned();
    }

    let months = [
        "January",
        "February",
        "March",
        "April",
        "May",
        "June",
        "July",
        "August",
        "September",
        "October",
        "November",
        "December",
    ];
    let weekdays = [
        "Sunday",
        "Monday",
        "Tuesday",
        "Wednesday",
        "Thursday",
        "Friday",
        "Saturday",
    ];
    let month_name = months[month - 1];
    let weekday = weekday_index(year, month as u32, day) as usize;
    let ordinal = match day % 100 {
        11..=13 => "th",
        _ => match day % 10 {
            1 => "st",
            2 => "nd",
            3 => "rd",
            _ => "th",
        },
    };

    let chars = format.chars().collect::<Vec<_>>();
    let mut output = String::with_capacity(format.len() + 8);
    let mut index = 0;
    while index < chars.len() {
        let token = chars[index];
        if token == 'j' && chars.get(index + 1) == Some(&'S') {
            output.push_str(&format!("{day}{ordinal}"));
            index += 2;
            continue;
        }
        match token {
            'Y' => output.push_str(&format!("{year:04}")),
            'm' => output.push_str(&format!("{month:02}")),
            'n' => output.push_str(&month.to_string()),
            'd' => output.push_str(&format!("{day:02}")),
            'j' => output.push_str(&day.to_string()),
            'F' => output.push_str(month_name),
            'M' => output.push_str(&month_name[..3]),
            'l' => output.push_str(weekdays[weekday]),
            'D' => output.push_str(&weekdays[weekday][..3]),
            _ => output.push(token),
        }
        index += 1;
    }
    output
}

fn weekday_index(year: i32, month: u32, day: u32) -> u32 {
    // Zeller's congruence, normalized to Sunday = 0.
    let (year, month) = if month < 3 {
        (year - 1, month + 12)
    } else {
        (year, month)
    };
    let k = year.rem_euclid(100);
    let j = year.div_euclid(100);
    ((day as i32 + (13 * (month as i32 + 1)) / 5 + k + k / 4 + j / 4 + 5 * j).rem_euclid(7) + 6).rem_euclid(7) as u32
}

/// Preserve the legacy Flutter endpoint's payment-safety response. PHP no
/// longer accepts client-recorded subscription payments; checkout must use a
/// verified provider flow instead.
pub async fn save_subscription_details(request: Request) -> laravel::Result<Response> {
    let Some(_user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    Ok((
        StatusCode::GONE,
        Json(json!({
            "status": false,
            "message": "Direct client payment recording is no longer supported."
        })),
    )
        .into_response())
}

/// Preserve the legacy Flutter PPV endpoint's payment-safety response. PHP
/// intentionally leaves this compatibility route public, but it no longer
/// accepts client-recorded payments.
pub async fn save_pay_per_view_details(_request: Request) -> laravel::Result<Response> {
    Ok((
        StatusCode::GONE,
        Json(json!({
            "status": false,
            "message": "Direct client payment recording is no longer supported."
        })),
    )
        .into_response())
}

#[derive(db::FromRow)]
struct ActiveSubscription {
    id: i64,
    plan_id: Option<i64>,
    user_id: Option<i64>,
    start_date: Option<String>,
    end_date: Option<String>,
    status: Option<String>,
    amount: Option<f64>,
    discount_percentage: Option<f64>,
    tax_amount: Option<f64>,
    total_amount: Option<f64>,
    name: Option<String>,
    identifier: Option<String>,
    r#type: Option<String>,
    duration: Option<i64>,
    level: Option<i64>,
    plan_type: Option<String>,
    payment_id: Option<i64>,
    device_id: Option<String>,
    coupon_discount: Option<f64>,
    is_trial: Option<i64>,
    is_manual: Option<i64>,
    cancel_at_period_end: Option<i64>,
    cancelled_at: Option<String>,
    cancellation_reason: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
    days_left: i64,
    is_expired: i64,
}

#[derive(db::FromRow)]
struct Plan {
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
struct Limitation {
    id: i64,
    planlimitation_id: Option<i64>,
    limitation_data_slug: Option<String>,
    limitation_value: Option<i64>,
    limit_value: Option<String>,
    limitation_title: Option<String>,
    status: Option<i64>,
}

#[derive(db::FromRow)]
struct SubscriptionTransaction {
    id: i64,
    subscriptions_id: Option<i64>,
    user_id: Option<i64>,
    amount: Option<f64>,
    payment_type: Option<String>,
    payment_status: Option<String>,
    transaction_id: Option<String>,
    tax_data: Option<String>,
    other_transactions_details: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

/// Return the current authenticated customer's active subscription snapshot.
pub async fn current(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let subscription: Option<ActiveSubscription> = db::table("subscriptions")
        .select([
            "id",
            "plan_id",
            "user_id",
            "start_date",
            "end_date",
            "status",
            "amount",
            "discount_percentage",
            "tax_amount",
            "total_amount",
            "name",
            "identifier",
            "type",
            "duration",
            "level",
            "plan_type",
            "payment_id",
            "device_id",
            "coupon_discount",
            "is_trial",
            "is_manual",
            "cancel_at_period_end",
            "cancelled_at",
            "cancellation_reason",
            "created_at",
            "updated_at",
            "GREATEST(CEIL(TIMESTAMPDIFF(HOUR, NOW(), end_date) / 24), 0) as days_left",
            "IF(end_date IS NOT NULL AND end_date < NOW(), 1, 0) as is_expired",
        ])
        .filter(col("user_id").eq(user_id))
        .filter(col("status").eq("active"))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .first()
        .await?;

    let Some(subscription) = subscription else {
        return Ok(Json(json!({
            "status": true,
            "message": "No active subscription found.",
            "data": { "has_active_subscription": false, "subscription": null }
        }))
        .into_response());
    };

    let plan = if let Some(plan_id) = subscription.plan_id {
        db::table("plan")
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
            .first::<Plan>()
            .await?
    } else {
        None
    };

    let locale = request
        .header("app-locale")
        .or_else(|| request.header("global-localization"))
        .or_else(|| request.header("x-locale"))
        .or_else(|| request.header("accept-language"))
        .unwrap_or("en")
        .to_ascii_lowercase();
    let locale = if locale.starts_with("bn") { "bn" } else { "en" };

    let plan = if let Some(plan) = plan {
        let rows: Vec<Limitation> = db::table("planlimitation_mapping as mapping")
            .left_join(
                "planlimitation as limitation",
                col("limitation.id").eq(col("mapping.planlimitation_id")),
            )
            .select([
                "mapping.id",
                "mapping.planlimitation_id",
                "mapping.limitation_value",
                "mapping.limit as limit_value",
                "limitation.title as limitation_title",
                "limitation.slug as limitation_data_slug",
                "limitation.status as status",
            ])
            .filter(col("mapping.plan_id").eq(plan.id))
            .filter(col("mapping.deleted_at").is_null())
            .order_by(col("mapping.id").asc())
            .get()
            .await?;
        Some(map_plan(plan, rows, locale))
    } else {
        None
    };

    let transaction: Option<SubscriptionTransaction> = db::table("subscriptions_transactions")
        .select([
            "id",
            "subscriptions_id",
            "user_id",
            "amount",
            "payment_type",
            "payment_status",
            "transaction_id",
            "tax_data",
            "other_transactions_details",
            "created_at",
            "updated_at",
        ])
        .filter(col("subscriptions_id").eq(subscription.id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .first()
        .await?;

    let days_left = subscription.days_left;
    let is_expired = subscription.is_expired != 0;
    let subscription = map_subscription(subscription, plan, transaction);
    Ok(Json(json!({
        "status": true,
        "message": "Active subscription retrieved successfully.",
        "data": {
            "has_active_subscription": true,
            "days_left": days_left,
            "is_expired": is_expired,
            "subscription": subscription,
        }
    }))
    .into_response())
}

fn map_subscription(
    record: ActiveSubscription,
    plan: Option<Value>,
    transaction: Option<SubscriptionTransaction>,
) -> Value {
    json!({
        "id": record.id,
        "plan_id": record.plan_id,
        "user_id": record.user_id,
        "start_date": record.start_date,
        "end_date": record.end_date,
        "status": record.status,
        "amount": record.amount,
        "discount_percentage": record.discount_percentage,
        "tax_amount": record.tax_amount,
        "total_amount": record.total_amount,
        "name": record.name,
        "identifier": record.identifier,
        "type": record.r#type,
        "duration": record.duration,
        "level": record.level,
        "plan_type": record.plan_type,
        "payment_id": record.payment_id,
        "device_id": record.device_id,
        "coupon_discount": record.coupon_discount,
        "is_trial": record.is_trial,
        "is_manual": record.is_manual,
        "cancel_at_period_end": record.cancel_at_period_end,
        "cancelled_at": record.cancelled_at,
        "cancellation_reason": record.cancellation_reason,
        "created_at": record.created_at,
        "updated_at": record.updated_at,
        "discount_amount": record.amount.zip(record.discount_percentage).map(|(amount, percentage)| amount * percentage / 100.0),
        "plan": plan,
        "subscription_transaction": transaction.map(|tx| json!({
            "id": tx.id,
            "subscriptions_id": tx.subscriptions_id,
            "user_id": tx.user_id,
            "amount": tx.amount,
            "payment_type": tx.payment_type,
            "payment_status": tx.payment_status,
            "transaction_id": tx.transaction_id,
            "tax_data": tx.tax_data,
            "other_transactions_details": tx.other_transactions_details,
            "created_at": tx.created_at,
            "updated_at": tx.updated_at,
        })),
    })
}

fn map_plan(plan: Plan, limitations: Vec<Limitation>, locale: &str) -> Value {
    let translations = plan
        .name_translations
        .as_deref()
        .and_then(|json| serde_json::from_str::<Value>(json).ok())
        .unwrap_or_else(|| json!({}));
    let localized_name = translations
        .get(locale)
        .and_then(Value::as_str)
        .filter(|name| !name.trim().is_empty())
        .unwrap_or(&plan.name);
    let plan_type = limitations
        .into_iter()
        .map(|row| {
            let slug = row.limitation_data_slug.as_deref();
            let message = match slug {
                Some("video-cast") => Some(if row.limitation_value.unwrap_or(0) != 0 {
                    "Cast videos to your TV with ease."
                } else {
                    "Video casting is not available with this plan."
                }),
                Some("ads") => Some(if row.limitation_value.unwrap_or(0) != 0 {
                    "This plan includes ads."
                } else {
                    "Ad-free streaming with this plan."
                }),
                Some("device-limit") => Some(if row.limitation_value.unwrap_or(0) != 0 {
                    "Stream on supported devices simultaneously."
                } else {
                    "This plan can only be used on one device."
                }),
                Some("download-status") => Some(if row.limitation_value.unwrap_or(0) != 0 {
                    "Enjoy unlimited downloads with this plan."
                } else {
                    "Download feature is not available with this plan."
                }),
                _ => None,
            };
            let limit = if matches!(slug, Some("device-limit" | "profile-limit")) {
                row.limit_value.map(|value| json!({ "value": value }))
            } else {
                row.limit_value
                    .as_deref()
                    .and_then(|value| serde_json::from_str::<Value>(value).ok())
            };
            json!({
                "id": row.id,
                "planlimitation_id": row.planlimitation_id,
                "limitation_title": row.limitation_title,
                "limitation_value": row.limitation_value,
                "limit": limit,
                "slug": row.limitation_data_slug,
                "status": row.status,
                "message": message,
            })
        })
        .collect::<Vec<_>>();
    json!({
        "id": plan.id,
        "public_id": plan.public_id,
        "name": plan.name,
        "name_translations": translations,
        "localized_name": localized_name,
        "identifier": plan.identifier,
        "price": plan.price,
        "discount": plan.discount,
        "discount_percentage": plan.discount_percentage.unwrap_or(0.0),
        "total_price": plan.total_price,
        "level": plan.level,
        "duration": plan.duration,
        "duration_value": plan.duration_value,
        "trial_days": plan.trial_days.unwrap_or(0),
        "description": ammonia::Builder::new().tags(std::collections::HashSet::new()).clean(plan.description.as_deref().unwrap_or("")).to_string(),
        "plan_type": plan_type,
        "android_identifier": plan.android_identifier,
        "apple_identifier": plan.apple_identifier,
    })
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod history_tests {
    use super::format_date;

    #[test]
    fn formats_subscription_dates_with_supported_php_date_tokens() {
        assert_eq!(format_date("2026-12-14 09:12:00", "Y-m-d"), "2026-12-14");
        assert_eq!(format_date("2026-12-14", "d/m/Y"), "14/12/2026");
        assert_eq!(format_date("2026-12-14", "jS M Y"), "14th Dec 2026");
        assert_eq!(format_date("2026-12-14", "l, F j, Y"), "Monday, December 14, 2026");
        assert_eq!(format_date("invalid", "Y-m-d"), "invalid");
    }
}
