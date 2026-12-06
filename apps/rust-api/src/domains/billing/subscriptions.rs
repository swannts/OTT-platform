use axum::{
    extract::{Path, Query, State},
    http::{header, HeaderMap, StatusCode},
    response::IntoResponse,
    routing::{get, post, put},
    Json, Router,
};
use chrono::{NaiveDateTime, Utc};
use reqwest::Client;
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::{FromRow, MySql, MySqlPool, Transaction};
use uuid::Uuid;

use crate::{
    domains::billing::payments::currency_multiplier,
    shared::{
        authenticate, get_setting, has_permission, ok_response, pagination_bounds,
        require_admin_permission,
    },
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        // Legacy / Frontend Subscription Endpoints
        .route("/api/plan-list", get(legacy_plan_list))
        .route(
            "/api/save-subscription-details",
            post(save_subscription_details),
        )
        .route(
            "/api/user-subscription_histroy",
            get(get_user_subscription_history),
        )
        .route("/api/cancle-subscription", post(legacy_cancel_subscription))
        // Admin Subscriptions
        .route(
            "/api/admin/subscriptions/overview",
            get(admin_subscriptions_overview),
        )
        .route(
            "/api/admin/subscriptions/plans",
            get(admin_plans_index).post(admin_plans_store),
        )
        .route(
            "/api/admin/subscriptions/pricing-options",
            get(admin_pricing_options),
        )
        .route(
            "/api/admin/subscriptions/plans/{plan}",
            put(admin_plans_update),
        )
        .route(
            "/api/admin/subscriptions/plans/{plan}/archive",
            post(admin_plans_archive),
        )
        .route(
            "/api/admin/subscriptions/subscribers",
            get(admin_subscribers),
        )
        .route(
            "/api/admin/subscriptions/performance",
            get(admin_performance),
        )
        .route(
            "/api/admin/subscriptions/entitlement-simulation",
            post(admin_entitlement_simulation),
        )
        .route(
            "/api/admin/subscriptions/coupons",
            get(admin_coupons_index).post(admin_coupons_store),
        )
        .route(
            "/api/admin/subscriptions/coupons/{coupon}",
            put(admin_coupons_update),
        )
        .route(
            "/api/admin/subscriptions/coupons/{coupon}/archive",
            post(admin_coupons_archive),
        )
        // Admin Finance
        .route("/api/admin/finance/overview", get(admin_finance_overview))
        .route("/api/admin/finance/dashboard", get(admin_finance_dashboard))
        .route("/api/admin/finance/payments", get(admin_finance_payments))
        .route(
            "/api/admin/finance/payments/export",
            get(admin_finance_export),
        )
        .route(
            "/api/admin/finance/payments/{payment}",
            get(admin_finance_payment_detail),
        )
        .route(
            "/api/admin/finance/payments/{payment}/invoice",
            get(admin_finance_invoice),
        )
        .route(
            "/api/admin/finance/payments/{payment}/reconcile",
            post(admin_finance_reconcile_payment),
        )
        .route(
            "/api/admin/finance/refunds",
            get(admin_finance_refunds).post(admin_finance_request_refund),
        )
        .route(
            "/api/admin/finance/refunds/{refund}/review",
            post(admin_finance_review_refund),
        )
        .route(
            "/api/admin/finance/refunds/{refund}/execute",
            post(admin_finance_execute_refund),
        )
        .route("/api/admin/finance/disputes", get(admin_finance_disputes))
        .route(
            "/api/admin/finance/failed-events",
            get(admin_finance_failed_events),
        )
        .route(
            "/api/admin/finance/reconciliation",
            get(admin_finance_reconciliation),
        )
        .route(
            "/api/admin/finance/reconciliation/history",
            get(admin_finance_reconciliation_history),
        )
        .route("/api/admin/finance/reports", get(admin_finance_reports))
}

fn json_err(status: StatusCode, message: &str) -> (StatusCode, Json<Value>) {
    (
        status,
        Json(json!({
            "status": false,
            "message": message,
        })),
    )
}

// ---------------------------------------------------------------------------
// Legacy / Frontend Subscription Endpoints
// ---------------------------------------------------------------------------
#[derive(Default, Deserialize)]
struct PageQuery {
    page: Option<u64>,
    per_page: Option<u64>,
    search: Option<String>,
    status: Option<String>,
    plan_id: Option<i64>,
}

#[derive(FromRow)]
struct PlanSummaryRow {
    id: i64,
    public_id: Option<String>,
    name: String,
    name_translations: Option<String>,
    identifier: Option<String>,
    price: f64,
    discount: Option<i8>,
    discount_percentage: Option<f64>,
    total_price: Option<f64>,
    level: i32,
    duration: Option<String>,
    duration_value: Option<i32>,
    trial_days: Option<i32>,
    description: Option<String>,
    status: i8,
}

async fn legacy_plan_list(
    State(state): State<AppState>,
    Query(query): Query<PageQuery>,
) -> Result<impl IntoResponse, ApiError> {
    let (_page, per_page, offset) = pagination_bounds(query.page, query.per_page, 10);
    let rows: Vec<PlanSummaryRow> = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE status = 1 AND deleted_at IS NULL \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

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

    Ok(ok_response("Plan List", Value::Array(items)))
}

async fn save_subscription_details(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    let _user = authenticate(&state, &headers).await?;
    Ok(json_err(
        StatusCode::GONE,
        "Direct client payment recording is no longer supported.",
    ))
}

#[derive(FromRow)]
struct SubHistoryRow {
    id: i64,
    plan_id: i64,
    user_id: i64,
    start_date: Option<NaiveDateTime>,
    end_date: Option<NaiveDateTime>,
    status: String,
    amount: Option<f64>,
    discount_percentage: Option<f64>,
    total_amount: Option<f64>,
    name: Option<String>,
    identifier: Option<String>,
    #[sqlx(rename = "type")]
    sub_type: Option<String>,
    duration: Option<i32>,
    level: Option<i32>,
}

async fn get_user_subscription_history(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let rows: Vec<SubHistoryRow> = sqlx::query_as(
        "SELECT id, plan_id, user_id, start_date, end_date, status, \
                CAST(amount AS DOUBLE) AS amount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_amount AS DOUBLE) AS total_amount, \
                name, identifier, `type`, duration, level \
         FROM subscriptions WHERE user_id = ? AND deleted_at IS NULL \
         ORDER BY created_at DESC",
    )
    .bind(user.id)
    .fetch_all(&state.pool)
    .await?;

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

    Ok(ok_response(
        "User subscription history retrieved successfully.",
        Value::Array(items),
    ))
}

#[derive(Deserialize)]
struct LegacyCancelReq {
    id: i64,
}

async fn legacy_cancel_subscription(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<LegacyCancelReq>,
) -> impl IntoResponse {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };

    let mut tx = match state.pool.begin().await {
        Ok(tx) => tx,
        Err(_) => {
            return json_err(StatusCode::SERVICE_UNAVAILABLE, "Database error").into_response()
        }
    };

    let sub_id: Option<i64> = sqlx::query_scalar(
        "SELECT id FROM subscriptions WHERE id = ? AND user_id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(req.id)
    .bind(user.id)
    .fetch_optional(&mut *tx)
    .await
    .ok()
    .flatten();

    let Some(sub_id) = sub_id else {
        return json_err(
            StatusCode::NOT_FOUND,
            "No active subscription found to cancel.",
        )
        .into_response();
    };

    let _ = sqlx::query(
        "UPDATE subscriptions SET status = 'cancel', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(sub_id)
    .execute(&mut *tx)
    .await;
    let _ =
        sqlx::query("UPDATE users SET is_subscribe = 0, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(user.id)
            .execute(&mut *tx)
            .await;
    let _ = tx.commit().await;

    ok_response("Subscription cancelled successfully.", json!(sub_id)).into_response()
}

// ---------------------------------------------------------------------------
// Admin Subscriptions
// ---------------------------------------------------------------------------
async fn admin_subscriptions_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("subscriptions.view")).await?;
    let plans: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM plan WHERE deleted_at IS NULL")
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);
    let active_subs: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND deleted_at IS NULL",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);
    let subscribed_accounts: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM users WHERE is_subscribe = 1 AND deleted_at IS NULL",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": {
                "plans": plans,
                "active_subscriptions": active_subs,
                "subscribed_accounts": subscribed_accounts,
            }
        })),
    ))
}

