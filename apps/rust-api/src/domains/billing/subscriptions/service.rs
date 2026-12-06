use chrono::Utc;
use reqwest::Client;
use serde_json::{json, Value};
use sqlx::MySqlPool;
use uuid::Uuid;

use crate::{
    domains::billing::payments::currency_multiplier,
    shared::{get_setting, has_permission, pagination_bounds, AuthUser},
    ApiError,
};

use super::{
    models::{
        DateRangeQuery, FinancePaymentFeedRow, FinancePaymentsQuery, LegacyCancelReq, PageQuery,
        PlanSummaryRow, RefundRow, RequestRefundReq, ReviewRefundReq, SimulateReq, StoreCouponReq,
        StorePlanReq, SubscriptionError, UpdateCouponReq, UpdatePlanReq,
    },
    repository,
};

async fn load_plan_entitlements(pool: &MySqlPool, plan_id: i64) -> Value {
    let rows = repository::fetch_plan_entitlement_rows(pool, plan_id).await;
    let mut map = serde_json::Map::new();
    for (slug_opt, val_flag, limit_raw) in rows {
        let Some(slug) = slug_opt.filter(|s| !s.is_empty()) else {
            continue;
        };
        if val_flag.unwrap_or(0) != 1 {
            map.insert(slug, Value::Null);
            continue;
        }
        let parsed = limit_raw.as_deref().and_then(|raw| {
            if let Ok(v) = serde_json::from_str::<Value>(raw) {
                v.get("value")
                    .and_then(|x| x.as_i64())
                    .or_else(|| v.as_i64())
            } else {
                raw.trim().parse::<i64>().ok()
            }
        });
        map.insert(slug, parsed.map(Value::from).unwrap_or(Value::Null));
    }
    Value::Object(map)
}

async fn load_plan_regional_prices(pool: &MySqlPool, plan_id: i64) -> Vec<Value> {
    repository::fetch_plan_regional_price_rows(pool, plan_id)
        .await
        .into_iter()
        .map(|(country_code, currency_code, amount)| {
            json!({
                "country_code": country_code,
                "currency_code": currency_code,
                "amount": amount,
            })
        })
        .collect()
}

async fn present_admin_plan(
    pool: &MySqlPool,
    p: &PlanSummaryRow,
    subs_count: Option<i64>,
) -> Value {
    let translations: Value = p
        .name_translations
        .as_deref()
        .and_then(|s| serde_json::from_str(s).ok())
        .unwrap_or(Value::Null);
    let entitlements = load_plan_entitlements(pool, p.id).await;
    let regional_prices = load_plan_regional_prices(pool, p.id).await;

    let mut obj = json!({
        "id": p.id,
        "public_id": p.public_id,
        "name": p.name,
        "name_translations": translations,
        "identifier": p.identifier,
        "price": p.price,
        "level": p.level,
        "duration": p.duration,
        "duration_value": p.duration_value,
        "trial_days": p.trial_days.unwrap_or(0),
        "description": p.description,
        "status": p.status == 1,
        "entitlements": entitlements,
        "regional_prices": regional_prices,
    });
    if let Some(c) = subs_count {
        obj["subscriptions_count"] = json!(c);
    }
    obj
}

async fn load_coupon_plans(pool: &MySqlPool, coupon_id: i64) -> Vec<Value> {
    repository::fetch_coupon_plan_rows(pool, coupon_id)
        .await
        .into_iter()
        .map(|(id, name, identifier)| {
            json!({
                "id": id,
                "name": name,
                "identifier": identifier,
            })
        })
        .collect()
}

fn present_finance_payment(row: FinancePaymentFeedRow) -> Value {
    let gw = row.gateway.unwrap_or_default();
    let curr = row
        .currency
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| "UNRECORDED".to_string());
    let amount = if let Some(minor) = row.amount_minor {
        let mult = currency_multiplier(&curr, &gw) as f64;
        Some(((minor as f64 / mult) * 100.0).round() / 100.0)
    } else {
        row.amount_major
    };
    let status_lower = row.status.to_ascii_lowercase();
    let refundable = row.verified_payment_id.is_some()
        && status_lower == "paid"
        && matches!(gw.as_str(), "stripe" | "razorpay" | "paystack");

    json!({
        "source": row.source,
        "source_id": row.source_id,
        "verified_payment_id": row.verified_payment_id,
        "gateway": gw,
        "provider_reference": row.provider_reference,
        "user_id": row.user_id,
        "user_name": row.user_name,
        "user_email": row.user_email,
        "purchase_type": row.purchase_type,
        "purchase_id": row.purchase_id,
        "status": status_lower,
        "amount": amount,
        "currency": curr,
        "refundable": refundable,
        "created_at": row.created_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
        "fulfillment_type": row.fulfillment_type,
        "fulfillment_id": row.fulfillment_id,
    })
}

fn present_refund(r: &RefundRow) -> Value {
    json!({
        "id": r.id,
        "verified_payment_id": r.verified_payment_id,
        "amount_minor": r.amount_minor,
        "currency": r.currency,
        "reason": r.reason,
        "status": r.status,
        "idempotency_key": r.idempotency_key,
        "requested_by": r.requested_by,
        "reviewed_by": r.reviewed_by,
        "reviewed_at": r.reviewed_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
        "executed_at": r.executed_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
        "provider_refund_id": r.provider_refund_id,
        "failure_code": r.failure_code,
        "failure_message": r.failure_message,
        "created_at": r.created_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
    })
}

pub(crate) async fn legacy_plan_list(
    pool: &MySqlPool,
    query: PageQuery,
) -> Result<Value, SubscriptionError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let rows = repository::list_active_plans(pool, per_page, offset).await?;
    let items: Vec<Value> = rows
        .into_iter()
        .map(|p| {
            let total = p.total_price.unwrap_or(p.price);
            json!({
                "plan_id": p.id,
                "id": p.id,
                "public_id": p.public_id,
                "name": p.name,
                "identifier": p.identifier,
                "price": p.price,
                "discount": p.discount.unwrap_or(0),
                "discount_percentage": p.discount_percentage.unwrap_or(0.0),
                "total_price": total,
                "display_price": p.price,
                "display_total_price": total,
                "level": p.level,
                "duration": p.duration,
                "duration_value": p.duration_value,
                "trial_days": p.trial_days.unwrap_or(0),
                "description": p.description,
                "status": p.status,
            })
        })
        .collect();
    Ok(Value::Array(items))
}

