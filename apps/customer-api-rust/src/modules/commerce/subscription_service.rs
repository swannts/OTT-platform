use super::{coupons, payment_policy::decimal_amount, payment_repository::VerifiedPaymentRecord};
use crate::modules::commerce::handlers::commercial;
use laravel::db::{self, col};
use serde_json::Map;
use serde_json::{Value, json};

#[derive(db::FromRow)]
struct CurrentSubscription {
    id: i64,
    plan_id: Option<i64>,
    end_date: Option<String>,
    is_trial: Option<i64>,
}

#[derive(db::FromRow)]
struct ActiveSubscription {
    id: i64,
    identifier: Option<String>,
}

#[derive(db::FromRow)]
struct GovernedPeriod {
    id: String,
    user_id: i64,
    subscription_id: Option<i64>,
    period_start_at: String,
    period_end_at: String,
}

pub(super) async fn fulfill_subscription(
    payment: &VerifiedPaymentRecord,
    metadata: &Map<String, Value>,
    transaction_id: &str,
    payment_type: &str,
    now: &str,
) -> laravel::Result<Option<Value>> {
    #[derive(db::FromRow)]
    struct CustomerLock {
        id: i64,
    }
    #[derive(db::FromRow)]
    struct ActivePlan {
        id: i64,
    }

    let user: Option<CustomerLock> = db::table("users")
        .select(["id"])
        .filter(col("id").eq(payment.user_id))
        .lock_for_update()
        .first()
        .await?;
    if user.as_ref().is_none_or(|user| user.id != payment.user_id) {
        return Ok(None);
    }
    let Some(plan_id) = payment.purchase_id.parse::<i64>().ok().filter(|id| *id > 0) else {
        return Ok(None);
    };
    let Some(plan_snapshot) = commercial::snapshot_for_plan(plan_id, "en").await? else {
        return Ok(None);
    };
    let active_plan: Option<ActivePlan> = db::table("plan")
        .select(["id"])
        .filter(col("id").eq(plan_id))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    if active_plan.as_ref().is_none_or(|plan| plan.id != plan_id) {
        return Ok(None);
    }
    let duration_value = plan_snapshot
        .get("duration_value")
        .and_then(Value::as_i64)
        .unwrap_or(1)
        .max(1);
    let duration = plan_snapshot.get("duration").and_then(Value::as_str).unwrap_or("day");
    let now_zoned = jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", now)
        .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
        .map_err(|error| laravel::Error::msg(format!("Subscription date could not be parsed: {error}")))?;
    let current: Option<CurrentSubscription> = db::table("subscriptions")
        .select(["id", "plan_id", "end_date", "is_trial"])
        .filter(col("user_id").eq(payment.user_id))
        .filter(col("status").eq("active"))
        .filter(col("end_date").gt(now))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .lock_for_update()
        .first()
        .await?;
    let has_paid_history = if let Some(current) = current.as_ref() {
        db::table("subscriptions_transactions")
            .filter(col("subscriptions_id").eq(current.id))
            .filter(col("payment_status").eq("paid"))
            .filter(col("deleted_at").is_null())
            .exists()
            .await?
    } else {
        false
    };
    let amount = decimal_amount(payment.amount_minor);
    let same_plan_renewal = current.as_ref().is_some_and(|current| {
        has_paid_history
            && payment.amount_minor > 0
            && current.plan_id == Some(plan_id)
            && current.is_trial.unwrap_or(0) == 0
            && current.end_date.is_some()
    });
    let start_date = if same_plan_renewal {
        current
            .as_ref()
            .and_then(|current| current.end_date.as_deref())
            .unwrap_or(now)
    } else {
        now
    };
    let start_zoned = jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", start_date)
        .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
        .map_err(|error| laravel::Error::msg(format!("Subscription start date could not be parsed: {error}")))?;
    let span = match duration {
        "month" => jiff::Span::new().months(duration_value),
        "year" => jiff::Span::new().years(duration_value),
        "week" => jiff::Span::new().weeks(duration_value),
        _ => jiff::Span::new().days(duration_value),
    };
    let end_zoned = start_zoned
        .checked_add(span)
        .map_err(|error| laravel::Error::msg(format!("Subscription expiration could not be calculated: {error}")))?;
    let start_text = start_zoned.strftime("%Y-%m-%d %H:%M:%S").to_string();
    let end_text = end_zoned.strftime("%Y-%m-%d %H:%M:%S").to_string();
    let promotion_id = metadata.get("promotion_id").and_then(Value::as_i64);
    let subscription_id = if same_plan_renewal {
        let current = current.as_ref().expect("same-plan renewal has a current subscription");
        let previous_end = current.end_date.as_deref().unwrap_or(now);
        db::table("subscriptions")
            .filter(col("id").eq(current.id))
            .filter(col("user_id").eq(payment.user_id))
            .update(db::values! {
                end_date: end_text.clone(),
                status: "active",
                cancel_at_period_end: false,
                cancelled_at: Option::<String>::None,
                cancellation_reason: Option::<String>::None,
                updated_at: now,
            })
            .await?;
        let previous = jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", previous_end)
            .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
            .map_err(|error| {
                laravel::Error::msg(format!("Subscription renewal boundary could not be parsed: {error}"))
            })?;
        let extension_seconds = end_zoned.timestamp().as_second() - previous.timestamp().as_second();
        if extension_seconds > 0 {
            shift_governed_grants(payment.user_id, previous_end, extension_seconds, now_zoned.clone()).await?;
        }
        current.id
    } else {
        preserve_governed_grants(payment.user_id, &end_zoned, now_zoned.clone()).await?;
        let active: Vec<ActiveSubscription> = db::table("subscriptions")
            .select(["id", "identifier"])
            .filter(col("user_id").eq(payment.user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .get()
            .await?;
        for row in active.into_iter().filter(|row| {
            !row.identifier
                .as_deref()
                .is_some_and(|identifier| identifier.starts_with("governed:"))
        }) {
            db::table("subscriptions")
                .filter(col("id").eq(row.id))
                .update(db::values! { status: "inactive", updated_at: now })
                .await?;
        }
        let snapshot = json!([plan_snapshot]);
        db::table("subscriptions")
            .insert_get_id(db::values! {
                plan_id: plan_id,
                user_id: payment.user_id,
                start_date: start_text.clone(),
                end_date: end_text.clone(),
                status: "active",
                is_trial: false,
                amount: plan_snapshot.get("price").and_then(Value::as_f64).unwrap_or(0.0),
                discount_percentage: plan_snapshot.get("discount_percentage").and_then(Value::as_f64).unwrap_or(0.0),
                total_amount: amount.clone(),
                name: plan_snapshot.get("name").and_then(Value::as_str).unwrap_or("Subscription"),
                identifier: plan_snapshot.get("identifier").and_then(Value::as_str),
                r#type: duration,
                duration: duration_value,
                level: plan_snapshot.get("level").and_then(Value::as_i64).unwrap_or(0),
                plan_type: snapshot.to_string(),
                coupon_id: promotion_id,
                created_at: now,
                updated_at: now,
            }, "id")
            .await?
    };
    db::table("subscriptions_transactions")
        .insert(db::values! {
            subscriptions_id: subscription_id,
            user_id: payment.user_id,
            amount: amount,
            currency_code: payment.currency.to_ascii_uppercase(),
            payment_type: payment_type,
            payment_status: "paid",
            transaction_id: transaction_id,
            created_at: now,
            updated_at: now,
        })
        .await?;
    db::table("subscription_entitlement_periods")
        .insert(db::values! {
            verified_payment_id: payment.id,
            subscription_id: subscription_id,
            user_id: payment.user_id,
            duration_seconds: (end_zoned.timestamp().as_second() - start_zoned.timestamp().as_second()).max(0),
            period_start_at: start_text.clone(),
            period_end_at: end_text.clone(),
            created_at: now,
            updated_at: now,
        })
        .await?;
    db::table("users")
        .filter(col("id").eq(payment.user_id))
        .update(db::values! { is_subscribe: 1 })
        .await?;
    let coupon_reservation = metadata.get("coupon_reservation").and_then(Value::as_str);
    if promotion_id.is_some() || coupon_reservation.is_some() {
        coupons::consume_coupon(
            coupon_reservation,
            promotion_id.unwrap_or(0),
            payment.user_id,
            subscription_id,
        )
        .await?;
    }
    super::payment_repository::load_subscription(subscription_id, payment.user_id).await
}

async fn preserve_governed_grants(user_id: i64, paid_end: &jiff::Zoned, now: jiff::Zoned) -> laravel::Result<()> {
    let grants: Vec<GovernedPeriod> = db::table("governed_entitlement_periods")
        .select(["id", "user_id", "subscription_id", "period_start_at", "period_end_at"])
        .filter(col("user_id").eq(user_id))
        .filter(col("revoked_at").is_null())
        .filter(col("period_end_at").gt(now.strftime("%Y-%m-%d %H:%M:%S").to_string()))
        .order_by(col("period_start_at").asc())
        .lock_for_update()
        .get()
        .await?;
    let mut cursor = paid_end.clone();
    for grant in grants {
        let start = parse_zoned(&grant.period_start_at)?;
        let end = parse_zoned(&grant.period_end_at)?;
        if start.timestamp() < paid_end.timestamp() {
            let effective = if start.timestamp() > now.timestamp() {
                start
            } else {
                now.clone()
            };
            let seconds = (end.timestamp().as_second() - effective.timestamp().as_second()).max(0);
            if seconds == 0 {
                continue;
            }
            let next_end = cursor
                .checked_add(jiff::SignedDuration::from_secs(seconds))
                .map_err(|error| {
                    laravel::Error::msg(format!("Governed entitlement could not be rescheduled: {error}"))
                })?;
            update_governed_grant(
                &grant,
                &cursor,
                &next_end,
                now.strftime("%Y-%m-%d %H:%M:%S").to_string(),
            )
            .await?;
            cursor = next_end;
        } else if start.timestamp() < cursor.timestamp() {
            let seconds = (end.timestamp().as_second() - start.timestamp().as_second()).max(0);
            let next_end = cursor
                .checked_add(jiff::SignedDuration::from_secs(seconds))
                .map_err(|error| {
                    laravel::Error::msg(format!("Governed entitlement could not be rescheduled: {error}"))
                })?;
            update_governed_grant(
                &grant,
                &cursor,
                &next_end,
                now.strftime("%Y-%m-%d %H:%M:%S").to_string(),
            )
            .await?;
            cursor = next_end;
        } else {
            cursor = end;
        }
    }
    Ok(())
}

async fn shift_governed_grants(user_id: i64, boundary: &str, seconds: i64, now: jiff::Zoned) -> laravel::Result<()> {
    let grants: Vec<GovernedPeriod> = db::table("governed_entitlement_periods")
        .select(["id", "user_id", "subscription_id", "period_start_at", "period_end_at"])
        .filter(col("user_id").eq(user_id))
        .filter(col("revoked_at").is_null())
        .filter(col("period_start_at").ge(boundary))
        .order_by(col("period_start_at").asc())
        .lock_for_update()
        .get()
        .await?;
    for grant in grants {
        let start = parse_zoned(&grant.period_start_at)?;
        let end = parse_zoned(&grant.period_end_at)?;
        let shifted_start = start
            .checked_add(jiff::SignedDuration::from_secs(seconds))
            .map_err(|error| laravel::Error::msg(format!("Governed entitlement could not be shifted: {error}")))?;
        let shifted_end = end
            .checked_add(jiff::SignedDuration::from_secs(seconds))
            .map_err(|error| laravel::Error::msg(format!("Governed entitlement could not be shifted: {error}")))?;
        update_governed_grant(
            &grant,
            &shifted_start,
            &shifted_end,
            now.strftime("%Y-%m-%d %H:%M:%S").to_string(),
        )
        .await?;
    }
    Ok(())
}

async fn update_governed_grant(
    grant: &GovernedPeriod,
    start: &jiff::Zoned,
    end: &jiff::Zoned,
    now: String,
) -> laravel::Result<()> {
    let start_text = start.strftime("%Y-%m-%d %H:%M:%S").to_string();
    let end_text = end.strftime("%Y-%m-%d %H:%M:%S").to_string();
    let status = if start.timestamp() <= parse_zoned(&now)?.timestamp() {
        "active"
    } else {
        "scheduled"
    };
    db::table("governed_entitlement_periods")
        .filter(col("id").eq(&grant.id))
        .update(db::values! { period_start_at: start_text.clone(), period_end_at: end_text.clone(), updated_at: now.clone() })
        .await?;
    if let Some(subscription_id) = grant.subscription_id {
        db::table("subscriptions")
            .filter(col("id").eq(subscription_id))
            .filter(col("user_id").eq(grant.user_id))
            .update(db::values! { start_date: start_text, end_date: end_text, status: status, updated_at: now })
            .await?;
    }
    Ok(())
}

fn parse_zoned(value: &str) -> laravel::Result<jiff::Zoned> {
    jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", value)
        .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
        .map_err(|error| laravel::Error::msg(format!("Stored entitlement date could not be parsed: {error}")))
}
