use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
    routing::{get, patch, post, put},
    Json, Router,
};
use serde_json::json;
use uuid::Uuid;

use crate::{shared::require_admin_permission, ApiError, AppState};

use super::{
    models::{
        AcceptInvitationPayload, AdminLoginPayload, InviteStaffPayload, RbacOutcome,
        RoleListFilters, RoleUpsertPayload, StaffFilters, UpdateStaffRolesPayload,
        UpdateStaffStatusPayload,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/admin/login", post(admin_login))
        .route("/api/admin/invitations/accept", post(accept_invitation))
        .route("/api/admin/roles", get(list_roles).post(create_role))
        .route(
            "/api/admin/roles/{role}",
            get(show_role).put(update_role).delete(delete_role),
        )
        .route("/api/admin/staff", get(list_staff))
        .route("/api/admin/staff/invitations", post(invite_staff))
        .route("/api/admin/staff/{user}/roles", put(update_staff_roles))
        .route("/api/admin/staff/{user}/status", patch(update_staff_status))
        .route(
            "/api/admin/staff/{user}/sessions/revoke",
            post(revoke_staff_sessions),
        )
        .route(
            "/api/admin/staff/{user}/permissions",
            get(staff_effective_permissions),
        )
}

fn into_response(outcome: RbacOutcome) -> Response {
    match outcome {
        RbacOutcome::Ok(body) => Json(body).into_response(),
        RbacOutcome::Created(body) => (StatusCode::CREATED, Json(body)).into_response(),
        RbacOutcome::MessageError { status, message } => {
            let code = StatusCode::from_u16(status).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR);
            (code, Json(json!({ "message": message }))).into_response()
        }
    }
}

fn request_id_from_headers(headers: &HeaderMap) -> String {
    if let Some(raw) = headers.get("X-Request-ID").and_then(|v| v.to_str().ok()) {
        if !raw.is_empty()
            && raw.len() <= 64
            && raw
                .chars()
                .all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | ':' | '-'))
        {
            return raw.to_owned();
        }
    }
    Uuid::new_v4().to_string()
}

async fn admin_login(
    State(state): State<AppState>,
    Json(payload): Json<AdminLoginPayload>,
) -> Result<Response, ApiError> {
    Ok(into_response(
        service::admin_login(&state.pool, payload).await?,
    ))
}

async fn accept_invitation(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<AcceptInvitationPayload>,
) -> Result<Response, ApiError> {
    let req_id = request_id_from_headers(&headers);
    Ok(into_response(
        service::accept_invitation(&state.pool, &req_id, payload).await?,
    ))
}

async fn list_roles(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(filters): Query<RoleListFilters>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("admin.roles.view")).await?;
    Ok(Json(service::list_roles(&state.pool, filters).await?).into_response())
}

async fn create_role(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<RoleUpsertPayload>,
) -> Result<Response, ApiError> {
    let actor = require_admin_permission(&state, &headers, Some("admin.roles.create")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(into_response(
        service::create_role(&state.pool, actor.id, &req_id, payload).await?,
    ))
}

async fn show_role(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(role_id): Path<u64>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("admin.roles.view")).await?;
    Ok(Json(service::show_role(&state.pool, role_id).await?).into_response())
}

async fn update_role(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(role_id): Path<u64>,
    Json(payload): Json<RoleUpsertPayload>,
) -> Result<Response, ApiError> {
    let actor = require_admin_permission(&state, &headers, Some("admin.roles.update")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(into_response(
        service::update_role(&state.pool, actor.id, &req_id, role_id, payload).await?,
    ))
}

async fn delete_role(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(role_id): Path<u64>,
) -> Result<Response, ApiError> {
    let actor = require_admin_permission(&state, &headers, Some("admin.roles.delete")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(into_response(
        service::delete_role(&state.pool, actor.id, &req_id, role_id).await?,
    ))
}

async fn list_staff(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(filters): Query<StaffFilters>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("admin.staff.view")).await?;
    Ok(Json(service::list_staff(&state.pool, filters).await?).into_response())
}

async fn invite_staff(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<InviteStaffPayload>,
) -> Result<Response, ApiError> {
    let actor = require_admin_permission(&state, &headers, Some("admin.staff.invite")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(into_response(
        service::invite_staff(&state.pool, actor.id, &req_id, payload).await?,
    ))
}

async fn update_staff_roles(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_user_id): Path<u64>,
    Json(payload): Json<UpdateStaffRolesPayload>,
) -> Result<Response, ApiError> {
    let actor =
        require_admin_permission(&state, &headers, Some("admin.staff.roles.update")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(into_response(
        service::update_staff_roles(&state.pool, actor.id, &req_id, target_user_id, payload)
            .await?,
    ))
}

async fn update_staff_status(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_user_id): Path<u64>,
    Json(payload): Json<UpdateStaffStatusPayload>,
) -> Result<Response, ApiError> {
    let actor =
        require_admin_permission(&state, &headers, Some("admin.staff.status.update")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(into_response(
        service::update_staff_status(&state.pool, actor.id, &req_id, target_user_id, payload)
            .await?,
    ))
}

async fn revoke_staff_sessions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_user_id): Path<u64>,
) -> Result<Response, ApiError> {
    let actor =
        require_admin_permission(&state, &headers, Some("admin.staff.sessions.revoke")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(
        Json(service::revoke_staff_sessions(&state.pool, actor.id, &req_id, target_user_id).await?)
            .into_response(),
    )
}

async fn staff_effective_permissions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(target_user_id): Path<u64>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("admin.staff.view")).await?;
    Ok(
        Json(service::staff_effective_permissions(&state.pool, target_user_id).await?)
            .into_response(),
    )
}
