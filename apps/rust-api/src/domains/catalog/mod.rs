pub mod castcrew;
pub mod catalog_movies;
pub mod dashboard;
pub mod entertainment;
pub mod genres;
pub mod live_categories;
pub mod livetv;
pub mod search_engagement;

use axum::Router;

use crate::core::AppState;

pub fn router() -> Router<AppState> {
    Router::new()
        .merge(entertainment::router())
        .merge(dashboard::router())
        .merge(livetv::router())
        .merge(live_categories::router())
        .merge(genres::router())
        .merge(castcrew::router())
        .merge(search_engagement::router())
}
