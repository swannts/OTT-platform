use axum::{
    extract::{Query, State},
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{get, post},
    Json, Router,
};
use serde_json::{json, Value};

use crate::{
    shared::{authenticate, authenticate_optional, ok_response},
    AppState,
};

use super::{
    models::{
        CalculatePpvPriceReq, CalculateSubscriptionPriceReq, CreateMobileIntentReq,
        EpisodePurchaseQuery, MoviePurchaseQuery, PaymentError, PpvListQuery, ProcessPpvPaymentReq,
        ProcessSubscriptionPaymentReq, SetStartDateReq, TransactionHistoryQuery, ValidateCouponReq,
        VerifyGatewayPaymentReq, VerifyMobileIntentReq,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/payment-methods", get(get_payment_methods))
        .route("/api/v3/subscription/plans", get(get_subscription_plans))
        .route(
            "/api/v3/subscription/calculate-price",
            post(calculate_subscription_price),
        )
        .route("/api/v3/coupon/validate", post(validate_coupon))
        .route(
            "/api/v3/pay-per-view/calculate-price",
            post(calculate_pay_per_view_price),
        )
        .route("/api/v3/user/subscription", get(get_user_subscription))
        .route("/api/v3/user/billing-history", get(get_billing_history))
        .route(
            "/api/v3/user/subscription/sync-in-app-purchase",
            post(sync_in_app_purchase_subscription),
        )
        .route("/api/v3/subscription/cancel", post(cancel_subscription))
        .route(
            "/api/v3/subscription/process-payment",
            post(process_subscription_payment),
        )
        .route(
            "/api/v3/subscription/verify-payment",
            post(verify_subscription_payment),
        )
        .route(
            "/api/v3/mobile/payment-intent",
            post(create_mobile_payment_intent),
        )
        .route(
            "/api/v3/mobile/verify-payment-intent",
            post(verify_mobile_payment_intent),
        )
        .route(
            "/api/v3/pay-per-view/process-payment",
            post(process_pay_per_view_payment),
        )
        .route(
            "/api/v3/pay-per-view/verify-payment",
            post(verify_pay_per_view_payment),
        )
        .route("/api/v2/pay-per-view-list", get(pay_per_view_list_v2_v3))
        .route("/api/v3/pay-per-view-list", get(pay_per_view_list_v2_v3))
        .route("/api/pay-per-view-list", get(pay_per_view_list_v2_v3))
        .route("/api/movies-pay-per-view", get(ppv_movies_list))
        .route("/api/videos-pay-per-view", get(ppv_videos_list))
        .route("/api/episodes-pay-per-view", get(ppv_episodes_list))
        .route("/api/ppv/movies", get(ppv_movies_list))
        .route("/api/ppv/videos", get(ppv_videos_list))
        .route("/api/ppv/episodes", get(ppv_episodes_list))
        .route("/api/unlocked-content", get(unlocked_content))
        .route("/api/v3/rented-content-list", get(rented_content_list_v3))
        .route(
            "/api/save-payment-pay-per-view",
            post(save_payment_pay_per_view),
        )
        .route("/api/start-date", post(set_start_date))
        .route("/api/transaction-history", get(transaction_history))
        .route("/api/check-episode-purchase", get(check_episode_purchase))
        .route("/api/check-movie-purchase", get(check_movie_purchase))
}

fn error_response(status: StatusCode, message: &str) -> (StatusCode, Json<Value>) {
    (
        status,
        Json(json!({
            "status": false,
            "message": message,
        })),
    )
}

fn payment_err_response(err: PaymentError) -> Response {
    match err {
        PaymentError::Api(e) => e.into_response(),
        PaymentError::JsonStatus(code, message) => {
            let status = StatusCode::from_u16(code).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR);
            error_response(status, &message).into_response()
        }
    }
}

fn extract_country_header(headers: &HeaderMap) -> Option<String> {
    for key in ["cf-ipcountry", "x-country-code", "x-vercel-ip-country"] {
        if let Some(val) = headers.get(key).and_then(|v| v.to_str().ok()) {
            let trimmed = val.trim().to_ascii_uppercase();
            if trimmed.len() == 2
                && trimmed.chars().all(|c| c.is_ascii_uppercase())
                && trimmed != "XX"
            {
                return Some(trimmed);
            }
        }
    }
    None
}

