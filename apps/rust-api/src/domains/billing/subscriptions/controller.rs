use axum::{
    extract::{Path, Query, State},
    http::{header, HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{get, post, put},
    Json, Router,
};
use serde_json::{json, Value};

use crate::{
    shared::{authenticate, ok_response, require_admin_permission},
    AppState,
};

use super::{
    models::{
        DateRangeQuery, FinancePaymentsQuery, LegacyCancelReq, PageQuery, RequestRefundReq,
        ReviewRefundReq, SimulateReq, StoreCouponReq, StorePlanReq, SubscriptionError,
        UpdateCouponReq, UpdatePlanReq,
    },
    service,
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

fn err_response(err: SubscriptionError) -> Response {
    match err {
        SubscriptionError::Api(e) => e.into_response(),
        SubscriptionError::JsonStatus(code, message) => {
            let status = StatusCode::from_u16(code).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR);
            (
                status,
                Json(json!({
                    "status": false,
                    "message": message,
                })),
            )
                .into_response()
        }
    }
}

fn json_ok_or_err(status: StatusCode, res: Result<Value, SubscriptionError>) -> Response {
    match res {
        Ok(v) => (status, Json(v)).into_response(),
        Err(e) => err_response(e),
    }
}

fn status_json_or_err(res: Result<(u16, Value), SubscriptionError>) -> Response {
    match res {
        Ok((code, v)) => {
            let status = StatusCode::from_u16(code).unwrap_or(StatusCode::OK);
            (status, Json(v)).into_response()
        }
        Err(e) => err_response(e),
    }
}

async fn legacy_plan_list(
    State(state): State<AppState>,
    Query(query): Query<PageQuery>,
) -> Response {
    match service::legacy_plan_list(&state.pool, query).await {
        Ok(items) => ok_response("Plan List", items).into_response(),
        Err(e) => err_response(e),
    }
}

async fn save_subscription_details(State(state): State<AppState>, headers: HeaderMap) -> Response {
    if let Err(e) = authenticate(&state, &headers).await {
        return e.into_response();
    }
    (
        StatusCode::GONE,
        Json(json!({
            "status": false,
            "message": "Direct client payment recording is no longer supported.",
        })),
    )
        .into_response()
}

async fn get_user_subscription_history(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::get_user_subscription_history(&state.pool, &user).await {
        Ok(items) => {
            ok_response("User subscription history retrieved successfully.", items).into_response()
        }
        Err(e) => err_response(e),
    }
}

async fn legacy_cancel_subscription(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<LegacyCancelReq>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::legacy_cancel_subscription(&state.pool, &user, req).await {
        Ok(sub_id) => {
            ok_response("Subscription cancelled successfully.", json!(sub_id)).into_response()
        }
        Err(e) => err_response(e),
    }
}

async fn admin_subscriptions_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("subscriptions.view")).await {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_subscriptions_overview(&state.pool).await,
    )
}

async fn admin_plans_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("subscriptions.view")).await {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_plans_index(&state.pool, query).await,
    )
}

async fn admin_pricing_options(State(state): State<AppState>, headers: HeaderMap) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("subscriptions.view")).await {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_pricing_options(&state.pool).await,
    )
}

async fn admin_plans_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<StorePlanReq>,
) -> Response {
    let admin = match require_admin_permission(&state, &headers, Some("subscriptions.plans.create"))
        .await
    {
        Ok(a) => a,
        Err(e) => return e.into_response(),
    };
    json_ok_or_err(
        StatusCode::CREATED,
        service::admin_plans_store(&state.pool, admin.id, req).await,
    )
}

async fn admin_plans_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(plan_id): Path<i64>,
    Json(req): Json<UpdatePlanReq>,
) -> Response {
    let admin = match require_admin_permission(&state, &headers, Some("subscriptions.plans.update"))
        .await
    {
        Ok(a) => a,
        Err(e) => return e.into_response(),
    };
    json_ok_or_err(
        StatusCode::OK,
        service::admin_plans_update(&state.pool, admin.id, plan_id, req).await,
    )
}

async fn admin_plans_archive(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(plan_id): Path<i64>,
) -> Response {
    let admin =
        match require_admin_permission(&state, &headers, Some("subscriptions.plans.archive")).await
        {
            Ok(a) => a,
            Err(e) => return e.into_response(),
        };
    json_ok_or_err(
        StatusCode::OK,
        service::admin_plans_archive(&state.pool, admin.id, plan_id).await,
    )
}

async fn admin_subscribers(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Response {
    if let Err(e) =
        require_admin_permission(&state, &headers, Some("subscriptions.subscribers.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_subscribers(&state.pool, query).await,
    )
}

async fn admin_performance(State(state): State<AppState>, headers: HeaderMap) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("subscriptions.view")).await {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_performance(&state.pool).await,
    )
}

async fn admin_entitlement_simulation(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<SimulateReq>,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("subscriptions.view")).await {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_entitlement_simulation(&state.pool, req).await,
    )
}

async fn admin_coupons_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Response {
    if let Err(e) =
        require_admin_permission(&state, &headers, Some("subscriptions.coupons.manage")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_coupons_index(&state.pool, query).await,
    )
}