pub(crate) async fn get_user_subscription_history(
    pool: &MySqlPool,
    user: &AuthUser,
) -> Result<Value, SubscriptionError> {
    let rows = repository::list_user_subscription_history(pool, user.id).await?;
    let items: Vec<Value> = rows
        .into_iter()
        .map(|s| {
            json!({
                "id": s.id,
                "plan_id": s.plan_id,
                "user_id": s.user_id,
                "start_date": s.start_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "end_date": s.end_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "status": s.status,
                "amount": s.amount.unwrap_or(0.0),
                "discount_percentage": s.discount_percentage.unwrap_or(0.0),
                "total_amount": s.total_amount.unwrap_or(0.0),
                "name": s.name,
                "identifier": s.identifier,
                "type": s.sub_type,
                "duration": s.duration,
                "level": s.level,
            })
        })
        .collect();
    Ok(Value::Array(items))
}

pub(crate) async fn legacy_cancel_subscription(
    pool: &MySqlPool,
    user: &AuthUser,
    req: LegacyCancelReq,
) -> Result<i64, SubscriptionError> {
    let mut tx = pool
        .begin()
        .await
        .map_err(|_| SubscriptionError::JsonStatus(503, "Database error".to_string()))?;

    let Some(sub_id) = repository::cancel_subscription_tx(&mut tx, req.id, user.id).await else {
        return Err(SubscriptionError::JsonStatus(
            404,
            "No active subscription found to cancel.".to_string(),
        ));
    };

    let _ = tx.commit().await;
    Ok(sub_id)
}

pub(crate) async fn admin_subscriptions_overview(
    pool: &MySqlPool,
) -> Result<Value, SubscriptionError> {
    let (plans, active_subs, subscribed_accounts) =
        repository::get_subscriptions_overview_counts(pool).await;
    Ok(json!({
        "data": {
            "plans": plans,
            "active_subscriptions": active_subs,
            "subscribed_accounts": subscribed_accounts,
        }
    }))
}

pub(crate) async fn admin_plans_index(
    pool: &MySqlPool,
    query: PageQuery,
) -> Result<Value, SubscriptionError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let search = query.search.unwrap_or_default().trim().to_string();
    let pattern = format!("%{search}%");
    let status_filter: Option<i8> = match query.status.as_deref() {
        Some("active") => Some(1),
        Some("archived") => Some(0),
        _ => None,
    };

    let total = repository::count_admin_plans(pool, &search, &pattern, status_filter).await?;
    let rows =
        repository::list_admin_plans(pool, &search, &pattern, status_filter, per_page, offset)
            .await?;

    let mut data = Vec::with_capacity(rows.len());
    for row in &rows {
        let count = repository::count_plan_subscriptions(pool, row.id).await;
        data.push(present_admin_plan(pool, row, Some(count)).await);
    }

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(json!({
        "data": data,
        "current_page": page,
        "per_page": per_page,
        "total": total,
        "last_page": last_page,
    }))
}

pub(crate) async fn admin_pricing_options(pool: &MySqlPool) -> Result<Value, SubscriptionError> {
    let countries = repository::list_pricing_countries(pool).await?;
    let currencies = repository::list_pricing_currencies(pool).await?;
    Ok(json!({
        "data": {
            "countries": countries.into_iter().map(|(c, n)| json!({"code": c, "name": n})).collect::<Vec<_>>(),
            "currencies": currencies.into_iter().map(|(c, n, dp)| json!({"code": c, "name": n, "decimal_places": dp})).collect::<Vec<_>>(),
        }
    }))
}

pub(crate) async fn admin_plans_store(
    pool: &MySqlPool,
    admin_id: u64,
    req: StorePlanReq,
) -> Result<Value, SubscriptionError> {
    if req.trial_days.is_some()
        && !has_permission(pool, admin_id, "subscriptions.trials.manage").await?
    {
        return Err(ApiError::Forbidden.into());
    }
    if req.name.trim().is_empty()
        || req.price < 0.0
        || !matches!(req.duration.as_str(), "day" | "week" | "month" | "year")
        || req.duration_value < 1
    {
        return Err(ApiError::BadRequest("invalid plan parameters").into());
    }

    let identifier = req
        .identifier
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string)
        .unwrap_or_else(|| {
            let slug: String = req
                .name
                .to_ascii_lowercase()
                .chars()
                .map(|c| if c.is_ascii_alphanumeric() { c } else { '-' })
                .collect();
            format!(
                "{}-{}",
                slug.trim_matches('-'),
                &Uuid::new_v4().to_string()[..6]
            )
        });

    let translations_str = req.name_translations.map(|v| v.to_string());
    let public_id = Uuid::new_v4().to_string();
    let status_val: i8 = if req.status.unwrap_or(false) { 1 } else { 0 };

    let mut tx = pool.begin().await?;
    let plan_id = repository::insert_plan_tx(
        &mut tx,
        &public_id,
        req.name.trim(),
        &translations_str,
        &identifier,
        req.price,
        req.level,
        &req.duration,
        req.duration_value,
        req.trial_days.unwrap_or(0),
        &req.description,
        status_val,
        admin_id,
    )
    .await?;

    if let Some(ref limits) = req.limits {
        repository::sync_plan_limits_tx(&mut tx, plan_id, limits).await?;
    }
    if let Some(ref rp) = req.regional_prices {
        repository::sync_regional_prices_tx(&mut tx, plan_id, rp).await?;
    }
    tx.commit().await?;

    let row = repository::fetch_plan_by_id(pool, plan_id).await?;
    Ok(json!({ "data": present_admin_plan(pool, &row, None).await }))
}

