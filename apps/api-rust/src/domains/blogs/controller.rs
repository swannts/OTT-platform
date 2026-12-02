use crate::{http::response::{success, ApiError, Envelope}, AppState};
use axum::{extract::{Query, State}, http::HeaderMap, Json};
use axum::extract::Path;
use serde_json::Value;
use super::{service::Category,request::{bengali,Language,Listing},service};
pub async fn categories(State(state): State<AppState>, headers: HeaderMap, Query(language): Query<Language>)
    -> Result<Json<Envelope<Vec<Category>>>, ApiError>
{
    Ok(success(service::categories(&state,bengali(&headers,&language)).await?, "Blog categories retrieved successfully"))
}
pub async fn show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(language): Query<Language>,
    Path(key): Path<String>,
) -> Result<Json<Envelope<Value>>, ApiError> {
    Ok(success(service::show(&state,&key,bengali(&headers,&language)).await?, "Blog article details retrieved successfully"))
}
pub async fn index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(filters): Query<Listing>,
) -> Result<Json<Envelope<Value>>, ApiError> {
    Ok(success(service::index(&state,&filters,bengali(&headers,&filters.language)).await?, "Blog articles retrieved successfully"))
}
