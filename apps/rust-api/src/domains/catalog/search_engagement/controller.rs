use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::{delete, get, post, put},
    Json, Router,
};
use serde_json::{json, Value};

use crate::{
    shared::{authenticate, authenticate_optional, ok_response},
    ApiError, AppState,
};

use super::{
    models::{
        DeleteIdPayload, DeleteIdsPayload, DeleteSearchQuery, RatingListQuery,
        RemoveWatchlistQuery, SaveContinueWatchPayload, SaveLikesPayload, SaveRatingPayload,
        SaveReminderPayload, SaveSearchPayload, SaveViewPayload, SaveWatchlistPayload,
        SearchListQuery, UpdateRatingPayload, WatchlistQuery,
    },
    service,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/watch-list", get(watch_list))
        .route("/api/v3/watch-list", get(watch_list_v3))
        .route("/api/save-watchlist", post(save_watchlist))
        .route("/api/delete-watchlist", post(delete_watchlist))
        .route(
            "/api/watch-list/{entertainment_id}",
            delete(remove_watchlist),
        )
        .route("/api/continuewatch-list", get(continuewatch_list))
        .route("/api/v3/continuewatch-list", get(continuewatch_list_v3))
        .route("/api/save-continuewatch", post(save_continuewatch))
        .route("/api/delete-continuewatch", post(delete_continuewatch))
        .route("/api/get-rating", get(get_rating))
        .route("/api/save-rating", post(save_rating))
        .route("/api/delete-rating", post(delete_rating))
        .route("/api/update-rating", put(update_rating))
        .route("/api/save-likes", post(save_likes))
        .route("/api/save-reminder", post(save_reminder))
        .route("/api/delete-reminder", post(delete_reminder))
        .route(
            "/api/save-entertainment-views",
            post(save_entertainment_views),
        )
        .route("/api/search-list", get(search_list))
        .route("/api/v3/search-list", get(search_history_list_v3))
        .route("/api/v3/popular-search-list", get(popular_search_list_v3))
        .route("/api/v3/get-search", get(get_search_v3))
        .route("/api/v3/get-search-data", get(get_search_data_v3))
        .route("/api/save-search", post(save_search))
        .route("/api/delete-search", get(delete_search))
        .route("/api/gallery-list", get(gallery_list))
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

async fn watch_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<WatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = service::get_watch_list(&state.pool, user, q).await?;
    Ok(ok_response("Watchlist retrieved successfully.", data))
}

async fn watch_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<WatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let device_type = detect_device_type(&headers);
    let data = service::get_watch_list_v3(&state.pool, user, &device_type, q).await?;
    Ok(ok_response("Watchlist retrieved successfully.", data))
}

async fn save_watchlist(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveWatchlistPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::save_watchlist(&state.pool, user, payload).await?;
    Ok(ok_response("Added to watchlist successfully.", Value::Null))
}

async fn delete_watchlist(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteIdsPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::delete_watchlist(&state.pool, user, payload).await?;
    Ok(ok_response("Removed from watchlist", Value::Null))
}

async fn remove_watchlist(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(entertainment_id): Path<u64>,
    Query(q): Query<RemoveWatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::remove_watchlist(&state.pool, user, entertainment_id, q).await?;
    Ok(ok_response(
        "Removed from watchlist successfully.",
        Value::Null,
    ))
}

async fn continuewatch_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<WatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = service::get_continuewatch_list(&state.pool, user, q).await?;
    Ok(ok_response("Continue watch list", data))
}

async fn continuewatch_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<WatchlistQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = service::get_continuewatch_list_v3(&state.pool, user, q).await?;
    Ok(ok_response("Continue watch list", data))
}

async fn save_continuewatch(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveContinueWatchPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    if payload
        .watched_time
        .as_deref()
        .is_none_or(|w| w.is_empty() || w == "00:00:00")
    {
        return Ok(ok_response("Saved successfully", Value::Null));
    }
    let user = authenticate(&state, &headers).await?;
    service::save_continuewatch(&state.pool, user, payload).await?;
    Ok(ok_response("Saved successfully", Value::Null))
}

async fn delete_continuewatch(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteIdsPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::delete_continuewatch(&state.pool, user, payload).await?;
    Ok(ok_response("Continue watching item removed", Value::Null))
}

async fn get_rating(
    State(state): State<AppState>,
    Query(q): Query<RatingListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let data = service::get_rating(&state.pool, q).await?;
    Ok(ok_response("Review list", data))
}

async fn save_rating(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveRatingPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let msg = service::save_rating(&state.pool, user, payload).await?;
    Ok(ok_response(msg, Value::Null))
}

async fn update_rating(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<UpdateRatingPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = service::update_rating(&state.pool, user, payload).await?;
    Ok(ok_response("Rating updated successfully!", data))
}

async fn delete_rating(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteIdPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let rating_count = service::delete_rating(&state.pool, user, payload).await?;
    Ok((
        StatusCode::OK,
        Json(json!({
            "status": true,
            "message": "Rating deleted successfully.",
            "data": Value::Null,
            "rating_count": rating_count,
        })),
    ))
}

async fn save_likes(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveLikesPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let msg = service::save_likes(&state.pool, user, payload).await?;
    Ok(ok_response(msg, Value::Null))
}

async fn save_reminder(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveReminderPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let msg = service::save_reminder(&state.pool, user, payload).await?;
    Ok(ok_response(msg, Value::Null))
}

async fn delete_reminder(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<DeleteIdPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::delete_reminder(&state.pool, user, payload).await?;
    Ok(ok_response("Reminder removed successfully.", Value::Null))
}

async fn save_entertainment_views(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveViewPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let msg = service::save_entertainment_views(&state.pool, user, payload).await?;
    Ok(ok_response(msg, Value::Null))
}

async fn search_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let data = service::get_search_list(&state.pool, auth, q).await?;
    Ok(ok_response("Search list", data))
}

async fn search_history_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = service::get_search_history_list_v3(&state.pool, user, q).await?;
    Ok(ok_response("Search history list", data))
}

async fn popular_search_list_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let data = service::get_popular_search_list_v3(&state.pool, user, q).await?;
    Ok(ok_response("Popular search list", data))
}

async fn get_search_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let body = service::run_search_v3(&state.pool, auth, &device_type, &q, false).await?;
    Ok((StatusCode::OK, Json(body)))
}

async fn get_search_data_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<SearchListQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let auth = authenticate_optional(&state, &headers).await;
    let device_type = detect_device_type(&headers);
    let body = service::run_search_v3(&state.pool, auth, &device_type, &q, true).await?;
    Ok((StatusCode::OK, Json(body)))
}

async fn save_search(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(payload): Json<SaveSearchPayload>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    service::save_search(&state.pool, user, payload).await?;
    Ok(ok_response("Search saved successfully.", Value::Null))
}

async fn delete_search(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(q): Query<DeleteSearchQuery>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let msg = service::delete_search(&state.pool, user, q).await?;
    Ok(ok_response(msg, Value::Null))
}

async fn gallery_list(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let _user = authenticate(&state, &headers).await?;
    Ok(ok_response("Gallery list", json!([])))
}
