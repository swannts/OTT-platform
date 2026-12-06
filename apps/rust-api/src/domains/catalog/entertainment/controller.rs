use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::get,
    Json, Router,
};
use serde_json::{json, Value};

use crate::{
    shared::{authenticate_optional, ok_response},
    ApiError, AppState,
};

use super::{
    models::{ContentListV3Query, DetailsQuery, EntertainmentListQuery, EpisodeListQuery},
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/v3/movie-list", get(movie_list_v3))
        .route("/api/v3/tvshow-list", get(tvshow_list_v3))
        .route("/api/v3/content-list", get(content_list_v3))
        .route("/api/v3/episode-list", get(episode_list_v3))
        .route("/api/v3/content-details", get(content_details_v3))
        .route("/api/movie-details", get(movie_details))
        .route("/api/v2/movie-details", get(movie_details_v2))
        .route("/api/tvshow-list", get(tvshow_list))
        .route("/api/v2/tvshow-list", get(tvshow_list_v2))
        .route("/api/tvshow-details", get(tvshow_details))
        .route("/api/v2/tvshow-details", get(tvshow_details_v2))
        .route("/api/episode-list", get(episode_list))
        .route("/api/episode-details", get(episode_details))
        .route("/api/v2/episode-details", get(episode_details_v2))
        .route("/api/coming-soon", get(coming_soon))
        .route("/api/genre-content-list", get(genre_content_list))
        .route("/api/tvshows/{tvshow}/plan-level", get(tvshow_plan_level))
}

fn detect_device_type(headers: &HeaderMap) -> String {
    headers
        .get("device-type")
        .and_then(|v| v.to_str().ok())
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or("mobile")
        .to_owned()
}

async fn movie_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_movie_list_v3(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Movie list", data))
}

async fn tvshow_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let (data, _, _, _) =
        service::get_tvshow_list(&state.pool, auth, &device_type, &q, false).await?;
    Ok(ok_response("TV show list", json!(data)))
}

async fn tvshow_list_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let (data, _, _, _) =
        service::get_tvshow_list(&state.pool, auth, &device_type, &q, false).await?;
    Ok(ok_response("TV show list", json!(data)))
}

async fn tvshow_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let (data, has_more, next_cursor, per_page) =
        service::get_tvshow_list(&state.pool, auth, &device_type, &q, true).await?;
    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "TV show list",
            "data": data,
            "has_more": has_more,
            "hasMore": has_more,
            "next_cursor": next_cursor,
            "per_page": per_page,
        })),
    ))
}

async fn content_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<ContentListV3Query>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_content_list_v3(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Content list", data))
}

async fn episode_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EpisodeListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_episode_list(&state.pool, auth, &device_type, &q, false).await?;
    Ok(ok_response("Episode list", data))
}

async fn episode_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EpisodeListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_episode_list(&state.pool, auth, &device_type, &q, true).await?;
    Ok(ok_response("Episode list", data))
}

async fn movie_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let id = q
        .movie_id
        .or(q.id)
        .ok_or(ApiError::BadRequest("movie_id is required"))?;
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::load_entertainment_details(
        &state.pool,
        auth,
        &device_type,
        id,
        Some("movie"),
        q.profile_id,
    )
    .await?;
    Ok(ok_response("Movie details", data))
}

async fn movie_details_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    movie_details(State(state), headers, Query(q)).await
}

async fn tvshow_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let id = q
        .tvshow_id
        .or(q.id)
        .ok_or(ApiError::BadRequest("tvshow_id is required"))?;
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::load_entertainment_details(
        &state.pool,
        auth,
        &device_type,
        id,
        Some("tvshow"),
        q.profile_id,
    )
    .await?;
    Ok(ok_response("TV show details", data))
}

async fn tvshow_details_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    tvshow_details(State(state), headers, Query(q)).await
}

async fn episode_details(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let id = q
        .episode_id
        .or(q.id)
        .ok_or(ApiError::BadRequest("episode_id is required"))?;
    let auth = authenticate_optional(&state, &headers).await;
    let data = service::get_episode_details(&state.pool, auth, id, q.profile_id).await?;
    Ok(ok_response("Episode details", data))
}

async fn episode_details_v2(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    episode_details(State(state), headers, Query(q)).await
}

async fn content_details_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DetailsQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_content_details_v3(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Content details", data))
}

async fn coming_soon(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let data = service::get_coming_soon(&state.pool, auth, q).await?;
    Ok(ok_response("Coming soon list", data))
}

async fn genre_content_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<EntertainmentListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let data = service::get_genre_content_list(&state.pool, auth, &device_type, q).await?;
    Ok(ok_response("Content list", data))
}

async fn tvshow_plan_level(
    State(state): State<AppState>,
    Path(tvshow_id): Path<u64>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let body = service::get_tvshow_plan_level(&state.pool, tvshow_id).await?;
    Ok((StatusCode::OK, Json(body)))
}