async fn load_plan_entitlements(pool: &MySqlPool, plan_id: i64) -> Value {
    let rows: Vec<(Option<String>, Option<i8>, Option<String>)> = sqlx::query_as(
        "SELECT COALESCE(m.limitation_slug, l.slug) AS slug, m.limitation_value, m.`limit` \
         FROM planlimitation_mapping m \
         LEFT JOIN planlimitation l ON l.id = m.planlimitation_id \
         WHERE m.plan_id = ? AND m.deleted_at IS NULL",
    )
    .bind(plan_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default();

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
    let rows: Vec<(String, String, f64)> = sqlx::query_as(
        "SELECT country_code, currency_code, CAST(amount AS DOUBLE) AS amount \
         FROM plan_regional_prices WHERE plan_id = ?",
    )
    .bind(plan_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default();

    rows.into_iter()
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

async fn admin_plans_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("subscriptions.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let search = query.search.unwrap_or_default().trim().to_string();
    let pattern = format!("%{search}%");
    let status_filter: Option<i8> = match query.status.as_deref() {
        Some("active") => Some(1),
        Some("archived") => Some(0),
        _ => None,
    };

    let total: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM plan WHERE deleted_at IS NULL \
         AND (? = '' OR name LIKE ? OR identifier LIKE ?) \
         AND (? IS NULL OR status = ?)",
    )
    .bind(&search)
    .bind(&pattern)
    .bind(&pattern)
    .bind(status_filter)
    .bind(status_filter)
    .fetch_one(&state.pool)
    .await?;

    let rows: Vec<PlanSummaryRow> = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE deleted_at IS NULL \
           AND (? = '' OR name LIKE ? OR identifier LIKE ?) \
           AND (? IS NULL OR status = ?) \
         ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(&search)
    .bind(&pattern)
    .bind(&pattern)
    .bind(status_filter)
    .bind(status_filter)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let mut data = Vec::with_capacity(rows.len());
    for row in &rows {
        let count: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM subscriptions WHERE plan_id = ? AND deleted_at IS NULL",
        )
        .bind(row.id)
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);
        data.push(present_admin_plan(&state.pool, row, Some(count)).await);
    }

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": data,
            "current_page": page,
            "per_page": per_page,
            "total": total,
            "last_page": last_page,
        })),
    ))
}

async fn admin_pricing_options(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("subscriptions.view")).await?;

    let countries: Vec<(String, String)> = sqlx::query_as(
        "SELECT UPPER(code) AS code, name FROM countries \
         WHERE status = 1 AND deleted_at IS NULL AND code IS NOT NULL ORDER BY name ASC",
    )
    .fetch_all(&state.pool)
    .await?;

    let currencies: Vec<(String, String, i32)> = sqlx::query_as(
        "SELECT UPPER(currency_code) AS code, currency_name, no_of_decimal \
         FROM currencies WHERE deleted_at IS NULL AND no_of_decimal IN (0, 2) ORDER BY currency_code ASC",
    )
    .fetch_all(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": {
                "countries": countries.into_iter().map(|(c, n)| json!({"code": c, "name": n})).collect::<Vec<_>>(),
                "currencies": currencies.into_iter().map(|(c, n, dp)| json!({"code": c, "name": n, "decimal_places": dp})).collect::<Vec<_>>(),
            }
        })),
    ))
}

#[derive(Deserialize)]
struct PlanLimitsInput {
    device_limit: Option<i64>,
    profile_limit: Option<i64>,
    simultaneous_streams: Option<i64>,
    max_video_quality: Option<i64>,
}

#[derive(Deserialize)]
struct RegionalPriceInput {
    country_code: String,
    currency_code: String,
    amount: f64,
}

#[derive(Deserialize)]
struct StorePlanReq {
    name: String,
    name_translations: Option<Value>,
    identifier: Option<String>,
    price: f64,
    level: i32,
    duration: String,
    duration_value: i32,
    trial_days: Option<i32>,
    limits: Option<PlanLimitsInput>,
    description: Option<String>,
    status: Option<bool>,
    regional_prices: Option<Vec<RegionalPriceInput>>,
}

async fn sync_plan_limits_tx(
    tx: &mut Transaction<'_, MySql>,
    plan_id: i64,
    limits: &PlanLimitsInput,
) -> Result<(), ApiError> {
    let pairs = [
        ("device-limit", limits.device_limit),
        ("profile-limit", limits.profile_limit),
        ("simultaneous-streams", limits.simultaneous_streams),
        ("max-video-quality", limits.max_video_quality),
    ];
    for (slug, val_opt) in pairs {
        let Some(val) = val_opt else {
            continue;
        };
        let def_id: Option<i64> = sqlx::query_scalar(
            "SELECT id FROM planlimitation WHERE slug = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(slug)
        .fetch_optional(&mut **tx)
        .await?;
        let Some(def_id) = def_id else {
            return Err(ApiError::Conflict(
                "Plan limitation definition is not installed.",
            ));
        };
        let existing: Option<i64> = sqlx::query_scalar(
            "SELECT id FROM planlimitation_mapping WHERE plan_id = ? AND planlimitation_id = ? LIMIT 1",
        )
        .bind(plan_id)
        .bind(def_id)
        .fetch_optional(&mut **tx)
        .await?;
        let limit_str = val.to_string();
        if let Some(mid) = existing {
            sqlx::query(
                "UPDATE planlimitation_mapping \
                 SET limitation_slug = ?, limitation_value = 1, `limit` = ?, updated_at = UTC_TIMESTAMP() \
                 WHERE id = ?",
            )
            .bind(slug)
            .bind(&limit_str)
            .bind(mid)
            .execute(&mut **tx)
            .await?;
        } else {
            sqlx::query(
                "INSERT INTO planlimitation_mapping \
                 (plan_id, planlimitation_id, limitation_slug, limitation_value, `limit`, created_at, updated_at) \
                 VALUES (?, ?, ?, 1, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            )
            .bind(plan_id)
            .bind(def_id)
            .bind(slug)
            .bind(&limit_str)
            .execute(&mut **tx)
            .await?;
        }
    }
    Ok(())
}

async fn sync_regional_prices_tx(
    tx: &mut Transaction<'_, MySql>,
    plan_id: i64,
    prices: &[RegionalPriceInput],
) -> Result<(), ApiError> {
    sqlx::query("DELETE FROM plan_regional_prices WHERE plan_id = ?")
        .bind(plan_id)
        .execute(&mut **tx)
        .await?;
    for rp in prices {
        sqlx::query(
            "INSERT INTO plan_regional_prices \
             (plan_id, country_code, currency_code, amount, created_at, updated_at) \
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(plan_id)
        .bind(rp.country_code.to_ascii_uppercase())
        .bind(rp.currency_code.to_ascii_uppercase())
        .bind(rp.amount)
        .execute(&mut **tx)
        .await?;
    }
    Ok(())
}

async fn admin_plans_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<StorePlanReq>,
) -> Result<impl IntoResponse, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("subscriptions.plans.create")).await?;
    if req.trial_days.is_some()
        && !has_permission(&state.pool, admin.id, "subscriptions.trials.manage").await?
    {
        return Err(ApiError::Forbidden);
    }
    if req.name.trim().is_empty()
        || req.price < 0.0
        || !matches!(req.duration.as_str(), "day" | "week" | "month" | "year")
        || req.duration_value < 1
    {
        return Err(ApiError::BadRequest("invalid plan parameters"));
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

    let mut tx = state.pool.begin().await?;
    let res = sqlx::query(
        "INSERT INTO plan \
         (public_id, name, name_translations, identifier, price, level, duration, duration_value, \
          trial_days, description, status, created_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&public_id)
    .bind(req.name.trim())
    .bind(&translations_str)
    .bind(&identifier)
    .bind(req.price)
    .bind(req.level)
    .bind(&req.duration)
    .bind(req.duration_value)
    .bind(req.trial_days.unwrap_or(0))
    .bind(&req.description)
    .bind(status_val)
    .bind(admin.id)
    .execute(&mut *tx)
    .await?;

    let plan_id = res.last_insert_id() as i64;
    if let Some(ref limits) = req.limits {
        sync_plan_limits_tx(&mut tx, plan_id, limits).await?;
    }
    if let Some(ref rp) = req.regional_prices {
        sync_regional_prices_tx(&mut tx, plan_id, rp).await?;
    }
    tx.commit().await?;

    let row: PlanSummaryRow = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE id = ?",
    )
    .bind(plan_id)
    .fetch_one(&state.pool)
    .await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": present_admin_plan(&state.pool, &row, None).await })),
    ))
}

