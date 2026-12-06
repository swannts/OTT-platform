use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::{get, patch, post},
    Json, Router,
};
use serde_json::Value;
use uuid::Uuid;

use crate::{shared::require_admin_permission, ApiError, AppState};

use super::{
    models::{
        AddNoteInput, CreateIncidentInput, CreateTicketInput, CustomerSearchQuery, EscalateInput,
        IncidentsQuery, JobsQuery, LogsQuery, TicketsQuery, UpdateIncidentInput, UpdateTicketInput,
        VisitorEventInput,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/analytics/events", post(record_visitor_event))
        .route("/api/admin/operations/overview", get(operations_overview))
        .route("/api/admin/operations/health", get(operations_health))
        .route("/api/admin/operations/playback", get(operations_playback))
        .route("/api/admin/operations/logs", get(operations_logs))
        .route("/api/admin/operations/jobs", get(operations_jobs))
        .route("/api/admin/operations/jobs/{job}/retry", post(retry_job))
        .route(
            "/api/admin/operations/incidents",
            get(list_incidents).post(create_incident),
        )
        .route(
            "/api/admin/operations/incidents/{incident}",
            patch(update_incident),
        )
        .route("/api/admin/support/overview", get(support_overview))
        .route("/api/admin/support/customers", get(support_customers))
        .route(
            "/api/admin/support/customers/{customer}",
            get(support_customer_detail),
        )
        .route(
            "/api/admin/support/customers/{customer}/payments",
            get(support_customer_payments),
        )
        .route(
            "/api/admin/support/customers/{customer}/devices",
            get(support_customer_devices),
        )
        .route(
            "/api/admin/support/customers/{customer}/playback",
            get(support_customer_playback),
        )
        .route(
            "/api/admin/support/customers/{customer}/playback-sessions/{session}/revoke",
            post(revoke_playback_session),
        )
        .route(
            "/api/admin/support/customers/{customer}/devices/{device}/revoke",
            post(revoke_device_session),
        )
        .route(
            "/api/admin/support/tickets",
            get(support_tickets).post(create_support_ticket),
        )
        .route("/api/admin/support/assignees", get(support_assignees))
        .route(
            "/api/admin/support/tickets/{ticket}",
            get(show_support_ticket).patch(update_support_ticket),
        )
        .route(
            "/api/admin/support/tickets/{ticket}/notes",
            post(add_ticket_note),
        )
        .route(
            "/api/admin/support/tickets/{ticket}/escalate",
            post(escalate_ticket),
        )
}

fn request_id_from_headers(headers: &HeaderMap) -> String {
    if let Some(raw) = headers.get("x-request-id").and_then(|v| v.to_str().ok()) {
        let valid = !raw.is_empty()
            && raw.len() <= 64
            && raw
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_' | b':' | b'-'));
        if valid {
            return raw.to_owned();
        }
    }
    Uuid::new_v4().to_string()
}

async fn record_visitor_event(
    State(state): State<AppState>,
    Json(input): Json<VisitorEventInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    Ok((
        StatusCode::ACCEPTED,
        Json(service::record_visitor_event(&state.pool, input).await?),
    ))
}

async fn operations_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.health.view")).await?;
    Ok(Json(service::operations_overview(&state.pool).await?))
}

async fn operations_health(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.health.view")).await?;
    Ok(Json(service::operations_health(&state.pool).await?))
}

async fn operations_playback(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("analytics.playback.view")).await?;
    Ok(Json(service::operations_playback(&state.pool).await?))
}

async fn operations_logs(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<LogsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.logs.view")).await?;
    Ok(Json(service::operations_logs(&state.pool, query).await?))
}

async fn operations_jobs(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<JobsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.jobs.view")).await?;
    Ok(Json(service::operations_jobs(&state.pool, query).await?))
}

async fn retry_job(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(job): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("operations.jobs.retry")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::retry_job(&state.pool, admin.id, &req_id, &job).await?,
    ))
}

async fn list_incidents(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<IncidentsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("operations.incidents.manage")).await?;
    Ok(Json(service::list_incidents(&state.pool, query).await?))
}

async fn create_incident(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<CreateIncidentInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.incidents.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok((
        StatusCode::CREATED,
        Json(service::create_incident(&state.pool, admin.id, &req_id, input).await?),
    ))
}

async fn update_incident(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(incident): Path<u64>,
    Json(input): Json<UpdateIncidentInput>,
) -> Result<Json<Value>, ApiError> {
    let admin =
        require_admin_permission(&state, &headers, Some("operations.incidents.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::update_incident(&state.pool, admin.id, &req_id, incident, input).await?,
    ))
}

async fn support_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    Ok(Json(service::support_overview(&state.pool).await?))
}

async fn support_customers(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<CustomerSearchQuery>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.accounts.view")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::support_customers(&state.pool, admin.id, &req_id, query).await?,
    ))
}

async fn support_customer_detail(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(customer): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.accounts.view")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::support_customer_detail(&state.pool, admin.id, &req_id, customer).await?,
    ))
}

async fn support_customer_payments(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(customer): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.payments.view")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::support_customer_payments(&state.pool, admin.id, &req_id, customer).await?,
    ))
}

async fn support_customer_devices(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(customer): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.devices.view")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::support_customer_devices(&state.pool, admin.id, &req_id, customer).await?,
    ))
}

async fn support_customer_playback(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(customer): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.playback.view")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::support_customer_playback(&state.pool, admin.id, &req_id, customer).await?,
    ))
}

async fn revoke_playback_session(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((customer, session)): Path<(u64, u64)>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.sessions.revoke")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::revoke_playback_session(&state.pool, admin.id, &req_id, customer, session).await?,
    ))
}

async fn revoke_device_session(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path((customer, device)): Path<(u64, u64)>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.sessions.revoke")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::revoke_device_session(&state.pool, admin.id, &req_id, customer, device).await?,
    ))
}

async fn support_tickets(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<TicketsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    Ok(Json(service::support_tickets(&state.pool, query).await?))
}

async fn support_assignees(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    Ok(Json(service::support_assignees(&state.pool).await?))
}

async fn create_support_ticket(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(input): Json<CreateTicketInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok((
        StatusCode::CREATED,
        Json(service::create_support_ticket(&state.pool, admin.id, &req_id, input).await?),
    ))
}

async fn show_support_ticket(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(ticket): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::show_support_ticket(&state.pool, admin.id, &req_id, ticket).await?,
    ))
}

async fn update_support_ticket(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(ticket): Path<u64>,
    Json(input): Json<UpdateTicketInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::update_support_ticket(&state.pool, admin.id, &req_id, ticket, input).await?,
    ))
}

async fn add_ticket_note(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(ticket): Path<u64>,
    Json(input): Json<AddNoteInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok((
        StatusCode::CREATED,
        Json(service::add_ticket_note(&state.pool, admin.id, &req_id, ticket, input).await?),
    ))
}

async fn escalate_ticket(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(ticket): Path<u64>,
    Json(input): Json<EscalateInput>,
) -> Result<Json<Value>, ApiError> {
    let admin = require_admin_permission(&state, &headers, Some("support.tickets.manage")).await?;
    let req_id = request_id_from_headers(&headers);
    Ok(Json(
        service::escalate_ticket(&state.pool, admin.id, &req_id, ticket, input).await?,
    ))
}
