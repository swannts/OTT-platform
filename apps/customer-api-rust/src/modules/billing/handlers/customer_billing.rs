use std::collections::{HashMap, HashSet};

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::modules::authentication::resolve_authenticated_customer;
use crate::modules::authentication::resolve_customer_viewer;

#[laravel::query]
pub struct RentalHistoryFilters {
    pub per_page: Option<String>,
    pub page: Option<String>,
}

#[derive(db::FromRow)]
struct VerifiedPayment {
    id: i64,
    gateway: String,
    provider_reference: String,
    fulfillment_id: Option<i64>,
    amount_minor: i64,
    currency: String,
}

#[derive(db::FromRow)]
struct Subscription {
    id: i64,
    plan_id: Option<i64>,
    name: Option<String>,
    total_amount: Option<f64>,
    status: Option<String>,
    start_date: Option<String>,
    end_date: Option<String>,
}

#[derive(db::FromRow)]
struct Transaction {
    id: i64,
    subscriptions_id: Option<i64>,
    amount: Option<f64>,
    currency_code: Option<String>,
    payment_type: Option<String>,
    payment_status: Option<String>,
    transaction_id: Option<String>,
    created_at: Option<String>,
}

#[derive(db::FromRow)]
struct Period {
    verified_payment_id: i64,
    period_start_at: Option<String>,
    period_end_at: Option<String>,
}

#[derive(db::FromRow)]
struct RefundedPayment {
    verified_payment_id: i64,
}

#[derive(db::FromRow)]
struct PlanName {
    id: i64,
    name: String,
}

#[derive(db::FromRow)]
struct ContentPayment {
    id: i64,
    amount: Option<f64>,
    payment_type: Option<String>,
    created_at: Option<String>,
    content_name: Option<String>,
}

#[derive(db::FromRow)]
struct Currency {
    currency_code: Option<String>,
}

#[derive(db::FromRow)]
struct RentalHistoryRow {
    id: i64,
    created_at: Option<String>,
    view_expiry_date: Option<String>,
    content_price: Option<f64>,
    discount_percentage: Option<f64>,
    price: Option<f64>,
    r#type: String,
    movie_name: Option<String>,
    movie_deleted_at: Option<String>,
    episode_name: Option<String>,
    episode_deleted_at: Option<String>,
    video_name: Option<String>,
    video_deleted_at: Option<String>,
}

#[derive(db::FromRow)]
struct DateTimeSetting {
    name: String,
    val: Option<String>,
}

/// Return the Flutter PPV rental history resource and paginator, matching
/// PHP's authenticated transaction-history endpoint.
pub async fn rental_history(
    Query(filters): Query<RentalHistoryFilters>,
    request: Request,
) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let per_page = match filters.per_page.as_deref() {
        Some(value) => match value.parse::<u64>() {
            Ok(value) if value > 0 => value.clamp(1, 100),
            _ => {
                return Ok(validation_error(
                    "per_page",
                    "The per page value must be a positive integer.",
                ));
            }
        },
        None => 10,
    };
    let page = filters
        .page
        .as_deref()
        .and_then(|value| value.parse::<u64>().ok())
        .filter(|value| *value > 0)
        .unwrap_or(1);

    let mut date_format = "Y-m-d".to_owned();
    let mut time_format = "h:i A".to_owned();
    let formats: Vec<DateTimeSetting> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(vec!["default_date_format", "default_time_format"]))
        .get()
        .await?;
    for setting in formats {
        match setting.name.as_str() {
            "default_date_format" => {
                date_format = setting
                    .val
                    .filter(|value| !value.trim().is_empty())
                    .unwrap_or(date_format);
            }
            "default_time_format" => {
                time_format = setting
                    .val
                    .filter(|value| !value.trim().is_empty())
                    .unwrap_or(time_format);
            }
            _ => {}
        }
    }

    let page_data = db::table("pay_per_views as rental")
        .select([
            "rental.id",
            "rental.created_at",
            "rental.view_expiry_date",
            "rental.content_price",
            "rental.discount_percentage",
            "rental.price",
            "rental.type",
            "movie.name as movie_name",
            "episode.name as episode_name",
            "video.name as video_name",
            "movie.deleted_at as movie_deleted_at",
            "episode.deleted_at as episode_deleted_at",
            "video.deleted_at as video_deleted_at",
        ])
        .left_join("entertainments as movie", col("movie.id").eq(col("rental.movie_id")))
        .left_join("episodes as episode", col("episode.id").eq(col("rental.movie_id")))
        .left_join("videos as video", col("video.id").eq(col("rental.movie_id")))
        .filter(col("rental.user_id").eq(viewer.user_id))
        .order_by(col("rental.created_at").desc())
        .paginate::<RentalHistoryRow>(per_page)
        .page(page)
        .await?;
    let current_page = page_data.current_page();
    let total = page_data.total();
    let last_page = page_data.last_page();
    let items = page_data.into_items();
    let from = if items.is_empty() {
        None
    } else {
        Some((current_page - 1) * per_page + 1)
    };
    let to = from.map(|value| value + items.len() as u64 - 1);
    let data = items
        .into_iter()
        .map(|row| {
            let (name, kind) = match row.r#type.as_str() {
                "movie" => (
                    row.movie_name
                        .filter(|_| row.movie_deleted_at.is_none())
                        .unwrap_or_else(|| "N/A".to_owned()),
                    "Movie",
                ),
                "episode" => (
                    row.episode_name
                        .filter(|_| row.episode_deleted_at.is_none())
                        .unwrap_or_else(|| "N/A".to_owned()),
                    "Episode",
                ),
                "video" => (
                    row.video_name
                        .filter(|_| row.video_deleted_at.is_none())
                        .unwrap_or_else(|| "N/A".to_owned()),
                    "Video",
                ),
                _ => ("N/A".to_owned(), "N/A"),
            };
            let date = row
                .created_at
                .as_deref()
                .map(|value| format_datetime(value, &date_format, &time_format));
            let expiry = row
                .view_expiry_date
                .as_deref()
                .map(|value| {
                    crate::modules::commerce::handlers::customer_subscription::format_date(value, &date_format)
                })
                .unwrap_or_else(|| "N/A".to_owned());
            json!({
                "id": row.id,
                "date": date,
                "name": name,
                "type": kind,
                "expire_date": expiry,
                "amount": row.content_price.unwrap_or_default(),
                "discount": row.discount_percentage.unwrap_or_default(),
                "total": row.price.unwrap_or_default(),
            })
        })
        .collect::<Vec<_>>();

    Ok(Json(json!({
        "status": true,
        "data": data,
        "pagination": {
            "total": total,
            "per_page": per_page,
            "current_page": current_page,
            "last_page": last_page,
            "from": from,
            "to": to,
        }
    }))
    .into_response())
}