#[derive(Deserialize)]
struct UpdatePlanReq {
    name: Option<String>,
    name_translations: Option<Value>,
    identifier: Option<String>,
    price: Option<f64>,
    level: Option<i32>,
    duration: Option<String>,
    duration_value: Option<i32>,
    trial_days: Option<i32>,
    limits: Option<PlanLimitsInput>,
    description: Option<String>,
    regional_prices: Option<Vec<RegionalPriceInput>>,
}

async fn admin_plans_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(plan_id): Path<i64>,
    Json(req): Json<UpdatePlanReq>,
) -> Result<impl IntoResponse, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("subscriptions.plans.update")).await?;
    if req.trial_days.is_some()
        && !has_permission(&state.pool, admin.id, "subscriptions.trials.manage").await?
    {
        return Err(ApiError::Forbidden);
    }

    let mut tx = state.pool.begin().await?;
    let existing: Option<PlanSummaryRow> = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(plan_id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(existing) = existing else {
        return Err(ApiError::NotFound);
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

    sqlx::query(
        "UPDATE plan \
         SET name = ?, name_translations = ?, identifier = ?, price = ?, level = ?, \
             duration = ?, duration_value = ?, trial_days = ?, description = ?, \
             updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&name)
    .bind(&translations)
    .bind(&identifier)
    .bind(price)
    .bind(level)
    .bind(&duration)
    .bind(duration_value)
    .bind(trial_days)
    .bind(&description)
    .bind(admin.id)
    .bind(plan_id)
    .execute(&mut *tx)
    .await?;

    if let Some(ref limits) = req.limits {
        sync_plan_limits_tx(&mut tx, plan_id, limits).await?;
    }
    if let Some(ref rp) = req.regional_prices {
        sync_regional_prices_tx(&mut tx, plan_id, rp).await?;
    }
    tx.commit().await?;

    let fresh: PlanSummaryRow = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE id = ?",
    )
    .bind(plan_id)
    .fetch_one(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({ "data": present_admin_plan(&state.pool, &fresh, None).await })),
    ))
}

async fn admin_plans_archive(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(plan_id): Path<i64>,
) -> Result<impl IntoResponse, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("subscriptions.plans.archive")).await?;
    let status: Option<i8> =
        sqlx::query_scalar("SELECT status FROM plan WHERE id = ? AND deleted_at IS NULL LIMIT 1")
            .bind(plan_id)
            .fetch_optional(&state.pool)
            .await?;
    let Some(status) = status else {
        return Err(ApiError::NotFound);
    };
    if status == 0 {
        return Err(ApiError::Conflict("This plan is already archived."));
    }

    sqlx::query(
        "UPDATE plan SET status = 0, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(admin.id)
    .bind(plan_id)
    .execute(&state.pool)
    .await?;

    let fresh: PlanSummaryRow = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE id = ?",
    )
    .bind(plan_id)
    .fetch_one(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": present_admin_plan(&state.pool, &fresh, None).await,
            "message": "Plan archived. Existing subscription snapshots are preserved.",
        })),
    ))
}

#[derive(FromRow)]
struct AdminSubscriberRow {
    id: i64,
    user_id: i64,
    plan_id: i64,
    name: Option<String>,
    identifier: Option<String>,
    status: String,
    start_date: Option<NaiveDateTime>,
    end_date: Option<NaiveDateTime>,
    amount: Option<f64>,
    level: Option<i32>,
    plan_name: Option<String>,
    plan_identifier: Option<String>,
}

async fn admin_subscribers(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("subscriptions.subscribers.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);

    let total: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM subscriptions WHERE deleted_at IS NULL \
         AND (? IS NULL OR status = ?) AND (? IS NULL OR plan_id = ?)",
    )
    .bind(&query.status)
    .bind(&query.status)
    .bind(query.plan_id)
    .bind(query.plan_id)
    .fetch_one(&state.pool)
    .await?;

    let rows: Vec<AdminSubscriberRow> = sqlx::query_as(
        "SELECT s.id, s.user_id, s.plan_id, s.name, s.identifier, s.status, \
                s.start_date, s.end_date, CAST(s.amount AS DOUBLE) AS amount, s.level, \
                p.name AS plan_name, p.identifier AS plan_identifier \
         FROM subscriptions s \
         LEFT JOIN plan p ON p.id = s.plan_id \
         WHERE s.deleted_at IS NULL \
           AND (? IS NULL OR s.status = ?) \
           AND (? IS NULL OR s.plan_id = ?) \
         ORDER BY s.id DESC LIMIT ? OFFSET ?",
    )
    .bind(&query.status)
    .bind(&query.status)
    .bind(query.plan_id)
    .bind(query.plan_id)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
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

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": data,
            "current_page": page,
            "per_page": per_page,
            "total": total,
            "last_page": last_page,
        })),
    ))
}

async fn admin_performance(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("subscriptions.view")).await?;

    let plans: Vec<PlanSummaryRow> = sqlx::query_as(
        "SELECT id, public_id, name, CAST(name_translations AS CHAR) AS name_translations, \
                identifier, CAST(price AS DOUBLE) AS price, discount, \
                CAST(discount_percentage AS DOUBLE) AS discount_percentage, \
                CAST(total_price AS DOUBLE) AS total_price, level, duration, duration_value, \
                trial_days, description, status \
         FROM plan WHERE deleted_at IS NULL ORDER BY level ASC",
    )
    .fetch_all(&state.pool)
    .await?;

    let rev_rows: Vec<(i64, Option<String>, i64, f64)> = sqlx::query_as(
        "SELECT s.plan_id, t.currency_code, COUNT(t.id) AS paid_transactions, \
                COALESCE(SUM(CAST(t.amount AS DOUBLE)), 0) AS gross_revenue \
         FROM subscriptions_transactions t \
         JOIN subscriptions s ON s.id = t.subscriptions_id \
         WHERE t.payment_status = 'paid' AND t.deleted_at IS NULL AND s.deleted_at IS NULL \
         GROUP BY s.plan_id, t.currency_code",
    )
    .fetch_all(&state.pool)
    .await
    .unwrap_or_default();

    let mut out = Vec::with_capacity(plans.len());
    for p in plans {
        let active_subs: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM subscriptions WHERE plan_id = ? AND status = 'active' AND deleted_at IS NULL",
        )
        .bind(p.id)
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);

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

    Ok((StatusCode::OK, Json(json!({ "data": out }))))
}

#[derive(Deserialize)]
struct SimulateReq {
    plan_id: i64,
    required_plan_level: i32,
    profile_count: Option<i64>,
    device_count: Option<i64>,
    stream_count: Option<i64>,
    requested_video_quality: Option<i64>,
}

async fn admin_entitlement_simulation(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<SimulateReq>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("subscriptions.view")).await?;
    let plan: Option<(i32, i8)> = sqlx::query_as(
        "SELECT level, status FROM plan WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(req.plan_id)
    .fetch_optional(&state.pool)
    .await?;
    let Some((level, status)) = plan else {
        return Err(ApiError::NotFound);
    };

    let entitlements = load_plan_entitlements(&state.pool, req.plan_id).await;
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
    Ok((
        StatusCode::OK,
        Json(json!({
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
        })),
    ))
}

#[derive(FromRow)]
struct AdminCouponRow {
    id: i64,
    code: String,
    discount: f64,
    discount_type: String,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
    start_date: Option<String>,
    expire_date: Option<String>,
    description: Option<String>,
    status: i8,
}

