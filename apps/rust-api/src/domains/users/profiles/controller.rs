use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{get, post},
    Json, Router,
};

use crate::{
    shared::{authenticate, ok_response},
    ApiError, AppState,
};

use super::{
    models::{
        DeleteUserProfilePayload, DeviceLogoutQuery, ProfileDetailsQuery, ProfileListQuery,
        RevokeDevicePayload, SaveUserProfilePayload, SelectProfilePayload, ServiceReply,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/profile-details", get(profile_details))
        .route("/api/v2/profile-details", get(profile_details_v2))
        .route("/api/v3/profile-details", get(profile_details_v3))
        .route("/api/account-setting", get(account_setting))
        .route("/api/device-logout", get(device_logout))
        .route("/api/logout-all", get(logout_all))
        .route("/api/delete-account", get(delete_account_get))
        .route("/api/device-sessions/revoke", post(revoke_device_session))
        .route(
            "/api/device-sessions/revoke-all",
            post(revoke_all_device_sessions),
        )
        .route("/api/user-profile-list", get(user_profile_list))
        .route("/api/save-userprofile", post(save_user_profile))
        .route("/api/get-userprofile/{id}", get(get_user_profile))
        .route("/api/delete-userprofile", post(delete_user_profile))
        .route("/api/select-userprofile/{id}", post(select_user_profile))
}

fn into_response(reply: ServiceReply) -> Response {
    match reply {
        ServiceReply::Json { status, body } => (
            StatusCode::from_u16(status).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR),
            Json(body),
        )
            .into_response(),
        ServiceReply::Ok { message, data } => ok_response(message, data).into_response(),
    }
}

async fn profile_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProfileDetailsQuery>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::profile_details(&state.pool, &auth, query, false).await?,
    ))
}

async fn profile_details_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProfileDetailsQuery>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::profile_details(&state.pool, &auth, query, false).await?,
    ))
}

async fn profile_details_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProfileDetailsQuery>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::profile_details(&state.pool, &auth, query, true).await?,
    ))
}

async fn account_setting(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::account_setting(&state.pool, &auth).await?,
    ))
}

async fn device_logout(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<DeviceLogoutQuery>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::device_logout(&state.pool, auth.id, query).await?,
    ))
}

async fn logout_all(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::logout_all(&state.pool, auth.id).await?,
    ))
}

async fn delete_account_get(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::delete_account_get(&state.pool, auth.id).await?,
    ))
}

async fn revoke_device_session(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<RevokeDevicePayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::revoke_device_session(&state.pool, &auth, payload).await?,
    ))
}

async fn revoke_all_device_sessions(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::revoke_all_device_sessions(&state.pool, &auth).await?,
    ))
}

async fn user_profile_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<ProfileListQuery>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::user_profile_list(&state.pool, &auth, query).await?,
    ))
}

async fn save_user_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveUserProfilePayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::save_user_profile(&state.pool, &auth, payload).await?,
    ))
}

async fn get_user_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::get_user_profile(&state.pool, &auth, id).await?,
    ))
}

async fn delete_user_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteUserProfilePayload>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::delete_user_profile(&state.pool, auth.id, payload).await?,
    ))
}

async fn select_user_profile(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
    payload: Option<Json<SelectProfilePayload>>,
) -> Result<Response, ApiError> {
    let auth = authenticate(&state, &headers).await?;
    Ok(into_response(
        service::select_user_profile(&state.pool, &auth, id, payload.map(|Json(p)| p)).await?,
    ))
}