fn format_datetime(value: &str, date_format: &str, time_format: &str) -> String {
    let date = crate::modules::commerce::handlers::customer_subscription::format_date(value, date_format);
    let time_part = value.split_once(' ').map(|(_, time)| time).unwrap_or("");
    let mut parts = time_part.split(':');
    let (Some(hour), Some(minute)) = (parts.next(), parts.next()) else {
        return value.to_owned();
    };
    let (Ok(hour), Ok(minute)) = (hour.parse::<u32>(), minute.parse::<u32>()) else {
        return value.to_owned();
    };
    let second = parts
        .next()
        .and_then(|value| value.get(..2))
        .and_then(|value| value.parse::<u32>().ok())
        .unwrap_or(0);
    if hour > 23 || minute > 59 || second > 59 {
        return value.to_owned();
    }
    let hour12 = match hour % 12 {
        0 => 12,
        value => value,
    };
    let chars = time_format.chars().collect::<Vec<_>>();
    let mut formatted = String::with_capacity(time_format.len() + 4);
    let mut index = 0;
    while index < chars.len() {
        match chars[index] {
            'H' => formatted.push_str(&format!("{hour:02}")),
            'G' => formatted.push_str(&hour.to_string()),
            'h' => formatted.push_str(&format!("{hour12:02}")),
            'g' => formatted.push_str(&hour12.to_string()),
            'i' => formatted.push_str(&format!("{minute:02}")),
            's' => formatted.push_str(&format!("{second:02}")),
            'A' => formatted.push_str(if hour < 12 { "AM" } else { "PM" }),
            'a' => formatted.push_str(if hour < 12 { "am" } else { "pm" }),
            token => formatted.push(token),
        }
        index += 1;
    }
    format!("{date} {formatted}")
}