async fn load_coupon_plans(pool: &MySqlPool, coupon_id: i64) -> Vec<Value> {
    let rows: Vec<(i64, String, Option<String>)> = sqlx::query_as(
        "SELECT p.id, p.name, p.identifier \
         FROM coupon_subscription_plan m \
         JOIN plan p ON p.id = m.subscription_plan_id \
         WHERE m.coupon_id = ?",
    )
    .bind(coupon_id)
    .fetch_all(pool)
    .await
    .unwrap_or_default();

    rows.into_iter()
        .map(|(id, name, identifier)| {
            json!({
                "id": id,
                "name": name,
                "identifier": identifier,
            })
        })
        .collect()
}

async fn admin_coupons_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("subscriptions.coupons.manage")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let search = query.search.unwrap_or_default().trim().to_string();
    let pattern = format!("%{search}%");
    let status_filter: Option<i8> = match query.status.as_deref() {
        Some("active") => Some(1),
        Some("archived") => Some(0),
        _ => None,
    };

    let total: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM coupons WHERE deleted_at IS NULL \
         AND (? = '' OR code LIKE ?) AND (? IS NULL OR status = ?)",
    )
    .bind(&search)
    .bind(&pattern)
    .bind(status_filter)
    .bind(status_filter)
    .fetch_one(&state.pool)
    .await?;

    let rows: Vec<AdminCouponRow> = sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount, discount_type, \
                max_redemptions, per_user_limit, CAST(start_date AS CHAR) AS start_date, \
                CAST(expire_date AS CHAR) AS expire_date, description, status \
         FROM coupons WHERE deleted_at IS NULL \
           AND (? = '' OR code LIKE ?) AND (? IS NULL OR status = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(&search)
    .bind(&pattern)
    .bind(status_filter)
    .bind(status_filter)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let mut data = Vec::with_capacity(rows.len());
    for c in rows {
        let redemptions_count: i64 =
            sqlx::query_scalar("SELECT COUNT(*) FROM user_coupon_redeem WHERE coupon_id = ?")
                .bind(c.id)
                .fetch_one(&state.pool)
                .await
                .unwrap_or(0);
        let pending_count: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM subscription_coupon_reservations \
             WHERE coupon_id = ? AND status = 'pending' AND expires_at > UTC_TIMESTAMP()",
        )
        .bind(c.id)
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);
        let plans = load_coupon_plans(&state.pool, c.id).await;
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

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": data,
            "current_page": page,
            "per_page": per_page,
            "total": total,
            "last_page": last_page,
        })),
    ))
}

#[derive(Deserialize)]
struct StoreCouponReq {
    code: String,
    discount: f64,
    discount_type: String,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
    start_date: Option<String>,
    expire_date: Option<String>,
    description: Option<String>,
    status: Option<bool>,
    subscription_plan_ids: Vec<i64>,
}

async fn admin_coupons_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<StoreCouponReq>,
) -> Result<impl IntoResponse, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("subscriptions.coupons.manage")).await?;
    if req.code.trim().is_empty()
        || req.discount < 0.0
        || !matches!(req.discount_type.as_str(), "fixed" | "percentage")
        || (req.discount_type == "percentage" && req.discount > 100.0)
        || req.subscription_plan_ids.is_empty()
    {
        return Err(ApiError::BadRequest("invalid coupon payload"));
    }

    let start_date = req
        .start_date
        .unwrap_or_else(|| Utc::now().format("%Y-%m-%d").to_string());
    let status_val: i8 = if req.status.unwrap_or(false) { 1 } else { 0 };

    let mut tx = state.pool.begin().await?;
    let res = sqlx::query(
        "INSERT INTO coupons \
         (code, discount, discount_type, max_redemptions, per_user_limit, start_date, expire_date, \
          description, status, created_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(req.code.trim())
    .bind(req.discount)
    .bind(&req.discount_type)
    .bind(req.max_redemptions)
    .bind(req.per_user_limit)
    .bind(&start_date)
    .bind(&req.expire_date)
    .bind(&req.description)
    .bind(status_val)
    .bind(admin.id)
    .execute(&mut *tx)
    .await?;

    let coupon_id = res.last_insert_id() as i64;
    for pid in &req.subscription_plan_ids {
        sqlx::query(
            "INSERT INTO coupon_subscription_plan (coupon_id, subscription_plan_id) VALUES (?, ?)",
        )
        .bind(coupon_id)
        .bind(pid)
        .execute(&mut *tx)
        .await?;
    }
    tx.commit().await?;

    let plans = load_coupon_plans(&state.pool, coupon_id).await;
    Ok((
        StatusCode::CREATED,
        Json(json!({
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
        })),
    ))
}

#[derive(Deserialize)]
struct UpdateCouponReq {
    code: Option<String>,
    discount: Option<f64>,
    discount_type: Option<String>,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
    start_date: Option<String>,
    expire_date: Option<String>,
    description: Option<String>,
    status: Option<bool>,
    subscription_plan_ids: Option<Vec<i64>>,
}

async fn admin_coupons_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(coupon_id): Path<i64>,
    Json(req): Json<UpdateCouponReq>,
) -> Result<impl IntoResponse, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("subscriptions.coupons.manage")).await?;

    let mut tx = state.pool.begin().await?;
    let existing: Option<AdminCouponRow> = sqlx::query_as(
        "SELECT id, code, CAST(discount AS DOUBLE) AS discount, discount_type, \
                max_redemptions, per_user_limit, CAST(start_date AS CHAR) AS start_date, \
                CAST(expire_date AS CHAR) AS expire_date, description, status \
         FROM coupons WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(coupon_id)
    .fetch_optional(&mut *tx)
    .await?;

    let Some(existing) = existing else {
        return Err(ApiError::NotFound);
    };

    let code = req.code.unwrap_or(existing.code);
    let discount = req.discount.unwrap_or(existing.discount);
    let discount_type = req.discount_type.unwrap_or(existing.discount_type);
    if discount_type == "percentage" && discount > 100.0 {
        return Err(ApiError::BadRequest(
            "percentage discount cannot exceed 100",
        ));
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

    sqlx::query(
        "UPDATE coupons \
         SET code = ?, discount = ?, discount_type = ?, max_redemptions = ?, per_user_limit = ?, \
             start_date = ?, expire_date = ?, description = ?, status = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&code)
    .bind(discount)
    .bind(&discount_type)
    .bind(max_red)
    .bind(per_user)
    .bind(&start_date)
    .bind(&expire_date)
    .bind(&description)
    .bind(status_val)
    .bind(admin.id)
    .bind(coupon_id)
    .execute(&mut *tx)
    .await?;

    if let Some(ref pids) = req.subscription_plan_ids {
        sqlx::query("DELETE FROM coupon_subscription_plan WHERE coupon_id = ?")
            .bind(coupon_id)
            .execute(&mut *tx)
            .await?;
        for pid in pids {
            sqlx::query(
                "INSERT INTO coupon_subscription_plan (coupon_id, subscription_plan_id) VALUES (?, ?)",
            )
            .bind(coupon_id)
            .bind(pid)
            .execute(&mut *tx)
            .await?;
        }
    }
    tx.commit().await?;

    let plans = load_coupon_plans(&state.pool, coupon_id).await;
    Ok((
        StatusCode::OK,
        Json(json!({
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
        })),
    ))
}

async fn admin_coupons_archive(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(coupon_id): Path<i64>,
) -> Result<impl IntoResponse, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("subscriptions.coupons.manage")).await?;
    let status: Option<i8> = sqlx::query_scalar(
        "SELECT status FROM coupons WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(coupon_id)
    .fetch_optional(&state.pool)
    .await?;
    let Some(status) = status else {
        return Err(ApiError::NotFound);
    };
    if status == 0 {
        return Err(ApiError::Conflict("This coupon is already inactive."));
    }

    sqlx::query(
        "UPDATE coupons SET status = 0, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(admin.id)
    .bind(coupon_id)
    .execute(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": { "id": coupon_id, "status": false },
            "message": "Coupon deactivated; redemption history is retained.",
        })),
    ))
}

