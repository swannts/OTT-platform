use axum::{
    body::Body,
    extract::{Multipart, Path, Query, State},
    http::{header, HeaderMap, StatusCode},
    response::{Html, IntoResponse, Redirect, Response},
    routing::{delete, get, post, put},
    Json, Router,
};
use serde_json::Value;

use crate::{
    shared::{authenticate, ok_response, require_admin_permission},
    ApiError, AppState,
};

use super::{
    models::{
        AnalyticsQuery, AuditQuery, BannerInput, CampaignInput, CampaignsQuery, CastDetailsQuery,
        ConsentUpdateBody, HomepageCatalogQuery, PageQuery, RejectCampaignBody,
        ScheduleCampaignBody, ScheduleReportBody, UninstallBody,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/homepage-config", get(public_homepage_config))
        .route("/api/v3/cast-details", get(cast_details_v3))
        .route("/api/marketing/click/{token}", get(track_click))
        .route("/api/marketing/open/{token}", get(track_open))
        .route(
            "/api/marketing/unsubscribe/{token}",
            get(unsubscribe_prompt).post(unsubscribe),
        )
        .route(
            "/api/me/marketing-consents",
            get(marketing_consents_show).put(marketing_consents_update),
        )
        .route("/api/admin/audit-logs", get(audit_logs_index))
        .route("/api/admin/audit-logs/export", get(audit_logs_export))
        .route("/api/admin/analytics/overview", get(analytics_overview))
        .route("/api/admin/analytics/realtime", get(analytics_realtime))
        .route("/api/admin/analytics/export", get(analytics_export))
        .route(
            "/api/admin/analytics/reports",
            get(analytics_reports_index).post(analytics_reports_schedule),
        )
        .route(
            "/api/admin/analytics/reports/{report}",
            get(analytics_report_show),
        )
        .route("/api/admin/marketing/overview", get(marketing_overview))
        .route("/api/admin/marketing/dashboard", get(marketing_dashboard))
        .route(
            "/api/admin/marketing/campaigns",
            get(marketing_campaigns_index).post(marketing_campaigns_create),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}",
            put(marketing_campaigns_update),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/submit",
            post(marketing_campaigns_submit),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/approve",
            post(marketing_campaigns_approve),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/reject",
            post(marketing_campaigns_reject),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/schedule",
            post(marketing_campaigns_schedule),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/pause",
            post(marketing_campaigns_pause),
        )
        .route(
            "/api/admin/marketing/campaigns/{campaign}/analytics",
            get(marketing_campaigns_analytics),
        )
        .route("/api/admin/marketing/segments", get(marketing_segments))
        .route(
            "/api/admin/marketing/banners",
            get(marketing_banners_index).post(marketing_banners_create),
        )
        .route(
            "/api/admin/marketing/banners/content-types",
            get(marketing_banner_content_types),
        )
        .route(
            "/api/admin/marketing/banners/artwork",
            post(marketing_banner_artwork),
        )
        .route(
            "/api/admin/marketing/banners/{banner}",
            put(marketing_banners_update).delete(marketing_banners_delete),
        )
        .route(
            "/api/admin/marketing/homepage",
            get(marketing_homepage_get).put(marketing_homepage_update),
        )
        .route(
            "/api/admin/marketing/homepage/catalog",
            get(marketing_homepage_catalog),
        )
        .route(
            "/api/admin/marketing/homepage/revisions",
            get(marketing_homepage_revisions),
        )
        .route(
            "/api/admin/marketing/homepage/revisions/{revision}/rollback",
            post(marketing_homepage_rollback),
        )
        .route(
            "/api/admin/short-drama/installer/status",
            get(short_drama_installer_status),
        )
        .route(
            "/api/admin/short-drama/installer/install",
            post(short_drama_installer_install),
        )
        .route(
            "/api/admin/short-drama/installer/uninstall",
            delete(short_drama_installer_uninstall),
        )
}

async fn cast_details_v3(
    State(state): State<AppState>,
    Query(query): Query<CastDetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let payload = service::cast_details_v3(&state.pool, query).await?;
    Ok(ok_response("", payload))
}

async fn track_click(
    State(state): State<AppState>,
    Path(token): Path<String>,
) -> Result<Redirect, ApiError> {
    let dest = service::track_click(&state.pool, &token).await?;
    Ok(Redirect::temporary(&dest))
}