pub(crate) async fn admin_plans_update(
    pool: &MySqlPool,
    admin_id: u64,
    plan_id: i64,
    req: UpdatePlanReq,
) -> Result<Value, SubscriptionError> {
    if req.trial_days.is_some()
        && !has_permission(pool, admin_id, "subscriptions.trials.manage").await?
    {
        return Err(ApiError::Forbidden.into());
    }

    let mut tx = pool.begin().await?;
    let Some(existing) = repository::lock_plan_for_update_tx(&mut tx, plan_id).await? else {
        return Err(ApiError::NotFound.into());
    };

    let name = req.name.unwrap_or(existing.name);
    let translations = req
        .name_translations
        .map(|v| v.to_string())
        .or(existing.name_translations);
    let identifier = req.identifier.or(existing.identifier);
    let price = req.price.unwrap_or(existing.price);
    let level = req.level.unwrap_or(existing.level);
    let duration = req.duration.or(existing.duration);
    let duration_value = req.duration_value.or(existing.duration_value);
    let trial_days = req.trial_days.or(existing.trial_days);
    let description = req.description.or(existing.description);

    repository::update_plan_tx(
        &mut tx,
        plan_id,
        &name,
        &translations,
        &identifier,
        price,
        level,
        &duration,
        duration_value,
        trial_days,
        &description,
        admin_id,
    )
    .await?;

    if let Some(ref limits) = req.limits {
        repository::sync_plan_limits_tx(&mut tx, plan_id, limits).await?;
    }
    if let Some(ref rp) = req.regional_prices {
        repository::sync_regional_prices_tx(&mut tx, plan_id, rp).await?;
    }
    tx.commit().await?;

    let fresh = repository::fetch_plan_by_id(pool, plan_id).await?;
    Ok(json!({ "data": present_admin_plan(pool, &fresh, None).await }))
}

pub(crate) async fn admin_plans_archive(
    pool: &MySqlPool,
    admin_id: u64,
    plan_id: i64,
) -> Result<Value, SubscriptionError> {
    let Some(status) = repository::get_plan_status(pool, plan_id).await? else {
        return Err(ApiError::NotFound.into());
    };
    if status == 0 {
        return Err(ApiError::Conflict("This plan is already archived.").into());
    }

    repository::archive_plan(pool, plan_id, admin_id).await?;
    let fresh = repository::fetch_plan_by_id(pool, plan_id).await?;
    Ok(json!({
        "data": present_admin_plan(pool, &fresh, None).await,
        "message": "Plan archived. Existing subscription snapshots are preserved.",
    }))
}

pub(crate) async fn admin_subscribers(
    pool: &MySqlPool,
    query: PageQuery,
) -> Result<Value, SubscriptionError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let total = repository::count_admin_subscribers(pool, &query.status, query.plan_id).await?;
    let rows =
        repository::list_admin_subscribers(pool, &query.status, query.plan_id, per_page, offset)
            .await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            json!({
                "id": r.id,
                "user_id": r.user_id,
                "plan_id": r.plan_id,
                "name": r.name,
                "identifier": r.identifier,
                "status": r.status,
                "start_date": r.start_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "end_date": r.end_date.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "amount": r.amount.unwrap_or(0.0),
                "level": r.level,
                "plan": {
                    "id": r.plan_id,
                    "name": r.plan_name,
                    "identifier": r.plan_identifier,
                }
            })
        })
        .collect();

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(json!({
        "data": data,
        "current_page": page,
        "per_page": per_page,
        "total": total,
        "last_page": last_page,
    }))
}

pub(crate) async fn admin_performance(pool: &MySqlPool) -> Result<Value, SubscriptionError> {
    let plans = repository::list_all_plans_ordered(pool).await?;
    let rev_rows = repository::fetch_subscription_revenue_by_plan(pool).await;

    let mut out = Vec::with_capacity(plans.len());
    for p in plans {
        let active_subs = repository::count_active_subscriptions_for_plan(pool, p.id).await;
        let mut paid_tx = 0i64;
        let mut rev_by_curr = serde_json::Map::new();
        for (pid, curr_opt, cnt, gross) in &rev_rows {
            if *pid == p.id {
                paid_tx += *cnt;
                let key = curr_opt
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .unwrap_or("UNRECORDED")
                    .to_string();
                rev_by_curr.insert(key, json!((gross * 100.0).round() / 100.0));
            }
        }

        out.push(json!({
            "id": p.id,
            "name": p.name,
            "identifier": p.identifier,
            "price": p.price,
            "duration": p.duration,
            "duration_value": p.duration_value,
            "level": p.level,
            "status": p.status == 1,
            "active_subscribers": active_subs,
            "paid_transactions": paid_tx,
            "revenue_by_currency": Value::Object(rev_by_curr),
        }));
    }

    Ok(json!({ "data": out }))
}

pub(crate) async fn admin_entitlement_simulation(
    pool: &MySqlPool,
    req: SimulateReq,
) -> Result<Value, SubscriptionError> {
    let Some((level, status)) = repository::get_plan_level_and_status(pool, req.plan_id).await?
    else {
        return Err(ApiError::NotFound.into());
    };

    let entitlements = load_plan_entitlements(pool, req.plan_id).await;
    let get_limit = |slug: &str| -> Option<i64> { entitlements.get(slug).and_then(|v| v.as_i64()) };

    let plan_active = status == 1;
    let level_ok = plan_active && level >= req.required_plan_level;
    let profiles_ok = req.profile_count.unwrap_or(1) <= get_limit("profile-limit").unwrap_or(1);
    let devices_ok = req.device_count.unwrap_or(1) <= get_limit("device-limit").unwrap_or(1);
    let streams_ok =
        req.stream_count.unwrap_or(1) <= get_limit("simultaneous-streams").unwrap_or(1);
    let quality_ok = get_limit("max-video-quality")
        .map(|max_q| req.requested_video_quality.unwrap_or(720) <= max_q)
        .unwrap_or(true);

    let eligible = plan_active && level_ok && profiles_ok && devices_ok && streams_ok && quality_ok;
    Ok(json!({
        "data": {
            "eligible": eligible,
            "checks": {
                "plan_active": plan_active,
                "content_plan_level": level_ok,
                "profiles": profiles_ok,
                "devices": devices_ok,
                "simultaneous_streams": streams_ok,
                "video_quality": quality_ok,
            }
        }
    }))
}