// ---------------------------------------------------------------------------
// Admin Finance
// ---------------------------------------------------------------------------
async fn admin_finance_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.payments.view")).await?;
    let sub_tx: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM subscriptions_transactions")
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);
    let ppv_tx: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM payperviewstransactions")
        .fetch_one(&state.pool)
        .await
        .unwrap_or(0);

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": {
                "transaction_tables_available": 2,
                "payment_records": sub_tx + ppv_tx,
            }
        })),
    ))
}

async fn admin_finance_dashboard(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.payments.view")).await?;
    let verified: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM verified_payments WHERE fulfilled_at IS NOT NULL")
            .fetch_one(&state.pool)
            .await
            .unwrap_or(0);
    let initiated: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM verified_payments WHERE fulfilled_at IS NULL")
            .fetch_one(&state.pool)
            .await
            .unwrap_or(0);
    let pending_refunds: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM refund_requests WHERE status IN ('pending', 'approved', 'processing')",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);
    let open_disputes: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM payment_disputes WHERE status NOT IN ('won', 'lost', 'closed')",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);
    let recent_refunds: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM refund_requests WHERE status = 'succeeded' AND executed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": {
                "verified_payments": verified,
                "initiated_payments": initiated,
                "pending_refunds": pending_refunds,
                "open_disputes": open_disputes,
                "recent_refunds": recent_refunds,
            }
        })),
    ))
}

#[derive(Default, Deserialize)]
struct FinancePaymentsQuery {
    page: Option<u64>,
    per_page: Option<u64>,
    search: Option<String>,
    gateway: Option<String>,
    status: Option<String>,
    from: Option<String>,
    to: Option<String>,
}

#[derive(FromRow)]
struct FinancePaymentFeedRow {
    source: String,
    source_id: String,
    verified_payment_id: Option<i64>,
    gateway: Option<String>,
    provider_reference: Option<String>,
    user_id: Option<i64>,
    purchase_type: String,
    purchase_id: Option<i64>,
    amount_minor: Option<i64>,
    amount_major: Option<f64>,
    currency: Option<String>,
    status: String,
    fulfillment_type: Option<String>,
    fulfillment_id: Option<i64>,
    user_name: Option<String>,
    user_email: Option<String>,
    created_at: Option<NaiveDateTime>,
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

const PAYMENT_FEED_UNION: &str = "
SELECT 'verified' AS source, CAST(p.id AS CHAR) AS source_id, p.id AS verified_payment_id, \
       p.gateway, p.provider_reference, p.user_id, p.purchase_type, p.purchase_id, \
       p.amount_minor, NULL AS amount_major, p.currency, \
       CASE WHEN p.fulfilled_at IS NULL THEN 'initiated' ELSE 'paid' END AS status, \
       p.fulfillment_type, p.fulfillment_id, \
       TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name, \
       u.email AS user_email, p.created_at \
FROM verified_payments p LEFT JOIN users u ON u.id = p.user_id \
UNION ALL \
SELECT 'legacy_subscription' AS source, CAST(t.id AS CHAR) AS source_id, NULL AS verified_payment_id, \
       t.payment_type AS gateway, t.transaction_id AS provider_reference, t.user_id, \
       'subscription' AS purchase_type, s.plan_id AS purchase_id, NULL AS amount_minor, \
       CAST(t.amount AS DOUBLE) AS amount_major, t.currency_code AS currency, \
       COALESCE(t.payment_status, 'unknown') AS status, 'subscription' AS fulfillment_type, \
       s.id AS fulfillment_id, \
       TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name, \
       u.email AS user_email, t.created_at \
FROM subscriptions_transactions t \
JOIN subscriptions s ON s.id = t.subscriptions_id \
LEFT JOIN users u ON u.id = t.user_id \
WHERE t.deleted_at IS NULL \
  AND NOT EXISTS (SELECT 1 FROM verified_payments v WHERE v.gateway = t.payment_type AND v.provider_reference = t.transaction_id AND v.user_id = t.user_id) \
UNION ALL \
SELECT 'legacy_pay_per_view' AS source, CAST(t.id AS CHAR) AS source_id, NULL AS verified_payment_id, \
       t.payment_type AS gateway, t.transaction_id AS provider_reference, t.user_id, \
       'pay_per_view' AS purchase_type, pv.id AS purchase_id, NULL AS amount_minor, \
       CAST(t.amount AS DOUBLE) AS amount_major, NULL AS currency, \
       COALESCE(t.payment_status, 'unknown') AS status, 'pay_per_view' AS fulfillment_type, \
       pv.id AS fulfillment_id, \
       TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name, \
       u.email AS user_email, t.created_at \
FROM payperviewstransactions t \
JOIN pay_per_views pv ON pv.id = t.pay_per_view_id \
LEFT JOIN users u ON u.id = t.user_id \
WHERE NOT EXISTS (SELECT 1 FROM verified_payments v WHERE v.gateway = t.payment_type AND v.provider_reference = t.transaction_id AND v.user_id = t.user_id)";

async fn admin_finance_payments(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<FinancePaymentsQuery>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.payments.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let gw = query.gateway.map(|s| s.trim().to_ascii_lowercase());
    let status = query.status.map(|s| s.trim().to_ascii_lowercase());
    let search = query.search.unwrap_or_default().trim().to_string();
    let needle = format!("%{search}%");

    let count_sql = format!(
        "SELECT COUNT(*) FROM ({PAYMENT_FEED_UNION}) AS payments \
         WHERE (? IS NULL OR gateway = ?) \
           AND (? IS NULL OR status = ?) \
           AND (? IS NULL OR DATE(created_at) >= ?) \
           AND (? IS NULL OR DATE(created_at) <= ?) \
           AND (? = '' OR provider_reference LIKE ? OR user_email LIKE ? OR user_name LIKE ?)"
    );
    let total: i64 = sqlx::query_scalar(&count_sql)
        .bind(&gw)
        .bind(&gw)
        .bind(&status)
        .bind(&status)
        .bind(&query.from)
        .bind(&query.from)
        .bind(&query.to)
        .bind(&query.to)
        .bind(&search)
        .bind(&needle)
        .bind(&needle)
        .bind(&needle)
        .fetch_one(&state.pool)
        .await?;

    let rows_sql = format!(
        "SELECT * FROM ({PAYMENT_FEED_UNION}) AS payments \
         WHERE (? IS NULL OR gateway = ?) \
           AND (? IS NULL OR status = ?) \
           AND (? IS NULL OR DATE(created_at) >= ?) \
           AND (? IS NULL OR DATE(created_at) <= ?) \
           AND (? = '' OR provider_reference LIKE ? OR user_email LIKE ? OR user_name LIKE ?) \
         ORDER BY created_at DESC LIMIT ? OFFSET ?"
    );
    let rows: Vec<FinancePaymentFeedRow> = sqlx::query_as(&rows_sql)
        .bind(&gw)
        .bind(&gw)
        .bind(&status)
        .bind(&status)
        .bind(&query.from)
        .bind(&query.from)
        .bind(&query.to)
        .bind(&query.to)
        .bind(&search)
        .bind(&needle)
        .bind(&needle)
        .bind(&needle)
        .bind(per_page)
        .bind(offset)
        .fetch_all(&state.pool)
        .await?;

    let data: Vec<Value> = rows.into_iter().map(present_finance_payment).collect();
    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": data,
            "current_page": page,
            "per_page": per_page,
            "total": total,
            "last_page": last_page,
        })),
    ))
}

async fn admin_finance_export(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<FinancePaymentsQuery>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.reports.export")).await?;
    let gw = query.gateway.map(|s| s.trim().to_ascii_lowercase());
    let status = query.status.map(|s| s.trim().to_ascii_lowercase());
    let search = query.search.unwrap_or_default().trim().to_string();
    let needle = format!("%{search}%");

    let sql = format!(
        "SELECT * FROM ({PAYMENT_FEED_UNION}) AS payments \
         WHERE (? IS NULL OR gateway = ?) \
           AND (? IS NULL OR status = ?) \
           AND (? = '' OR provider_reference LIKE ? OR user_email LIKE ? OR user_name LIKE ?) \
         ORDER BY created_at ASC LIMIT 5000"
    );
    let rows: Vec<FinancePaymentFeedRow> = sqlx::query_as(&sql)
        .bind(&gw)
        .bind(&gw)
        .bind(&status)
        .bind(&status)
        .bind(&search)
        .bind(&needle)
        .bind(&needle)
        .bind(&needle)
        .fetch_all(&state.pool)
        .await?;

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
    Ok((
        StatusCode::OK,
        [
            (header::CONTENT_TYPE, "text/csv; charset=UTF-8".to_string()),
            (header::CONTENT_DISPOSITION, filename),
        ],
        csv,
    ))
}

