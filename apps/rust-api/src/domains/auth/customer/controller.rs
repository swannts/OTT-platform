use axum::{
    extract::State,
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{get, post},
    Json, Router,
};
use serde_json::Value;

use crate::{
    shared::{authenticate, ok_response, AuthUser},
    ApiError, AppState,
};

use super::{
    models::{
        ChangePasswordPayload, CheckMobilePayload, ForgotPasswordPayload, LoginPayload,
        ParentalLockPayload, PinPayload, RegisterPayload, ServiceReply, SocialLoginPayload,
        UpdateProfilePayload, VerifyOtpPayload,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/register", post(register))
        .route("/api/login", post(login))
        .route("/api/social-login", post(social_login))
        .route("/api/forgot-password", post(forgot_password))
        .route("/api/csrf-token", get(csrf_token))
        .route("/api/check-mobile-exists", post(check_mobile_exists))
        .route("/api/logout", get(logout))
        .route("/api/user", get(current_user))
        .route("/api/user-detail", get(user_detail))
        .route("/api/update-profile", post(update_profile))
        .route("/api/change-password", post(change_password))
        .route("/api/delete-account", post(delete_account))
        .route("/api/change-pin", post(change_pin))
        .route("/api/send-otp", get(send_otp))
        .route("/api/verify-otp", post(verify_otp))
        .route("/api/verify-pin", post(verify_pin))
        .route("/api/update-parental-lock", post(update_parental_lock))
}

fn into_response(reply: ServiceReply) -> Response {
    match reply {
        ServiceReply::Json { status, body } => (
            StatusCode::from_u16(status).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR),
            Json(body),
        )
            .into_response(),
        ServiceReply::Ok { message, data } => ok_response(message, data).into_response(),
        ServiceReply::RawJson(val) => Json(val).into_response(),
    }
}

async fn register(
    State(state): State<AppState>,
    Json(payload): Json<RegisterPayload>,
) -> Result<Response, ApiError> {
    Ok(into_response(
        service::register(&state.pool, payload).await?,
    ))
}

async fn login(
    State(state): State<AppState>,
    Json(payload): Json<LoginPayload>,
) -> Result<Response, ApiError> {
    Ok(into_response(service::login(&state.pool, payload).await?))
}

async fn social_login(
    State(state): State<AppState>,
    Json(payload): Json<SocialLoginPayload>,
) -> Result<Response, ApiError> {
    Ok(into_response(
        service::social_login(&state.pool, payload).await?,
    ))
}

async fn forgot_password(
    State(state): State<AppState>,
    Json(payload): Json<ForgotPasswordPayload>,
) -> Result<Response, ApiError> {
    Ok(into_response(
        service::forgot_password(&state.pool, payload).await?,
    ))
}

async fn csrf_token() -> Json<Value> {
    Json(service::csrf_token())
}

async fn check_mobile_exists(
    State(state): State<AppState>,
    Json(payload): Json<CheckMobilePayload>,
) -> Result<Json<Value>, ApiError> {
    Ok(Json(
        service::check_mobile_exists(&state.pool, payload).await?,
    ))
}

async fn logout(State(state): State<AppState>, headers: HeaderMap) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(service::logout(&state.pool, &auth).await?))
}

async fn current_user(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(Json(service::current_user(&state.pool, auth.id).await?))
}

async fn user_detail(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::user_detail(&state.pool, auth.id).await?,
    ))
}

async fn update_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<UpdateProfilePayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::update_profile(&state.pool, auth.id, payload).await?,
    ))
}

async fn change_password(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<ChangePasswordPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::change_password(&state.pool, &auth, payload).await?,
    ))
}

async fn delete_account(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth: AuthUser = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::delete_account(&state.pool, auth.id).await?,
    ))
}

async fn change_pin(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<PinPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::change_pin(&state.pool, auth.id, payload).await?,
    ))
}

async fn send_otp(State(state): State<AppState>, headers: HeaderMap) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::send_otp(&state.pool, auth.id).await?,
    ))
}

async fn verify_otp(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<VerifyOtpPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::verify_otp(&state.pool, auth.id, payload).await?,
    ))
}

async fn verify_pin(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<PinPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::verify_pin(&state.pool, auth.id, payload).await?,
    ))
}

async fn update_parental_lock(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<ParentalLockPayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::update_parental_lock(&state.pool, auth.id, payload).await?,
    ))
}