pub(crate) async fn admin_coupons_index(
    pool: &MySqlPool,
    query: PageQuery,
) -> Result<Value, SubscriptionError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let search = query.search.unwrap_or_default().trim().to_string();
    let pattern = format!("%{search}%");
    let status_filter: Option<i8> = match query.status.as_deref() {
        Some("active") => Some(1),
        Some("archived") => Some(0),
        _ => None,
    };

    let total = repository::count_admin_coupons(pool, &search, &pattern, status_filter).await?;
    let rows =
        repository::list_admin_coupons(pool, &search, &pattern, status_filter, per_page, offset)
            .await?;

    let mut data = Vec::with_capacity(rows.len());
    for c in rows {
        let (redemptions_count, pending_count) =
            repository::get_coupon_redemption_counts(pool, c.id).await;
        let plans = load_coupon_plans(pool, c.id).await;
        data.push(json!({
            "id": c.id,
            "code": c.code,
            "discount": c.discount,
            "discount_type": c.discount_type,
            "max_redemptions": c.max_redemptions,
            "per_user_limit": c.per_user_limit,
            "start_date": c.start_date,
            "expire_date": c.expire_date,
            "description": c.description,
            "status": c.status == 1,
            "redemptions_count": redemptions_count,
            "pending_reservations_count": pending_count,
            "subscription_plans": plans,
        }));
    }

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(json!({
        "data": data,
        "current_page": page,
        "per_page": per_page,
        "total": total,
        "last_page": last_page,
    }))
}

pub(crate) async fn admin_coupons_store(
    pool: &MySqlPool,
    admin_id: u64,
    req: StoreCouponReq,
) -> Result<Value, SubscriptionError> {
    if req.code.trim().is_empty()
        || req.discount < 0.0
        || !matches!(req.discount_type.as_str(), "fixed" | "percentage")
        || (req.discount_type == "percentage" && req.discount > 100.0)
        || req.subscription_plan_ids.is_empty()
    {
        return Err(ApiError::BadRequest("invalid coupon payload").into());
    }

    let start_date = req
        .start_date
        .unwrap_or_else(|| Utc::now().format("%Y-%m-%d").to_string());
    let status_val: i8 = if req.status.unwrap_or(false) { 1 } else { 0 };

    let mut tx = pool.begin().await?;
    let coupon_id = repository::insert_coupon_tx(
        &mut tx,
        req.code.trim(),
        req.discount,
        &req.discount_type,
        req.max_redemptions,
        req.per_user_limit,
        &start_date,
        &req.expire_date,
        &req.description,
        status_val,
        admin_id,
        &req.subscription_plan_ids,
    )
    .await?;
    tx.commit().await?;

    let plans = load_coupon_plans(pool, coupon_id).await;
    Ok(json!({
        "data": {
            "id": coupon_id,
            "code": req.code.trim(),
            "discount": req.discount,
            "discount_type": req.discount_type,
            "max_redemptions": req.max_redemptions,
            "per_user_limit": req.per_user_limit,
            "start_date": start_date,
            "expire_date": req.expire_date,
            "description": req.description,
            "status": status_val == 1,
            "subscription_plans": plans,
        }
    }))
}

pub(crate) async fn admin_coupons_update(
    pool: &MySqlPool,
    admin_id: u64,
    coupon_id: i64,
    req: UpdateCouponReq,
) -> Result<Value, SubscriptionError> {
    let mut tx = pool.begin().await?;
    let Some(existing) = repository::lock_coupon_for_update_tx(&mut tx, coupon_id).await? else {
        return Err(ApiError::NotFound.into());
    };

    let code = req.code.unwrap_or(existing.code);
    let discount = req.discount.unwrap_or(existing.discount);
    let discount_type = req.discount_type.unwrap_or(existing.discount_type);
    if discount_type == "percentage" && discount > 100.0 {
        return Err(ApiError::BadRequest("percentage discount cannot exceed 100").into());
    }
    let max_red = req.max_redemptions.or(existing.max_redemptions);
    let per_user = req.per_user_limit.or(existing.per_user_limit);
    let start_date = req.start_date.or(existing.start_date);
    let expire_date = req.expire_date.or(existing.expire_date);
    let description = req.description.or(existing.description);
    let status_val = req
        .status
        .map(|b| if b { 1 } else { 0 })
        .unwrap_or(existing.status);

    repository::update_coupon_tx(
        &mut tx,
        coupon_id,
        &code,
        discount,
        &discount_type,
        max_red,
        per_user,
        &start_date,
        &expire_date,
        &description,
        status_val,
        admin_id,
        &req.subscription_plan_ids,
    )
    .await?;
    tx.commit().await?;

    let plans = load_coupon_plans(pool, coupon_id).await;
    Ok(json!({
        "data": {
            "id": coupon_id,
            "code": code,
            "discount": discount,
            "discount_type": discount_type,
            "max_redemptions": max_red,
            "per_user_limit": per_user,
            "start_date": start_date,
            "expire_date": expire_date,
            "description": description,
            "status": status_val == 1,
            "subscription_plans": plans,
        }
    }))
}

pub(crate) async fn admin_coupons_archive(
    pool: &MySqlPool,
    admin_id: u64,
    coupon_id: i64,
) -> Result<Value, SubscriptionError> {
    let Some(status) = repository::get_coupon_status(pool, coupon_id).await? else {
        return Err(ApiError::NotFound.into());
    };
    if status == 0 {
        return Err(ApiError::Conflict("This coupon is already inactive.").into());
    }

    repository::archive_coupon(pool, coupon_id, admin_id).await?;
    Ok(json!({
        "data": { "id": coupon_id, "status": false },
        "message": "Coupon deactivated; redemption history is retained.",
    }))
}

pub(crate) async fn admin_finance_overview(pool: &MySqlPool) -> Result<Value, SubscriptionError> {
    let (sub_tx, ppv_tx) = repository::get_finance_overview_counts(pool).await;
    Ok(json!({
        "data": {
            "transaction_tables_available": 2,
            "payment_records": sub_tx + ppv_tx,
        }
    }))
}