#[derive(FromRow)]
struct VerifiedPaymentDetailRow {
    id: i64,
    gateway: String,
    provider_reference: String,
    user_id: i64,
    purchase_type: String,
    purchase_id: i64,
    amount_minor: i64,
    currency: String,
    fulfillment_type: Option<String>,
    fulfillment_id: Option<i64>,
    fulfilled_at: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
    first_name: Option<String>,
    last_name: Option<String>,
    email: Option<String>,
}

async fn admin_finance_payment_detail(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(payment_id): Path<i64>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.payments.view")).await?;
    let payment: Option<VerifiedPaymentDetailRow> = sqlx::query_as(
        "SELECT p.id, p.gateway, p.provider_reference, p.user_id, p.purchase_type, p.purchase_id, \
                p.amount_minor, p.currency, p.fulfillment_type, p.fulfillment_id, p.fulfilled_at, p.created_at, \
                u.first_name, u.last_name, u.email \
         FROM verified_payments p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = ? LIMIT 1",
    )
    .bind(payment_id)
    .fetch_optional(&state.pool)
    .await?;
    let Some(p) = payment else {
        return Err(ApiError::NotFound);
    };

    let mult = currency_multiplier(&p.currency, &p.gateway) as f64;
    let amount = ((p.amount_minor as f64 / mult) * 100.0).round() / 100.0;

    let refunds: Vec<(
        i64,
        i64,
        String,
        String,
        String,
        Option<String>,
        Option<NaiveDateTime>,
    )> = sqlx::query_as(
        "SELECT id, amount_minor, currency, reason, status, provider_refund_id, created_at \
             FROM refund_requests WHERE verified_payment_id = ? ORDER BY id DESC",
    )
    .bind(payment_id)
    .fetch_all(&state.pool)
    .await
    .unwrap_or_default();

    let disputes: Vec<(
        i64,
        String,
        Option<i64>,
        Option<String>,
        String,
        Option<String>,
    )> = sqlx::query_as(
        "SELECT id, provider_dispute_id, amount_minor, currency, status, reason \
             FROM payment_disputes WHERE verified_payment_id = ? ORDER BY id DESC",
    )
    .bind(payment_id)
    .fetch_all(&state.pool)
    .await
    .unwrap_or_default();

    Ok((
        StatusCode::OK,
        Json(json!({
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
        })),
    ))
}

async fn admin_finance_invoice(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(payment_id): Path<i64>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.invoices.view")).await?;
    let row: Option<(i64, String, String, i64, String, Option<String>, Option<i64>, Option<NaiveDateTime>)> =
        sqlx::query_as(
            "SELECT id, gateway, provider_reference, amount_minor, currency, fulfillment_type, fulfillment_id, fulfilled_at \
             FROM verified_payments WHERE id = ? LIMIT 1",
        )
        .bind(payment_id)
        .fetch_optional(&state.pool)
        .await?;
    let Some((id, gateway, pref, amt_minor, currency, ftype, fid, fulfilled_at)) = row else {
        return Err(ApiError::NotFound);
    };
    if fulfilled_at.is_none() || ftype.is_none() {
        return Err(ApiError::NotFound);
    }

    Ok((
        StatusCode::OK,
        Json(json!({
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
        })),
    ))
}

async fn admin_finance_reconcile_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(payment_id): Path<i64>,
) -> Result<impl IntoResponse, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("finance.reconciliation.view")).await?;
    let row: Option<(i64, String, String, i64, String, Option<NaiveDateTime>)> = sqlx::query_as(
        "SELECT id, gateway, provider_reference, amount_minor, currency, fulfilled_at \
         FROM verified_payments WHERE id = ? LIMIT 1",
    )
    .bind(payment_id)
    .fetch_optional(&state.pool)
    .await?;
    let Some((id, gateway, pref, amount_minor, currency, fulfilled_at)) = row else {
        return Err(ApiError::NotFound);
    };
    if fulfilled_at.is_none() {
        return Err(ApiError::BadRequest(
            "Only fulfilled payments can be reconciled.",
        ));
    }

    let local_refunded: i64 = sqlx::query_scalar(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM refund_requests \
         WHERE verified_payment_id = ? AND status IN ('processing', 'succeeded')",
    )
    .bind(id)
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    let client = Client::new();
    let provider_fetch: Result<(String, i64, String, Option<i64>), String> = async {
        match gateway.as_str() {
            "stripe" => {
                let secret = get_setting(&state.pool, "stripe_secretkey")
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
                let key = get_setting(&state.pool, "razorpay_publickey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let sec = get_setting(&state.pool, "razorpay_secretkey")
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
                let sec = get_setting(&state.pool, "paystack_secretkey")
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
            let run_res = sqlx::query(
                "INSERT INTO payment_reconciliation_runs \
                 (verified_payment_id, performed_by, provider_status, provider_amount_minor, provider_currency, \
                  provider_refunded_minor, local_refunded_minor, amount_matches, currency_matches, status_matches, \
                  refunds_match, result, created_at, updated_at) \
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            )
            .bind(id)
            .bind(admin.id)
            .bind(&p_status)
            .bind(p_amt)
            .bind(&p_curr)
            .bind(p_refunded)
            .bind(local_refunded)
            .bind(amt_ok)
            .bind(curr_ok)
            .bind(status_ok)
            .bind(ref_ok)
            .bind(result)
            .execute(&state.pool)
            .await?;

            Ok((
                StatusCode::OK,
                Json(json!({
                    "data": {
                        "run_id": run_res.last_insert_id(),
                        "result": result,
                        "provider_status": p_status,
                        "provider_amount_minor": p_amt,
                        "provider_currency": p_curr,
                        "local_amount_minor": amount_minor,
                        "local_currency": currency.to_ascii_uppercase(),
                        "refunds_match": ref_ok,
                        "local_refunded_minor": local_refunded,
                    }
                })),
            ))
        }
        Err(_) => {
            let run_res = sqlx::query(
                "INSERT INTO payment_reconciliation_runs \
                 (verified_payment_id, performed_by, result, failure_code, created_at, updated_at) \
                 VALUES (?, ?, 'unavailable', 'ProviderUnavailable', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            )
            .bind(id)
            .bind(admin.id)
            .execute(&state.pool)
            .await?;

            Ok((
                StatusCode::ACCEPTED,
                Json(json!({
                    "data": {
                        "run_id": run_res.last_insert_id(),
                        "result": "unavailable",
                        "message": "Provider reconciliation could not be completed.",
                    }
                })),
            ))
        }
    }
}

#[derive(FromRow)]
struct RefundRow {
    id: i64,
    verified_payment_id: i64,
    amount_minor: i64,
    currency: String,
    reason: String,
    status: String,
    idempotency_key: String,
    requested_by: u64,
    reviewed_by: Option<u64>,
    reviewed_at: Option<NaiveDateTime>,
    executed_at: Option<NaiveDateTime>,
    provider_refund_id: Option<String>,
    failure_code: Option<String>,
    failure_message: Option<String>,
    created_at: Option<NaiveDateTime>,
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

async fn admin_finance_refunds(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.payments.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let total: i64 =
        sqlx::query_scalar("SELECT COUNT(*) FROM refund_requests WHERE (? IS NULL OR status = ?)")
            .bind(&query.status)
            .bind(&query.status)
            .fetch_one(&state.pool)
            .await?;

    let rows: Vec<RefundRow> = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE (? IS NULL OR status = ?) \
         ORDER BY id DESC LIMIT ? OFFSET ?",
    )
    .bind(&query.status)
    .bind(&query.status)
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

    let last_page = if total == 0 {
        1
    } else {
        ((total as u64) + per_page - 1) / per_page
    };

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": rows.iter().map(present_refund).collect::<Vec<_>>(),
            "current_page": page,
            "per_page": per_page,
            "total": total,
            "last_page": last_page,
        })),
    ))
}