async fn get_payment_methods(State(state): State<AppState>) -> Response {
    match service::get_payment_methods(&state.pool).await {
        Ok(data) => ok_response("Payment methods retrieved successfully.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn get_subscription_plans(State(state): State<AppState>, headers: HeaderMap) -> Response {
    let country = extract_country_header(&headers);
    match service::get_subscription_plans(&state.pool, country.as_deref()).await {
        Ok(data) => ok_response("Plans retrieved successfully", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn calculate_subscription_price(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<CalculateSubscriptionPriceReq>,
) -> Response {
    let auth_user = authenticate_optional(&state, &headers).await;
    let country = extract_country_header(&headers);
    match service::calculate_subscription_price(
        &state.pool,
        country.as_deref(),
        auth_user.map(|u| u.id as i64),
        req,
    )
    .await
    {
        Ok(data) => ok_response("Price calculated successfully", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn validate_coupon(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<ValidateCouponReq>,
) -> Response {
    let auth_user = authenticate_optional(&state, &headers).await;
    match service::validate_coupon(&state.pool, auth_user.map(|u| u.id as i64), req).await {
        Ok(data) => ok_response("Coupon is valid.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn calculate_pay_per_view_price(
    State(state): State<AppState>,
    Json(req): Json<CalculatePpvPriceReq>,
) -> Response {
    match service::calculate_pay_per_view_price(&state.pool, req).await {
        Ok(data) => {
            ok_response("Pay-per-view price calculated successfully.", data).into_response()
        }
        Err(e) => payment_err_response(e),
    }
}

async fn get_user_subscription(State(state): State<AppState>, headers: HeaderMap) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::get_user_subscription(&state.pool, &user).await {
        Ok((msg, data)) => ok_response(&msg, data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn get_billing_history(State(state): State<AppState>, headers: HeaderMap) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::get_billing_history(&state.pool, &user).await {
        Ok(data) => ok_response("Billing history retrieved successfully.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn sync_in_app_purchase_subscription(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::sync_in_app_purchase_subscription(&state.pool, &user).await {
        Ok(data) => ok_response("In-app subscription status synchronized.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn cancel_subscription(State(state): State<AppState>, headers: HeaderMap) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::cancel_subscription(&state.pool, &user).await {
        Ok(()) => ok_response("Subscription cancelled successfully.", Value::Null).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn process_subscription_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<ProcessSubscriptionPaymentReq>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    let country = extract_country_header(&headers);
    match service::process_subscription_payment(&state.pool, country.as_deref(), &user, req).await {
        Ok((msg, data)) => ok_response(&msg, data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn verify_subscription_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<VerifyGatewayPaymentReq>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::verify_subscription_payment(&state.pool, &user, req).await {
        Ok(data) => ok_response("Subscription activated successfully.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn create_mobile_payment_intent(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<CreateMobileIntentReq>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    let country = extract_country_header(&headers);
    match service::create_mobile_payment_intent(&state.pool, country.as_deref(), &user, req).await {
        Ok((msg, data)) => ok_response(&msg, data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn verify_mobile_payment_intent(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<VerifyMobileIntentReq>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::verify_mobile_payment_intent(&state.pool, &user, req).await {
        Ok(data) => ok_response("Payment verified and purchase fulfilled.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn process_pay_per_view_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<ProcessPpvPaymentReq>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::process_pay_per_view_payment(&state.pool, &user, req).await {
        Ok((msg, data)) => ok_response(&msg, data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn verify_pay_per_view_payment(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<VerifyGatewayPaymentReq>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::verify_pay_per_view_payment(&state.pool, &user, req).await {
        Ok(data) => ok_response("Pay-per-view content unlocked.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn pay_per_view_list_v2_v3(
    State(state): State<AppState>,
    Query(query): Query<PpvListQuery>,
) -> Response {
    match service::pay_per_view_list_v2_v3(&state.pool, query).await {
        Ok(data) => {
            ok_response("Pay-per-view content retrieved successfully.", data).into_response()
        }
        Err(e) => payment_err_response(e),
    }
}

async fn ppv_movies_list(
    State(state): State<AppState>,
    Query(query): Query<PpvListQuery>,
) -> Response {
    match service::ppv_movies_list(&state.pool, query).await {
        Ok(data) => {
            ok_response("Pay-per-view movies retrieved successfully.", data).into_response()
        }
        Err(e) => payment_err_response(e),
    }
}

async fn ppv_videos_list(
    State(state): State<AppState>,
    Query(query): Query<PpvListQuery>,
) -> Response {
    match service::ppv_videos_list(&state.pool, query).await {
        Ok(data) => {
            ok_response("Pay-per-view videos retrieved successfully.", data).into_response()
        }
        Err(e) => payment_err_response(e),
    }
}

async fn ppv_episodes_list(
    State(state): State<AppState>,
    Query(query): Query<PpvListQuery>,
) -> Response {
    match service::ppv_episodes_list(&state.pool, query).await {
        Ok(data) => {
            ok_response("Pay-per-view episodes retrieved successfully.", data).into_response()
        }
        Err(e) => payment_err_response(e),
    }
}

async fn unlocked_content(State(state): State<AppState>, headers: HeaderMap) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::unlocked_content_for_user(&state.pool, user.id).await {
        Ok(data) => ok_response("Unlocked content retrieved successfully.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn rented_content_list_v3(State(state): State<AppState>, headers: HeaderMap) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::unlocked_content_for_user(&state.pool, user.id).await {
        Ok(data) => ok_response("Rented content retrieved successfully.", data).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn save_payment_pay_per_view(State(state): State<AppState>, headers: HeaderMap) -> Response {
    if let Err(e) = authenticate(&state, &headers).await {
        return e.into_response();
    }
    error_response(
        StatusCode::GONE,
        "Direct client payment recording is no longer supported.",
    )
    .into_response()
}

async fn set_start_date(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(req): Json<SetStartDateReq>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::set_start_date(&state.pool, &user, req).await {
        Ok(v) => (StatusCode::OK, Json(v)).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn transaction_history(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<TransactionHistoryQuery>,
) -> Response {
    let user = match authenticate(&state, &headers).await {
        Ok(u) => u,
        Err(e) => return e.into_response(),
    };
    match service::transaction_history(&state.pool, &user, query).await {
        Ok(v) => (StatusCode::OK, Json(v)).into_response(),
        Err(e) => payment_err_response(e),
    }
}

async fn check_episode_purchase(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<EpisodePurchaseQuery>,
) -> Response {
    let user = authenticate(&state, &headers).await.ok();
    let v = service::check_episode_purchase(&state.pool, user.as_ref(), query).await;
    (StatusCode::OK, Json(v)).into_response()
}

async fn check_movie_purchase(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<MoviePurchaseQuery>,
) -> Response {
    let user = authenticate(&state, &headers).await.ok();
    let v = service::check_movie_purchase(&state.pool, user.as_ref(), query).await;
    (StatusCode::OK, Json(v)).into_response()
}