async fn track_open(
    State(state): State<AppState>,
    Path(token): Path<String>,
) -> Result<Response, ApiError> {
    let gif = service::track_open(&state.pool, &token).await?;
    Ok((
        [
            (header::CONTENT_TYPE, "image/gif"),
            (
                header::CACHE_CONTROL,
                "no-store, no-cache, must-revalidate, max-age=0",
            ),
        ],
        gif,
    )
        .into_response())
}

async fn unsubscribe_prompt(
    State(state): State<AppState>,
    Path(token): Path<String>,
) -> Result<Html<String>, ApiError> {
    Ok(Html(
        service::unsubscribe_prompt(&state.pool, &token).await?,
    ))
}

async fn unsubscribe(
    State(state): State<AppState>,
    Path(token): Path<String>,
) -> Result<Html<String>, ApiError> {
    Ok(Html(service::unsubscribe(&state.pool, &token).await?))
}

async fn marketing_consents_show(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok(Json(
        service::marketing_consents_show(&state.pool, user.id).await?,
    ))
}

async fn marketing_consents_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<ConsentUpdateBody>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    Ok(Json(
        service::marketing_consents_update(&state.pool, user.id, body).await?,
    ))
}

async fn audit_logs_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AuditQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("audit.view")).await?;
    Ok(Json(service::audit_logs_index(&state.pool, query).await?))
}

async fn audit_logs_export(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AuditQuery>,
) -> Result<Response, ApiError> {
    require_admin_permission(&state, &headers, Some("audit.export")).await?;
    let (filename, csv) = service::audit_logs_export(&state.pool, query).await?;
    Ok((
        [
            (header::CONTENT_TYPE, "text/csv; charset=UTF-8".to_owned()),
            (
                header::CONTENT_DISPOSITION,
                format!("attachment; filename=\"{filename}\""),
            ),
        ],
        Body::from(csv),
    )
        .into_response())
}

async fn analytics_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AnalyticsQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::analytics_overview(&state.pool, user.id, query).await?,
    ))
}

async fn analytics_realtime(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    Ok(Json(
        service::analytics_realtime(&state.pool, user.id).await?,
    ))
}

async fn analytics_export(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AnalyticsQuery>,
) -> Result<Response, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("analytics.export")).await?;
    let (filename, csv) = service::analytics_export(&state.pool, user.id, query).await?;
    Ok((
        [
            (header::CONTENT_TYPE, "text/csv; charset=UTF-8".to_owned()),
            (
                header::CONTENT_DISPOSITION,
                format!("attachment; filename=\"{filename}\""),
            ),
        ],
        Body::from(csv),
    )
        .into_response())
}

async fn analytics_reports_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("analytics.export")).await?;
    Ok(Json(
        service::analytics_reports_index(&state.pool, user.id, query).await?,
    ))
}

async fn analytics_reports_schedule(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<ScheduleReportBody>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = require_admin_permission(&state, &headers, Some("analytics.export")).await?;
    Ok((
        StatusCode::CREATED,
        Json(service::analytics_reports_schedule(&state.pool, user.id, body).await?),
    ))
}

async fn analytics_report_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(report): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("analytics.export")).await?;
    Ok(Json(
        service::analytics_report_show(&state.pool, user.id, report).await?,
    ))
}

async fn marketing_overview(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(service::marketing_overview(&state.pool).await?))
}

async fn marketing_dashboard(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(service::marketing_dashboard(&state.pool).await?))
}

async fn marketing_campaigns_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<CampaignsQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(
        service::marketing_campaigns_index(&state.pool, query).await?,
    ))
}

async fn marketing_campaigns_create(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<CampaignInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok((
        StatusCode::CREATED,
        Json(service::marketing_campaigns_create(&state.pool, user.id, body).await?),
    ))
}

async fn marketing_campaigns_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
    Json(body): Json<CampaignInput>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(
        service::marketing_campaigns_update(&state.pool, user.id, campaign_id, body).await?,
    ))
}

async fn marketing_campaigns_submit(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(
        service::marketing_campaigns_submit(&state.pool, user.id, campaign_id).await?,
    ))
}

async fn marketing_campaigns_approve(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.approve")).await?;
    Ok(Json(
        service::marketing_campaigns_approve(&state.pool, user.id, campaign_id).await?,
    ))
}

async fn marketing_campaigns_reject(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
    Json(body): Json<RejectCampaignBody>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.approve")).await?;
    Ok(Json(
        service::marketing_campaigns_reject(&state.pool, user.id, campaign_id, body).await?,
    ))
}