#[derive(Deserialize)]
struct RequestRefundReq {
    verified_payment_id: i64,
    amount_minor: i64,
    reason: String,
    idempotency_key: String,
}

async fn admin_finance_request_refund(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<RequestRefundReq>,
) -> Result<impl IntoResponse, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("finance.refunds.request")).await?;
    if req.amount_minor < 1
        || req.reason.trim().len() < 5
        || Uuid::parse_str(req.idempotency_key.trim()).is_err()
    {
        return Err(ApiError::BadRequest("invalid refund request payload"));
    }

    let mut tx = state.pool.begin().await?;
    let existing: Option<RefundRow> = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE idempotency_key = ? LIMIT 1",
    )
    .bind(req.idempotency_key.trim())
    .fetch_optional(&mut *tx)
    .await?;

    if let Some(ex) = existing {
        if ex.requested_by != admin.id {
            return Err(ApiError::Conflict(
                "This idempotency key belongs to another refund request.",
            ));
        }
        if ex.verified_payment_id != req.verified_payment_id || ex.amount_minor != req.amount_minor
        {
            return Err(ApiError::Conflict(
                "Idempotency key was reused with different refund details.",
            ));
        }
        tx.commit().await?;
        return Ok((
            StatusCode::CREATED,
            Json(json!({
                "data": present_refund(&ex),
                "message": "Refund request is awaiting an independent approval.",
            })),
        ));
    }

    let payment: Option<(
        i64,
        String,
        i64,
        String,
        Option<String>,
        Option<NaiveDateTime>,
    )> = sqlx::query_as(
        "SELECT id, gateway, amount_minor, currency, fulfillment_type, fulfilled_at \
             FROM verified_payments WHERE id = ? FOR UPDATE",
    )
    .bind(req.verified_payment_id)
    .fetch_optional(&mut *tx)
    .await?;
    let Some((pid, gateway, p_amount_minor, p_curr, ftype, fulfilled_at)) = payment else {
        return Err(ApiError::NotFound);
    };
    if fulfilled_at.is_none() || ftype.is_none() {
        return Err(ApiError::BadRequest(
            "Only a verified and fulfilled payment can be refunded.",
        ));
    }
    if !matches!(gateway.as_str(), "stripe" | "razorpay" | "paystack") {
        return Err(ApiError::BadRequest(
            "Refunds are not supported for this payment provider.",
        ));
    }

    let reserved: i64 = sqlx::query_scalar(
        "SELECT COALESCE(SUM(amount_minor), 0) FROM refund_requests \
         WHERE verified_payment_id = ? AND status IN ('pending', 'approved', 'processing', 'succeeded')",
    )
    .bind(pid)
    .fetch_one(&mut *tx)
    .await?;
    if reserved + req.amount_minor > p_amount_minor {
        return Err(ApiError::BadRequest(
            "Refund amount exceeds the remaining refundable balance.",
        ));
    }

    let res = sqlx::query(
        "INSERT INTO refund_requests \
         (verified_payment_id, amount_minor, currency, reason, status, idempotency_key, requested_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, 'pending', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(pid)
    .bind(req.amount_minor)
    .bind(p_curr.to_ascii_uppercase())
    .bind(req.reason.trim())
    .bind(req.idempotency_key.trim())
    .bind(admin.id)
    .execute(&mut *tx)
    .await?;
    let refund_id = res.last_insert_id() as i64;
    let created: RefundRow = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE id = ?",
    )
    .bind(refund_id)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": present_refund(&created),
            "message": "Refund request is awaiting an independent approval.",
        })),
    ))
}

#[derive(Deserialize)]
struct ReviewRefundReq {
    decision: String,
    review_note: Option<String>,
}

async fn admin_finance_review_refund(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(refund_id): Path<i64>,
    Json(req): Json<ReviewRefundReq>,
) -> Result<impl IntoResponse, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("finance.refunds.approve")).await?;
    if !matches!(req.decision.as_str(), "approve" | "reject") {
        return Err(ApiError::BadRequest("decision must be approve or reject"));
    }

    let mut tx = state.pool.begin().await?;
    let locked: Option<RefundRow> = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE id = ? FOR UPDATE",
    )
    .bind(refund_id)
    .fetch_optional(&mut *tx)
    .await?;
    let Some(locked) = locked else {
        return Err(ApiError::NotFound);
    };
    if locked.requested_by == admin.id {
        return Err(ApiError::Forbidden);
    }
    if locked.status != "pending" {
        return Err(ApiError::Conflict(
            "Only pending refund requests can be reviewed.",
        ));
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

    sqlx::query(
        "UPDATE refund_requests \
         SET status = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP(), failure_message = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(new_status)
    .bind(admin.id)
    .bind(&failure_msg)
    .bind(refund_id)
    .execute(&mut *tx)
    .await?;

    let updated: RefundRow = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE id = ?",
    )
    .bind(refund_id)
    .fetch_one(&mut *tx)
    .await?;
    tx.commit().await?;

    Ok((
        StatusCode::OK,
        Json(json!({ "data": present_refund(&updated) })),
    ))
}

async fn admin_finance_execute_refund(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(refund_id): Path<i64>,
) -> Result<impl IntoResponse, ApiError> {
    let _admin =
        require_admin_permission(&state, &headers, Some("finance.refunds.approve")).await?;

    let mut tx = state.pool.begin().await?;
    let locked: Option<RefundRow> = sqlx::query_as(
        "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                failure_code, failure_message, created_at \
         FROM refund_requests WHERE id = ? FOR UPDATE",
    )
    .bind(refund_id)
    .fetch_optional(&mut *tx)
    .await?;
    let Some(locked) = locked else {
        return Err(ApiError::NotFound);
    };
    if !matches!(locked.status.as_str(), "approved" | "processing") {
        return Err(ApiError::Conflict("Only approved refunds can be executed."));
    }

    let payment: Option<(String, String, String)> = sqlx::query_as(
        "SELECT gateway, provider_reference, currency FROM verified_payments WHERE id = ? LIMIT 1",
    )
    .bind(locked.verified_payment_id)
    .fetch_optional(&mut *tx)
    .await?;
    let Some((gateway, provider_ref, pay_currency)) = payment else {
        return Err(ApiError::NotFound);
    };
    if !matches!(gateway.as_str(), "stripe" | "razorpay" | "paystack") {
        return Err(ApiError::BadRequest(
            "Refund execution is not supported for this payment provider.",
        ));
    }

    sqlx::query(
        "UPDATE refund_requests \
         SET status = 'processing', failure_code = NULL, failure_message = NULL, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(refund_id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;

    let idem_key = format!("refund-{}", locked.idempotency_key);
    let client = Client::new();
    let provider_res: Result<(Option<String>, String), String> = async {
        match gateway.as_str() {
            "stripe" => {
                let secret = get_setting(&state.pool, "stripe_secretkey")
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
                let key = get_setting(&state.pool, "razorpay_publickey")
                    .await
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                let secret = get_setting(&state.pool, "razorpay_secretkey")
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
                let secret = get_setting(&state.pool, "paystack_secretkey")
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
            sqlx::query(
                "UPDATE refund_requests \
                 SET status = ?, provider_refund_id = ?, executed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
                 WHERE id = ?",
            )
            .bind(final_status)
            .bind(&provider_refund_id)
            .bind(refund_id)
            .execute(&state.pool)
            .await?;

            let fresh: RefundRow = sqlx::query_as(
                "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                        requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                        failure_code, failure_message, created_at \
                 FROM refund_requests WHERE id = ?",
            )
            .bind(refund_id)
            .fetch_one(&state.pool)
            .await?;

            let code = if final_status == "succeeded" {
                StatusCode::OK
            } else {
                StatusCode::ACCEPTED
            };
            let msg = if final_status == "succeeded" {
                "Refund completed."
            } else {
                "Refund submitted to the provider."
            };
            Ok((
                code,
                Json(json!({ "data": present_refund(&fresh), "message": msg })),
            ))
        }
        Err(_) => {
            let fresh: RefundRow = sqlx::query_as(
                "SELECT id, verified_payment_id, amount_minor, currency, reason, status, idempotency_key, \
                        requested_by, reviewed_by, reviewed_at, executed_at, provider_refund_id, \
                        failure_code, failure_message, created_at \
                 FROM refund_requests WHERE id = ?",
            )
            .bind(refund_id)
            .fetch_one(&state.pool)
            .await?;
            Ok((
                StatusCode::ACCEPTED,
                Json(json!({
                    "data": present_refund(&fresh),
                    "message": "The provider response is uncertain. Retry uses the same idempotency key and will not create a duplicate refund.",
                })),
            ))
        }
    }
}

async fn admin_finance_disputes(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.payments.view")).await?;
    let (page, per_page, offset) = pagination_bounds(query.page, query.per_page, 25);
    let total: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM payment_disputes")
        .fetch_one(&state.pool)
        .await?;
    let rows: Vec<(
        i64,
        String,
        String,
        Option<String>,
        Option<i64>,
        Option<i64>,
        Option<String>,
        String,
        Option<String>,
        Option<NaiveDateTime>,
    )> = sqlx::query_as(
        "SELECT id, gateway, provider_dispute_id, provider_reference, verified_payment_id, \
                    amount_minor, currency, status, reason, updated_at \
             FROM payment_disputes ORDER BY updated_at DESC LIMIT ? OFFSET ?",
    )
    .bind(per_page)
    .bind(offset)
    .fetch_all(&state.pool)
    .await?;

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

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": data,
            "current_page": page,
            "per_page": per_page,
            "total": total,
            "last_page": last_page,
        })),
    ))
}