pub(crate) async fn admin_finance_dashboard(pool: &MySqlPool) -> Result<Value, SubscriptionError> {
    let (verified, initiated, pending_refunds, open_disputes, recent_refunds) =
        repository::get_finance_dashboard_counts(pool).await;
    Ok(json!({
        "data": {
            "verified_payments": verified,
            "initiated_payments": initiated,
            "pending_refunds": pending_refunds,
            "open_disputes": open_disputes,
            "recent_refunds": recent_refunds,
        }
    }))
}

pub(crate) async fn admin_finance_payments(
    pool: &MySqlPool,
    query: FinancePaymentsQuery,
) -> Result<Value, SubscriptionError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let gw = query.gateway.map(|s| s.trim().to_ascii_lowercase());
    let status = query.status.map(|s| s.trim().to_ascii_lowercase());
    let search = query.search.unwrap_or_default().trim().to_string();
    let needle = format!("%{search}%");

    let total = repository::count_finance_payments(
        pool,
        &gw,
        &status,
        &query.from,
        &query.to,
        &search,
        &needle,
    )
    .await?;
    let rows = repository::list_finance_payments(
        pool,
        &gw,
        &status,
        &query.from,
        &query.to,
        &search,
        &needle,
        per_page,
        offset,
    )
    .await?;

    let data: Vec<Value> = rows.into_iter().map(present_finance_payment).collect();
    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(json!({
        "data": data,
        "current_page": page,
        "per_page": per_page,
        "total": total,
        "last_page": last_page,
    }))
}

pub(crate) async fn admin_finance_export(
    pool: &MySqlPool,
    query: FinancePaymentsQuery,
) -> Result<(String, String), SubscriptionError> {
    let gw = query.gateway.map(|s| s.trim().to_ascii_lowercase());
    let status = query.status.map(|s| s.trim().to_ascii_lowercase());
    let search = query.search.unwrap_or_default().trim().to_string();
    let needle = format!("%{search}%");

    let rows = repository::export_finance_payments(pool, &gw, &status, &search, &needle).await?;
    let mut csv = String::from("source,reference,gateway,user_id,customer,email,purchase_type,status,amount,currency,created_at\n");
    for row in rows {
        let p = present_finance_payment(row);
        let line = format!(
            "{},{},{},{},{},{},{},{},{},{},{}\n",
            p["source"].as_str().unwrap_or(""),
            p["provider_reference"].as_str().unwrap_or(""),
            p["gateway"].as_str().unwrap_or(""),
            p["user_id"]
                .as_i64()
                .map(|v| v.to_string())
                .unwrap_or_default(),
            p["user_name"].as_str().unwrap_or("").replace(',', " "),
            p["user_email"].as_str().unwrap_or(""),
            p["purchase_type"].as_str().unwrap_or(""),
            p["status"].as_str().unwrap_or(""),
            p["amount"]
                .as_f64()
                .map(|v| format!("{v:.2}"))
                .unwrap_or_default(),
            p["currency"].as_str().unwrap_or(""),
            p["created_at"].as_str().unwrap_or(""),
        );
        csv.push_str(&line);
    }

    let filename = format!(
        "attachment; filename=\"finance-payments-{}.csv\"",
        Utc::now().format("%Y%m%d-%H%M%S")
    );
    Ok((filename, csv))
}

pub(crate) async fn admin_finance_payment_detail(
    pool: &MySqlPool,
    payment_id: i64,
) -> Result<Value, SubscriptionError> {
    let Some(p) = repository::fetch_verified_payment_detail(pool, payment_id).await? else {
        return Err(ApiError::NotFound.into());
    };

    let mult = currency_multiplier(&p.currency, &p.gateway) as f64;
    let amount = ((p.amount_minor as f64 / mult) * 100.0).round() / 100.0;
    let refunds = repository::list_payment_refund_summaries(pool, payment_id).await;
    let disputes = repository::list_payment_dispute_summaries(pool, payment_id).await;

    Ok(json!({
        "data": {
            "payment": {
                "id": p.id,
                "gateway": p.gateway,
                "provider_reference": p.provider_reference,
                "user": {
                    "id": p.user_id,
                    "first_name": p.first_name,
                    "last_name": p.last_name,
                    "email": p.email,
                },
                "purchase_type": p.purchase_type,
                "purchase_id": p.purchase_id,
                "amount_minor": p.amount_minor,
                "amount": amount,
                "currency": p.currency,
                "status": if p.fulfilled_at.is_some() { "paid" } else { "initiated" },
                "fulfilled_at": p.fulfilled_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "created_at": p.created_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
            },
            "refunds": refunds.into_iter().map(|(id, amt, curr, reason, st, prid, ca)| json!({
                "id": id, "amount_minor": amt, "currency": curr, "reason": reason,
                "status": st, "provider_refund_id": prid,
                "created_at": ca.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
            })).collect::<Vec<_>>(),
            "disputes": disputes.into_iter().map(|(id, pid, amt, curr, st, reason)| json!({
                "id": id, "provider_dispute_id": pid, "amount_minor": amt,
                "currency": curr, "status": st, "reason": reason,
            })).collect::<Vec<_>>(),
        }
    }))
}

pub(crate) async fn admin_finance_invoice(
    pool: &MySqlPool,
    payment_id: i64,
) -> Result<Value, SubscriptionError> {
    let Some((id, gateway, pref, amt_minor, currency, ftype, fid, fulfilled_at)) =
        repository::fetch_invoice_payment(pool, payment_id).await?
    else {
        return Err(ApiError::NotFound.into());
    };
    if fulfilled_at.is_none() || ftype.is_none() {
        return Err(ApiError::NotFound.into());
    }

    Ok(json!({
        "data": {
            "invoice_number": format!("INV-{id:06}"),
            "payment_id": id,
            "gateway": gateway,
            "provider_reference": pref,
            "amount_minor": amt_minor,
            "currency": currency,
            "fulfillment_type": ftype,
            "fulfillment_id": fid,
            "fulfilled_at": fulfilled_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
        }
    }))
}