async fn marketing_campaigns_schedule(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
    Json(body): Json<ScheduleCampaignBody>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(
        service::marketing_campaigns_schedule(&state.pool, user.id, campaign_id, body).await?,
    ))
}

async fn marketing_campaigns_pause(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user =
        require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(
        service::marketing_campaigns_pause(&state.pool, user.id, campaign_id).await?,
    ))
}

async fn marketing_campaigns_analytics(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(campaign_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(
        service::marketing_campaigns_analytics(&state.pool, campaign_id).await?,
    ))
}

async fn marketing_segments(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.campaigns.manage")).await?;
    Ok(Json(service::marketing_segments(&state.pool).await?))
}

async fn marketing_banners_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(
        service::marketing_banners_index(&state.pool, query).await?,
    ))
}

async fn marketing_banner_content_types(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(
        service::marketing_banner_content_types(&state.pool).await?,
    ))
}

async fn marketing_banner_artwork(
    State(state): State<AppState>,
    headers: HeaderMap,
    mut multipart: Multipart,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;

    let mut file_bytes: Option<Vec<u8>> = None;
    let mut ext = "png".to_owned();
    while let Some(field) = multipart
        .next_field()
        .await
        .map_err(|_| ApiError::BadRequest("invalid multipart payload"))?
    {
        if field.name() == Some("image") {
            let content_type = field.content_type().unwrap_or("").to_ascii_lowercase();
            ext = match content_type.as_str() {
                "image/jpeg" | "image/jpg" => "jpg".to_owned(),
                "image/png" => "png".to_owned(),
                "image/webp" => "webp".to_owned(),
                _ => return Err(ApiError::BadRequest("image must be jpg, png, or webp")),
            };
            let bytes = field
                .bytes()
                .await
                .map_err(|_| ApiError::BadRequest("failed to read image"))?;
            if bytes.is_empty() || bytes.len() > 10 * 1024 * 1024 {
                return Err(ApiError::BadRequest("image must be <= 10MB"));
            }
            file_bytes = Some(bytes.to_vec());
            break;
        }
    }

    let bytes = file_bytes.ok_or(ApiError::BadRequest("image field is required"))?;
    Ok((
        StatusCode::CREATED,
        Json(service::save_banner_artwork(bytes, &ext)?),
    ))
}

async fn marketing_banners_create(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<BannerInput>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok((
        StatusCode::CREATED,
        Json(service::marketing_banners_create(&state.pool, user.id, body).await?),
    ))
}

async fn marketing_banners_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(banner_id): Path<u64>,
    Json(body): Json<BannerInput>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(
        service::marketing_banners_update(&state.pool, user.id, banner_id, body).await?,
    ))
}

async fn marketing_banners_delete(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(banner_id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(
        service::marketing_banners_delete(&state.pool, user.id, banner_id).await?,
    ))
}

async fn public_homepage_config(State(state): State<AppState>) -> Result<Json<Value>, ApiError> {
    Ok(Json(service::public_homepage_config(&state.pool).await?))
}

async fn marketing_homepage_get(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(service::marketing_homepage_get(&state.pool).await?))
}

async fn marketing_homepage_catalog(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<HomepageCatalogQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(
        service::marketing_homepage_catalog(&state.pool, query).await?,
    ))
}

async fn marketing_homepage_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<Value>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(
        service::marketing_homepage_update(&state.pool, user.id, body).await?,
    ))
}

async fn marketing_homepage_revisions(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<PageQuery>,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(
        service::marketing_homepage_revisions(&state.pool, query).await?,
    ))
}

async fn marketing_homepage_rollback(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(revision): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("marketing.banners.manage")).await?;
    Ok(Json(
        service::marketing_homepage_rollback(&state.pool, user.id, revision).await?,
    ))
}

async fn short_drama_installer_status(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("short_drama.manage")).await?;
    Ok(ok_response(
        "Installer status",
        service::short_drama_installer_status()?,
    ))
}

async fn short_drama_installer_install(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("short_drama.manage")).await?;
    Err(ApiError::BadRequest(
        "ShortDrama ZIP installation requires the Laravel PHP artisan installer.",
    ))
}

async fn short_drama_installer_uninstall(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<UninstallBody>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    require_admin_permission(&state, &headers, Some("short_drama.manage")).await?;
    Ok(ok_response(
        "ShortDrama add-on deregistered.",
        service::short_drama_installer_uninstall(body)?,
    ))
}