async fn admin_finance_failed_events(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.payments.view")).await?;
    let rows: Vec<(i64, String, String, String, Option<String>, String, u32, Option<String>, NaiveDateTime)> =
        sqlx::query_as(
            "SELECT id, gateway, event_id, event_type, provider_reference, status, attempts, failure_code, updated_at \
             FROM payment_provider_events \
             WHERE status IN ('failed', 'received') \
             ORDER BY updated_at DESC LIMIT 50",
        )
        .fetch_all(&state.pool)
        .await?;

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

    Ok((StatusCode::OK, Json(json!({ "data": data }))))
}

async fn admin_finance_reconciliation(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.reconciliation.view")).await?;

    let missing_ledger: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM verified_payments p WHERE p.fulfilled_at IS NOT NULL AND ( \
           (p.purchase_type = 'subscription' AND NOT EXISTS (SELECT 1 FROM subscriptions_transactions t WHERE t.user_id = p.user_id AND t.transaction_id = p.provider_reference AND t.payment_type = p.gateway)) \
           OR \
           (p.purchase_type = 'pay_per_view' AND NOT EXISTS (SELECT 1 FROM payperviewstransactions t WHERE t.user_id = p.user_id AND t.transaction_id = p.provider_reference AND t.payment_type = p.gateway)) \
         )",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    let refund_by_curr: Vec<(String, i64, i64)> = sqlx::query_as(
        "SELECT currency, CAST(COALESCE(SUM(amount_minor), 0) AS SIGNED) AS amount_minor, COUNT(*) AS refunds \
         FROM refund_requests WHERE status IN ('processing', 'succeeded') GROUP BY currency",
    )
    .fetch_all(&state.pool)
    .await
    .unwrap_or_default();

    let open_disputes: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM payment_disputes WHERE status NOT IN ('won', 'lost', 'closed')",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    let refund_balance_rows: i64 = sqlx::query_scalar(
        "SELECT COUNT(DISTINCT verified_payment_id) FROM refund_requests WHERE status IN ('processing', 'succeeded')",
    )
    .fetch_one(&state.pool)
    .await
    .unwrap_or(0);

    Ok((
        StatusCode::OK,
        Json(json!({
            "data": {
                "verified_fulfillments_missing_ledger": missing_ledger,
                "refund_amounts_by_currency": refund_by_curr.into_iter().map(|(c, a, cnt)| json!({
                    "currency": c, "amount_minor": a, "refunds": cnt,
                })).collect::<Vec<_>>(),
                "open_disputes": open_disputes,
                "refund_balance_rows": refund_balance_rows,
            }
        })),
    ))
}

#[derive(FromRow)]
struct ReconHistoryRow {
    id: i64,
    verified_payment_id: i64,
    gateway: String,
    provider_reference: String,
    provider_status: Option<String>,
    provider_amount_minor: Option<i64>,
    provider_currency: Option<String>,
    provider_refunded_minor: Option<i64>,
    local_refunded_minor: Option<i64>,
    refunds_match: Option<i8>,
    amount_matches: Option<i8>,
    currency_matches: Option<i8>,
    status_matches: Option<i8>,
    result: String,
    failure_code: Option<String>,
    created_at: Option<NaiveDateTime>,
    performer_first_name: Option<String>,
    performer_last_name: Option<String>,
    performer_email: Option<String>,
}

async fn admin_finance_reconciliation_history(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.reconciliation.view")).await?;
    let rows: Vec<ReconHistoryRow> = sqlx::query_as(
        "SELECT r.id, r.verified_payment_id, p.gateway, p.provider_reference, \
                r.provider_status, r.provider_amount_minor, r.provider_currency, \
                r.provider_refunded_minor, r.local_refunded_minor, r.refunds_match, \
                r.amount_matches, r.currency_matches, r.status_matches, r.result, \
                r.failure_code, r.created_at, u.first_name AS performer_first_name, \
                u.last_name AS performer_last_name, u.email AS performer_email \
         FROM payment_reconciliation_runs r \
         JOIN verified_payments p ON p.id = r.verified_payment_id \
         LEFT JOIN users u ON u.id = r.performed_by \
         ORDER BY r.id DESC LIMIT 50",
    )
    .fetch_all(&state.pool)
    .await?;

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

    Ok((StatusCode::OK, Json(json!({ "data": data }))))
}

#[derive(Default, Deserialize)]
struct DateRangeQuery {
    from: Option<String>,
    to: Option<String>,
}

async fn admin_finance_reports(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<DateRangeQuery>,
) -> Result<impl IntoResponse, ApiError> {
    require_admin_permission(&state, &headers, Some("finance.reconciliation.view")).await?;

    let payments: Vec<(Option<String>, String, String, i64, i64)> = sqlx::query_as(
        "SELECT CAST(DATE(fulfilled_at) AS CHAR) AS settlement_day, gateway, currency, \
                COUNT(*) AS paid_count, CAST(COALESCE(SUM(amount_minor), 0) AS SIGNED) AS gross_minor \
         FROM verified_payments \
         WHERE fulfilled_at IS NOT NULL \
           AND (? IS NULL OR DATE(fulfilled_at) >= ?) \
           AND (? IS NULL OR DATE(fulfilled_at) <= ?) \
         GROUP BY settlement_day, gateway, currency ORDER BY settlement_day DESC",
    )
    .bind(&query.from)
    .bind(&query.from)
    .bind(&query.to)
    .bind(&query.to)
    .fetch_all(&state.pool)
    .await?;

    let refunds: Vec<(Option<String>, String, i64, i64)> = sqlx::query_as(
        "SELECT CAST(DATE(executed_at) AS CHAR) AS settlement_day, currency, \
                COUNT(*) AS refund_count, CAST(COALESCE(SUM(amount_minor), 0) AS SIGNED) AS refund_minor \
         FROM refund_requests \
         WHERE status IN ('processing', 'succeeded') \
           AND (? IS NULL OR DATE(executed_at) >= ?) \
           AND (? IS NULL OR DATE(executed_at) <= ?) \
         GROUP BY settlement_day, currency ORDER BY settlement_day DESC",
    )
    .bind(&query.from)
    .bind(&query.from)
    .bind(&query.to)
    .bind(&query.to)
    .fetch_all(&state.pool)
    .await?;

    Ok((
        StatusCode::OK,
        Json(json!({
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
        })),
    ))
}