pub(crate) async fn admin_finance_reconcile_payment(
    pool: &MySqlPool,
    admin_id: u64,
    payment_id: i64,
) -> Result<(u16, Value), SubscriptionError> {
    let Some((id, gateway, pref, amount_minor, currency, fulfilled_at)) =
        repository::fetch_payment_for_reconcile(pool, payment_id).await?
    else {
        return Err(ApiError::NotFound.into());
    };
    if fulfilled_at.is_none() {
        return Err(ApiError::BadRequest("Only fulfilled payments can be reconciled.").into());
    }

    let local_refunded = repository::get_local_refunded_minor(pool, id).await;
    let client = Client::new();
    let provider_fetch: Result<(String, i64, String, Option<i64>), String> = async {
        match gateway.as_str() {
            "stripe" => {
                let secret = get_setting(pool, "stripe_secretkey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let resp: Value = client
                    .get(format!(
                        "https://api.stripe.com/v1/payment_intents/{pref}?expand[]=latest_charge"
                    ))
                    .bearer_auth(&secret)
                    .send()
                    .await
                    .map_err(|e| e.to_string())?
                    .json()
                    .await
                    .map_err(|e| e.to_string())?;
                let st = resp
                    .get("status")
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .to_string();
                let amt = resp.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
                let cur = resp
                    .get("currency")
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .to_ascii_uppercase();
                let ref_amt = resp
                    .pointer("/latest_charge/amount_refunded")
                    .and_then(|v| v.as_i64());
                Ok((st, amt, cur, ref_amt))
            }
            "razorpay" => {
                let key = get_setting(pool, "razorpay_publickey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let sec = get_setting(pool, "razorpay_secretkey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let resp: Value = client
                    .get(format!("https://api.razorpay.com/v1/payments/{pref}"))
                    .basic_auth(&key, Some(&sec))
                    .send()
                    .await
                    .map_err(|e| e.to_string())?
                    .json()
                    .await
                    .map_err(|e| e.to_string())?;
                let st = resp
                    .get("status")
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .to_string();
                let amt = resp.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
                let cur = resp
                    .get("currency")
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .to_ascii_uppercase();
                let ref_amt = resp.get("amount_refunded").and_then(|v| v.as_i64());
                Ok((st, amt, cur, ref_amt))
            }
            "paystack" => {
                let sec = get_setting(pool, "paystack_secretkey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let resp: Value = client
                    .get(format!("https://api.paystack.co/transaction/verify/{pref}"))
                    .bearer_auth(&sec)
                    .send()
                    .await
                    .map_err(|e| e.to_string())?
                    .json()
                    .await
                    .map_err(|e| e.to_string())?;
                let data = resp.get("data").unwrap_or(&Value::Null);
                let st = data
                    .get("status")
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .to_string();
                let amt = data.get("amount").and_then(|v| v.as_i64()).unwrap_or(0);
                let cur = data
                    .get("currency")
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .to_ascii_uppercase();
                Ok((st, amt, cur, None))
            }
            _ => Err("Provider reconciliation not supported for this gateway.".to_string()),
        }
    }
    .await;

    match provider_fetch {
        Ok((p_status, p_amt, p_curr, p_refunded)) => {
            let status_ok = matches!(
                (gateway.as_str(), p_status.as_str()),
                ("stripe", "succeeded") | ("razorpay", "captured") | ("paystack", "success")
            );
            let amt_ok = p_amt == amount_minor;
            let curr_ok = p_curr == currency.to_ascii_uppercase();
            let ref_ok = p_refunded.map(|r| r == local_refunded);
            let result = if status_ok && amt_ok && curr_ok && ref_ok.unwrap_or(true) {
                "matched"
            } else {
                "mismatch"
            };
            let run_id = repository::insert_reconciliation_run_matched(
                pool,
                id,
                admin_id,
                &p_status,
                p_amt,
                &p_curr,
                p_refunded,
                local_refunded,
                amt_ok,
                curr_ok,
                status_ok,
                ref_ok,
                result,
            )
            .await?;

            Ok((
                200,
                json!({
                    "data": {
                        "run_id": run_id,
                        "result": result,
                        "provider_status": p_status,
                        "provider_amount_minor": p_amt,
                        "provider_currency": p_curr,
                        "local_amount_minor": amount_minor,
                        "local_currency": currency.to_ascii_uppercase(),
                        "refunds_match": ref_ok,
                        "local_refunded_minor": local_refunded,
                    }
                }),
            ))
        }
        Err(_) => {
            let run_id =
                repository::insert_reconciliation_run_unavailable(pool, id, admin_id).await?;
            Ok((
                202,
                json!({
                    "data": {
                        "run_id": run_id,
                        "result": "unavailable",
                        "message": "Provider reconciliation could not be completed.",
                    }
                }),
            ))
        }
    }
}

pub(crate) async fn admin_finance_refunds(
    pool: &MySqlPool,
    query: PageQuery,
) -> Result<Value, SubscriptionError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let total = repository::count_refund_requests(pool, &query.status).await?;
    let rows = repository::list_refund_requests(pool, &query.status, per_page, offset).await?;

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(json!({
        "data": rows.iter().map(present_refund).collect::<Vec<_>>(),
        "current_page": page,
        "per_page": per_page,
        "total": total,
        "last_page": last_page,
    }))
}

pub(crate) async fn admin_finance_request_refund(
    pool: &MySqlPool,
    admin_id: u64,
    req: RequestRefundReq,
) -> Result<Value, SubscriptionError> {
    if req.amount_minor < 1
        || req.reason.trim().len() < 5
        || Uuid::parse_str(req.idempotency_key.trim()).is_err()
    {
        return Err(ApiError::BadRequest("invalid refund request payload").into());
    }

    let mut tx = pool.begin().await?;
    if let Some(ex) =
        repository::find_refund_by_idempotency_key_tx(&mut tx, req.idempotency_key.trim()).await?
    {
        if ex.requested_by != admin_id {
            return Err(ApiError::Conflict(
                "This idempotency key belongs to another refund request.",
            )
            .into());
        }
        if ex.verified_payment_id != req.verified_payment_id || ex.amount_minor != req.amount_minor
        {
            return Err(ApiError::Conflict(
                "Idempotency key was reused with different refund details.",
            )
            .into());
        }
        tx.commit().await?;
        return Ok(json!({
            "data": present_refund(&ex),
            "message": "Refund request is awaiting an independent approval.",
        }));
    }

    let Some((pid, gateway, p_amount_minor, p_curr, ftype, fulfilled_at)) =
        repository::lock_verified_payment_for_refund_tx(&mut tx, req.verified_payment_id).await?
    else {
        return Err(ApiError::NotFound.into());
    };
    if fulfilled_at.is_none() || ftype.is_none() {
        return Err(
            ApiError::BadRequest("Only a verified and fulfilled payment can be refunded.").into(),
        );
    }
    if !matches!(gateway.as_str(), "stripe" | "razorpay" | "paystack") {
        return Err(
            ApiError::BadRequest("Refunds are not supported for this payment provider.").into(),
        );
    }

    let reserved = repository::sum_reserved_refunds_tx(&mut tx, pid).await?;
    if reserved + req.amount_minor > p_amount_minor {
        return Err(ApiError::BadRequest(
            "Refund amount exceeds the remaining refundable balance.",
        )
        .into());
    }

    let created = repository::insert_refund_request_tx(
        &mut tx,
        pid,
        req.amount_minor,
        &p_curr.to_ascii_uppercase(),
        req.reason.trim(),
        req.idempotency_key.trim(),
        admin_id,
    )
    .await?;
    tx.commit().await?;

    Ok(json!({
        "data": present_refund(&created),
        "message": "Refund request is awaiting an independent approval.",
    }))
}

pub(crate) async fn admin_finance_review_refund(
    pool: &MySqlPool,
    admin_id: u64,
    refund_id: i64,
    req: ReviewRefundReq,
) -> Result<Value, SubscriptionError> {
    if !matches!(req.decision.as_str(), "approve" | "reject") {
        return Err(ApiError::BadRequest("decision must be approve or reject").into());
    }

    let mut tx = pool.begin().await?;
    let Some(locked) = repository::lock_refund_for_update_tx(&mut tx, refund_id).await? else {
        return Err(ApiError::NotFound.into());
    };
    if locked.requested_by == admin_id {
        return Err(ApiError::Forbidden.into());
    }
    if locked.status != "pending" {
        return Err(ApiError::Conflict("Only pending refund requests can be reviewed.").into());
    }

    let new_status = if req.decision == "approve" {
        "approved"
    } else {
        "rejected"
    };
    let failure_msg = if req.decision == "reject" {
        Some(
            req.review_note
                .unwrap_or_else(|| "Rejected by reviewer.".to_string()),
        )
    } else {
        None
    };

    let updated =
        repository::update_refund_review_tx(&mut tx, refund_id, new_status, admin_id, &failure_msg)
            .await?;
    tx.commit().await?;

    Ok(json!({ "data": present_refund(&updated) }))
}

pub(crate) async fn admin_finance_execute_refund(
    pool: &MySqlPool,
    refund_id: i64,
) -> Result<(u16, Value), SubscriptionError> {
    let mut tx = pool.begin().await?;
    let Some(locked) = repository::lock_refund_for_update_tx(&mut tx, refund_id).await? else {
        return Err(ApiError::NotFound.into());
    };
    if !matches!(locked.status.as_str(), "approved" | "processing") {
        return Err(ApiError::Conflict("Only approved refunds can be executed.").into());
    }

    let Some((gateway, provider_ref, pay_currency)) =
        repository::fetch_payment_gateway_ref_currency_tx(&mut tx, locked.verified_payment_id)
            .await?
    else {
        return Err(ApiError::NotFound.into());
    };
    if !matches!(gateway.as_str(), "stripe" | "razorpay" | "paystack") {
        return Err(ApiError::BadRequest(
            "Refund execution is not supported for this payment provider.",
        )
        .into());
    }

    repository::mark_refund_processing_tx(&mut tx, refund_id).await?;
    tx.commit().await?;

    let idem_key = format!("refund-{}", locked.idempotency_key);
    let client = Client::new();
    let provider_res: Result<(Option<String>, String), String> = async {
        match gateway.as_str() {
            "stripe" => {
                let secret = get_setting(pool, "stripe_secretkey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let resp: Value = client
                    .post("https://api.stripe.com/v1/refunds")
                    .bearer_auth(&secret)
                    .header("Idempotency-Key", &idem_key)
                    .form(&[
                        ("payment_intent", provider_ref.as_str()),
                        ("amount", &locked.amount_minor.to_string()),
                        ("metadata[refund_request_id]", &refund_id.to_string()),
                    ])
                    .send()
                    .await
                    .map_err(|e| e.to_string())?
                    .json()
                    .await
                    .map_err(|e| e.to_string())?;
                let pid = resp.get("id").and_then(|v| v.as_str()).map(str::to_string);
                let st = resp
                    .get("status")
                    .and_then(|v| v.as_str())
                    .unwrap_or("pending")
                    .to_string();
                Ok((pid, st))
            }
            "razorpay" => {
                let key = get_setting(pool, "razorpay_publickey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let secret = get_setting(pool, "razorpay_secretkey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let resp: Value = client
                    .post(format!(
                        "https://api.razorpay.com/v1/payments/{provider_ref}/refund"
                    ))
                    .basic_auth(&key, Some(&secret))
                    .header("X-Refund-Idempotency", &idem_key)
                    .json(&json!({
                        "amount": locked.amount_minor,
                        "notes": { "refund_request_id": refund_id.to_string() },
                    }))
                    .send()
                    .await
                    .map_err(|e| e.to_string())?
                    .json()
                    .await
                    .map_err(|e| e.to_string())?;
                let pid = resp.get("id").and_then(|v| v.as_str()).map(str::to_string);
                let st = resp
                    .get("status")
                    .and_then(|v| v.as_str())
                    .unwrap_or("pending")
                    .to_string();
                Ok((pid, st))
            }
            "paystack" => {
                let secret = get_setting(pool, "paystack_secretkey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let resp: Value = client
                    .post("https://api.paystack.co/refund")
                    .bearer_auth(&secret)
                    .json(&json!({
                        "transaction": provider_ref,
                        "amount": locked.amount_minor,
                        "currency": pay_currency.to_ascii_uppercase(),
                        "reference": idem_key,
                        "merchant_note": format!("Approved OTT refund request {refund_id}"),
                    }))
                    .send()
                    .await
                    .map_err(|e| e.to_string())?
                    .json()
                    .await
                    .map_err(|e| e.to_string())?;
                let data = resp.get("data").unwrap_or(&Value::Null);
                let pid = data.get("id").map(|v| v.to_string());
                let st = data
                    .get("status")
                    .and_then(|v| v.as_str())
                    .unwrap_or("pending")
                    .to_string();
                Ok((pid, st))
            }
            _ => Err("Unsupported gateway".to_string()),
        }
    }
    .await;

    match provider_res {
        Ok((provider_refund_id, raw_status)) => {
            let final_status = match raw_status.to_ascii_lowercase().as_str() {
                "succeeded" | "processed" | "success" => "succeeded",
                "failed" | "canceled" | "cancelled" | "rejected" => "failed",
                _ => "processing",
            };
            repository::finalize_refund_execution(
                pool,
                refund_id,
                final_status,
                &provider_refund_id,
            )
            .await?;

            let fresh = repository::fetch_refund_by_id(pool, refund_id).await?;
            let code = if final_status == "succeeded" {
                200
            } else {
                202
            };
            let msg = if final_status == "succeeded" {
                "Refund completed."
            } else {
                "Refund submitted to the provider."
            };
            Ok((
                code,
                json!({ "data": present_refund(&fresh), "message": msg }),
            ))
        }
        Err(_) => {
            let fresh = repository::fetch_refund_by_id(pool, refund_id).await?;
            Ok((
                202,
                json!({
                    "data": present_refund(&fresh),
                    "message": "The provider response is uncertain. Retry uses the same idempotency key and will not create a duplicate refund.",
                }),
            ))
        }
    }
}

pub(crate) async fn admin_finance_disputes(
    pool: &MySqlPool,
    query: PageQuery,
) -> Result<Value, SubscriptionError> {
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let total = repository::count_disputes(pool).await?;
    let rows = repository::list_disputes(pool, per_page, offset).await?;

    let data: Vec<Value> = rows
        .into_iter()
        .map(|(id, gw, did, pref, vpid, amt, cur, st, reason, ua)| {
            json!({
                "id": id,
                "gateway": gw,
                "provider_dispute_id": did,
                "provider_reference": pref,
                "verified_payment_id": vpid,
                "amount_minor": amt,
                "currency": cur,
                "status": st,
                "reason": reason,
                "updated_at": ua.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
            })
        })
        .collect();
    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok(json!({
        "data": data,
        "current_page": page,
        "per_page": per_page,
        "total": total,
        "last_page": last_page,
    }))
}

pub(crate) async fn admin_finance_failed_events(
    pool: &MySqlPool,
) -> Result<Value, SubscriptionError> {
    let rows = repository::list_failed_provider_events(pool).await?;
    let data: Vec<Value> = rows
        .into_iter()
        .map(|(id, gw, eid, etype, pref, st, att, fc, ua)| {
            json!({
                "id": id,
                "gateway": gw,
                "event_id": eid,
                "event_type": etype,
                "provider_reference": pref,
                "status": st,
                "attempts": att,
                "failure_code": fc,
                "updated_at": ua.format("%Y-%m-%d %H:%M:%S").to_string(),
            })
        })
        .collect();
    Ok(json!({ "data": data }))
}

pub(crate) async fn admin_finance_reconciliation(
    pool: &MySqlPool,
) -> Result<Value, SubscriptionError> {
    let (missing_ledger, refund_by_curr, open_disputes, refund_balance_rows) =
        repository::get_reconciliation_summary_data(pool).await;
    Ok(json!({
        "data": {
            "verified_fulfillments_missing_ledger": missing_ledger,
            "refund_amounts_by_currency": refund_by_curr.into_iter().map(|(c, a, cnt)| json!({
                "currency": c, "amount_minor": a, "refunds": cnt,
            })).collect::<Vec<_>>(),
            "open_disputes": open_disputes,
            "refund_balance_rows": refund_balance_rows,
        }
    }))
}

pub(crate) async fn admin_finance_reconciliation_history(
    pool: &MySqlPool,
) -> Result<Value, SubscriptionError> {
    let rows = repository::list_reconciliation_history(pool).await?;
    let data: Vec<Value> = rows
        .into_iter()
        .map(|r| {
            json!({
                "id": r.id,
                "verified_payment_id": r.verified_payment_id,
                "gateway": r.gateway,
                "provider_reference": r.provider_reference,
                "provider_status": r.provider_status,
                "provider_amount_minor": r.provider_amount_minor,
                "provider_currency": r.provider_currency,
                "provider_refunded_minor": r.provider_refunded_minor,
                "local_refunded_minor": r.local_refunded_minor,
                "refunds_match": r.refunds_match.map(|v| v == 1),
                "amount_matches": r.amount_matches.map(|v| v == 1),
                "currency_matches": r.currency_matches.map(|v| v == 1),
                "status_matches": r.status_matches.map(|v| v == 1),
                "result": r.result,
                "failure_code": r.failure_code,
                "created_at": r.created_at.map(|d| d.format("%Y-%m-%d %H:%M:%S").to_string()),
                "performer_first_name": r.performer_first_name,
                "performer_last_name": r.performer_last_name,
                "performer_email": r.performer_email,
            })
        })
        .collect();
    Ok(json!({ "data": data }))
}

pub(crate) async fn admin_finance_reports(
    pool: &MySqlPool,
    query: DateRangeQuery,
) -> Result<Value, SubscriptionError> {
    let payments = repository::fetch_finance_report_payments(pool, &query.from, &query.to).await?;
    let refunds = repository::fetch_finance_report_refunds(pool, &query.from, &query.to).await?;

    Ok(json!({
        "data": {
            "payments": payments.into_iter().map(|(day, gw, cur, cnt, gross)| json!({
                "settlement_day": day, "gateway": gw, "currency": cur,
                "paid_count": cnt, "gross_minor": gross,
            })).collect::<Vec<_>>(),
            "refunds": refunds.into_iter().map(|(day, cur, cnt, ref_m)| json!({
                "settlement_day": day, "currency": cur,
                "refund_count": cnt, "refund_minor": ref_m,
            })).collect::<Vec<_>>(),
        }
    }))
}