async fn admin_coupons_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<StoreCouponReq>,
) -> Response {
    let admin = match require_admin_permission(
        &state,
        &headers,
        Some("subscriptions.coupons.manage"),
    )
    .await
    {
        Ok(a) => a,
        Err(e) => return e.into_response(),
    };
    json_ok_or_err(
        StatusCode::CREATED,
        service::admin_coupons_store(&state.pool, admin.id, req).await,
    )
}

async fn admin_coupons_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(coupon_id): Path<i64>,
    Json(req): Json<UpdateCouponReq>,
) -> Response {
    let admin = match require_admin_permission(
        &state,
        &headers,
        Some("subscriptions.coupons.manage"),
    )
    .await
    {
        Ok(a) => a,
        Err(e) => return e.into_response(),
    };
    json_ok_or_err(
        StatusCode::OK,
        service::admin_coupons_update(&state.pool, admin.id, coupon_id, req).await,
    )
}

async fn admin_coupons_archive(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(coupon_id): Path<i64>,
) -> Response {
    let admin = match require_admin_permission(
        &state,
        &headers,
        Some("subscriptions.coupons.manage"),
    )
    .await
    {
        Ok(a) => a,
        Err(e) => return e.into_response(),
    };
    json_ok_or_err(
        StatusCode::OK,
        service::admin_coupons_archive(&state.pool, admin.id, coupon_id).await,
    )
}

async fn admin_finance_overview(State(state): State<AppState>, headers: HeaderMap) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.payments.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_overview(&state.pool).await,
    )
}

async fn admin_finance_dashboard(State(state): State<AppState>, headers: HeaderMap) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.payments.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_dashboard(&state.pool).await,
    )
}

async fn admin_finance_payments(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<FinancePaymentsQuery>,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.payments.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_payments(&state.pool, query).await,
    )
}

async fn admin_finance_export(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<FinancePaymentsQuery>,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.reports.export")).await
    {
        return e.into_response();
    }
    match service::admin_finance_export(&state.pool, query).await {
        Ok((filename, csv)) => (
            StatusCode::OK,
            [
                (header::CONTENT_TYPE, "text/csv; charset=UTF-8".to_string()),
                (header::CONTENT_DISPOSITION, filename),
            ],
            csv,
        )
            .into_response(),
        Err(e) => err_response(e),
    }
}

async fn admin_finance_payment_detail(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(payment_id): Path<i64>,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.payments.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_payment_detail(&state.pool, payment_id).await,
    )
}

async fn admin_finance_invoice(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(payment_id): Path<i64>,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.invoices.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_invoice(&state.pool, payment_id).await,
    )
}

async fn admin_finance_reconcile_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(payment_id): Path<i64>,
) -> Response {
    let admin =
        match require_admin_permission(&state, &headers, Some("finance.reconciliation.view")).await
        {
            Ok(a) => a,
            Err(e) => return e.into_response(),
        };
    status_json_or_err(
        service::admin_finance_reconcile_payment(&state.pool, admin.id, payment_id).await,
    )
}

async fn admin_finance_refunds(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.payments.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_refunds(&state.pool, query).await,
    )
}

async fn admin_finance_request_refund(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<RequestRefundReq>,
) -> Response {
    let admin =
        match require_admin_permission(&state, &headers, Some("finance.refunds.request")).await {
            Ok(a) => a,
            Err(e) => return e.into_response(),
        };
    json_ok_or_err(
        StatusCode::CREATED,
        service::admin_finance_request_refund(&state.pool, admin.id, req).await,
    )
}

async fn admin_finance_review_refund(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(refund_id): Path<i64>,
    Json(req): Json<ReviewRefundReq>,
) -> Response {
    let admin =
        match require_admin_permission(&state, &headers, Some("finance.refunds.approve")).await {
            Ok(a) => a,
            Err(e) => return e.into_response(),
        };
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_review_refund(&state.pool, admin.id, refund_id, req).await,
    )
}

async fn admin_finance_execute_refund(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(refund_id): Path<i64>,
) -> Response {
    if let Err(e) =
        require_admin_permission(&state, &headers, Some("finance.refunds.approve")).await
    {
        return e.into_response();
    }
    status_json_or_err(service::admin_finance_execute_refund(&state.pool, refund_id).await)
}

async fn admin_finance_disputes(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.payments.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_disputes(&state.pool, query).await,
    )
}

async fn admin_finance_failed_events(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Response {
    if let Err(e) = require_admin_permission(&state, &headers, Some("finance.payments.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_failed_events(&state.pool).await,
    )
}

async fn admin_finance_reconciliation(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Response {
    if let Err(e) =
        require_admin_permission(&state, &headers, Some("finance.reconciliation.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_reconciliation(&state.pool).await,
    )
}

async fn admin_finance_reconciliation_history(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Response {
    if let Err(e) =
        require_admin_permission(&state, &headers, Some("finance.reconciliation.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_reconciliation_history(&state.pool).await,
    )
}

async fn admin_finance_reports(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<DateRangeQuery>,
) -> Response {
    if let Err(e) =
        require_admin_permission(&state, &headers, Some("finance.reconciliation.view")).await
    {
        return e.into_response();
    }
    json_ok_or_err(
        StatusCode::OK,
        service::admin_finance_reports(&state.pool, query).await,
    )
}