/// Return subscription and pay-per-view history for the authenticated customer.
pub async fn history(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let default_currency = configured_currency().await?;

    let payments: Vec<VerifiedPayment> = db::table("verified_payments")
        .select([
            "id",
            "gateway",
            "provider_reference",
            "fulfillment_id",
            "amount_minor",
            "currency",
        ])
        .filter(col("user_id").eq(user_id))
        .filter(col("purchase_type").eq("subscription"))
        .filter(col("fulfilled_at").is_not_null())
        .order_by(col("id").desc())
        .get()
        .await?;
    let verified_keys: HashSet<(String, String)> = payments
        .iter()
        .map(|payment| (payment.gateway.clone(), payment.provider_reference.clone()))
        .collect();

    let transaction_rows: Vec<Transaction> = db::table("subscriptions_transactions")
        .select([
            "id",
            "subscriptions_id",
            "amount",
            "currency_code",
            "payment_type",
            "payment_status",
            "transaction_id",
            "created_at",
        ])
        .filter(col("user_id").eq(user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .get()
        .await?;
    let subscriptions: Vec<Subscription> = db::table("subscriptions")
        .select([
            "id",
            "plan_id",
            "name",
            "total_amount",
            "status",
            "start_date",
            "end_date",
        ])
        .filter(col("user_id").eq(user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .get()
        .await?;
    let subscriptions_by_id: HashMap<i64, Subscription> = subscriptions.into_iter().map(|sub| (sub.id, sub)).collect();
    let plan_ids: Vec<i64> = subscriptions_by_id.values().filter_map(|sub| sub.plan_id).collect();
    let mut plan_names = HashMap::new();
    if !plan_ids.is_empty() {
        let plans: Vec<PlanName> = db::table("plan")
            .select(["id", "name"])
            .filter(col("id").is_in(plan_ids))
            .filter(col("deleted_at").is_null())
            .get()
            .await?;
        plan_names.extend(plans.into_iter().map(|plan| (plan.id, plan.name)));
    }
    let payment_ids: Vec<i64> = payments.iter().map(|payment| payment.id).collect();
    let mut periods_by_payment = HashMap::new();
    let mut refunded_payment_ids = HashSet::new();
    if !payment_ids.is_empty() {
        let periods: Vec<Period> = db::table("subscription_entitlement_periods")
            .select(["verified_payment_id", "period_start_at", "period_end_at"])
            .filter(col("verified_payment_id").is_in(payment_ids.clone()))
            .get()
            .await?;
        periods_by_payment.extend(periods.into_iter().map(|period| (period.verified_payment_id, period)));
        let refunds: Vec<RefundedPayment> = db::table("refund_requests")
            .select(["verified_payment_id"])
            .filter(col("verified_payment_id").is_in(payment_ids))
            .filter(col("status").eq("succeeded"))
            .get()
            .await?;
        refunded_payment_ids.extend(refunds.into_iter().map(|refund| refund.verified_payment_id));
    }
    let mut subscription_transactions = Vec::new();
    for payment in payments {
        let Some(subscription_id) = payment.fulfillment_id else {
            continue;
        };
        let Some(subscription) = subscriptions_by_id.get(&subscription_id) else {
            continue;
        };
        let transaction = transaction_rows.iter().find(|transaction| {
            transaction.transaction_id.as_deref() == Some(payment.provider_reference.as_str())
                && transaction.payment_type.as_deref() == Some(payment.gateway.as_str())
        });
        let period = periods_by_payment.get(&payment.id);
        let refunded = refunded_payment_ids.contains(&payment.id);
        let plan_name = plan_name(subscription, &plan_names);
        let period_start = period.and_then(|period| period.period_start_at.clone());
        let period_end = period.and_then(|period| period.period_end_at.clone());
        subscription_transactions.push(json!({
            "id": format!("payment-{}", payment.id),
            "type": "subscription",
            "plan_name": plan_name,
            "amount": transaction.and_then(|row| row.amount).unwrap_or_else(|| payment.amount_minor as f64 / currency_multiplier(&payment.currency) as f64),
            "currency": transaction.and_then(|row| row.currency_code.as_deref()).unwrap_or(&payment.currency).to_ascii_uppercase(),
            "start_date": period_start.clone().or_else(|| transaction.and_then(|row| row.created_at.clone())).or(subscription.start_date.clone()),
            "end_date": period_end.clone().or(subscription.end_date.clone()),
            "status": if refunded { "refunded" } else { transaction.and_then(|row| row.payment_status.as_deref()).unwrap_or("paid") },
            "payment_type": payment.gateway,
            "invoice_id": payment.id,
            "transaction_id": payment.provider_reference,
            "entitlement_start": period_start,
            "entitlement_end": period_end,
        }));
    }

    let transaction_subscription_ids: HashSet<i64> = transaction_rows
        .iter()
        .filter_map(|transaction| transaction.subscriptions_id)
        .collect();

    for transaction in transaction_rows {
        let Some(subscription_id) = transaction.subscriptions_id else {
            continue;
        };
        let Some(subscription) = subscriptions_by_id.get(&subscription_id) else {
            continue;
        };
        if transaction.transaction_id.as_ref().is_some_and(|reference| {
            transaction
                .payment_type
                .as_ref()
                .is_some_and(|gateway| verified_keys.contains(&(gateway.clone(), reference.clone())))
        }) {
            continue;
        }
        subscription_transactions.push(json!({
            "id": format!("legacy-{}", transaction.id),
            "type": "subscription",
            "plan_name": plan_name(subscription, &plan_names),
            "amount": transaction.amount.unwrap_or(0.0),
            "currency": transaction.currency_code.as_deref().filter(|value| !value.is_empty()).unwrap_or(&default_currency).to_ascii_uppercase(),
            "start_date": transaction.created_at.clone().or(subscription.start_date.clone()),
            "end_date": subscription.end_date,
            "status": transaction.payment_status.or(subscription.status.clone()),
            "payment_type": transaction.payment_type.unwrap_or_else(|| "online".to_owned()),
            "invoice_id": subscription.id,
        }));
    }

    for subscription in subscriptions_by_id
        .values()
        .filter(|subscription| !transaction_subscription_ids.contains(&subscription.id))
    {
        subscription_transactions.push(json!({
            "id": format!("subscription-{}", subscription.id),
            "type": "subscription",
            "plan_name": plan_name(subscription, &plan_names),
            "amount": subscription.total_amount.unwrap_or(0.0),
            "currency": default_currency.to_ascii_uppercase(),
            "start_date": subscription.start_date,
            "end_date": subscription.end_date,
            "status": subscription.status,
            "payment_type": "trial",
            "invoice_id": subscription.id,
        }));
    }
    subscription_transactions.sort_by(|a, b| b["start_date"].as_str().cmp(&a["start_date"].as_str()));

    let pay_per_view: Vec<ContentPayment> = db::table("payperviewstransactions as tx")
        .left_join(
            "pay_per_views as rental",
            col("rental.id").eq(col("tx.pay_per_view_id")),
        )
        .left_join(
            "entertainments as content",
            col("content.id").eq(col("rental.movie_id")),
        )
        .select([
            "tx.id",
            "tx.amount",
            "tx.payment_type",
            "tx.created_at",
            "content.name as content_name",
        ])
        .filter(col("tx.user_id").eq(user_id))
        .order_by(col("tx.id").desc())
        .get()
        .await?;
    let pay_per_view = pay_per_view
        .into_iter()
        .map(|transaction| {
            json!({
                "id": transaction.id,
                "type": "pay_per_view",
                "content_name": transaction.content_name.unwrap_or_else(|| "Movie Rental".to_owned()),
                "amount": transaction.amount.unwrap_or(0.0),
                "currency": default_currency,
                "date": transaction.created_at,
                "status": "paid",
                "payment_type": transaction.payment_type.unwrap_or_else(|| "online".to_owned()),
                "invoice_id": transaction.id,
            })
        })
        .collect::<Vec<_>>();

    Ok(Json(json!({
        "status": true,
        "message": "Billing history retrieved successfully.",
        "data": { "subscriptions": subscription_transactions, "pay_per_view": pay_per_view }
    }))
    .into_response())
}

fn plan_name(subscription: &Subscription, names: &HashMap<i64, String>) -> String {
    subscription
        .plan_id
        .and_then(|id| names.get(&id).cloned())
        .or_else(|| subscription.name.clone().filter(|name| !name.trim().is_empty()))
        .unwrap_or_else(|| "Standard Plan".to_owned())
}

async fn configured_currency() -> laravel::Result<String> {
    let currency: Option<Currency> = db::table("currencies")
        .select(["currency_code"])
        .filter(col("deleted_at").is_null())
        .order_by(col("is_primary").desc())
        .order_by(col("id").asc())
        .first()
        .await?;
    Ok(currency
        .and_then(|row| row.currency_code)
        .filter(|code| !code.trim().is_empty())
        .or_else(|| {
            std::env::var("SSLCOMMERZ_CURRENCY")
                .ok()
                .filter(|code| !code.trim().is_empty())
        })
        .unwrap_or_else(|| "BDT".to_owned()))
}

fn currency_multiplier(currency: &str) -> i64 {
    if matches!(
        currency.to_ascii_uppercase().as_str(),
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
            | "UGX"
            | "VND"
            | "VUV"
            | "XAF"
            | "XOF"
            | "XPF"
    ) {
        1
    } else {
        100
    }
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] }, "code": 422 })),
    )
        .into_response()
}

#[cfg(test)]
mod rental_history_tests {
    use super::format_datetime;

    #[test]
    fn rental_history_datetime_uses_configured_date_and_time_tokens() {
        assert_eq!(
            format_datetime("2026-12-14 13:05:09", "d/m/Y", "h:i A"),
            "14/12/2026 01:05 PM"
        );
        assert_eq!(
            format_datetime("2026-12-14 00:05:09", "Y-m-d", "H:i:s"),
            "2026-12-14 00:05:09"
        );
        assert_eq!(format_datetime("unavailable", "Y-m-d", "h:i A"), "unavailable");
    }
}
