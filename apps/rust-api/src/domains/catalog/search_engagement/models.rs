use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

#[derive(Debug, Deserialize)]
pub struct WatchlistQuery {
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub profile_id: Option<u64>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveWatchlistPayload {
    pub entertainment_id: Option<u64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub entertainment_type: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct DeleteIdsPayload {
    pub id: Option<Value>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub entertainment_type: Option<String>,
    pub episode_id: Option<u64>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct RemoveWatchlistQuery {
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveContinueWatchPayload {
    pub entertainment_id: Option<u64>,
    pub entertainment_type: Option<String>,
    pub episode_id: Option<u64>,
    pub watched_time: Option<String>,
    pub total_watched_time: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct RatingListQuery {
    pub entertainment_id: Option<u64>,
    pub movie_id: Option<u64>,
    pub sort: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveRatingPayload {
    pub entertainment_id: Option<u64>,
    pub rating: Option<f64>,
    pub review: Option<String>,
}

#[derive(Debug, Deserialize)]
pub struct UpdateRatingPayload {
    pub id: Option<u64>,
    pub rating: Option<f64>,
    pub review: Option<String>,
}

#[derive(Debug, Deserialize)]
pub struct DeleteIdPayload {
    pub id: Option<Value>,
}

#[derive(Debug, Deserialize)]
pub struct SaveLikesPayload {
    pub entertainment_id: Option<u64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub is_like: Option<i8>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveReminderPayload {
    pub entertainment_id: Option<u64>,
    pub release_date: Option<String>,
    pub is_remind: Option<i8>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveViewPayload {
    pub entertainment_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SearchListQuery {
    pub search: Option<String>,
    pub search_type: Option<String>,
    pub genre_id: Option<String>,
    pub actor_id: Option<String>,
    pub director_id: Option<String>,
    pub language: Option<String>,
    pub access: Option<String>,
    pub is_restricted: Option<i8>,
    pub profile_id: Option<u64>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct SaveSearchPayload {
    pub search_query: Option<String>,
    pub search_id: Option<u64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct DeleteSearchQuery {
    pub id: Option<u64>,
    #[serde(rename = "type")]
    pub action_type: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, FromRow)]
pub struct WatchlistRow {
    pub id: u64,
    pub entertainment_id: u64,
    pub user_id: u64,
    pub profile_id: Option<u64>,
    pub content_type: Option<String>,
    pub ent_name: Option<String>,
    pub ent_name_bn: Option<String>,
    pub ent_slug: Option<String>,
    pub ent_desc: Option<String>,
    pub ent_desc_bn: Option<String>,
    pub ent_poster: Option<String>,
    pub ent_poster_tv: Option<String>,
    pub ent_access: Option<String>,
    pub ent_plan_id: Option<u64>,
    pub ent_plan_level: Option<i64>,
    pub ent_imdb: Option<String>,
    pub ent_duration: Option<String>,
    pub ent_release_date: Option<String>,
    pub ent_trailer_type: Option<String>,
    pub ent_trailer_url: Option<String>,
    pub vid_name: Option<String>,
    pub vid_name_bn: Option<String>,
    pub vid_slug: Option<String>,
    pub vid_desc: Option<String>,
    pub vid_desc_bn: Option<String>,
    pub vid_poster: Option<String>,
    pub vid_poster_tv: Option<String>,
    pub vid_access: Option<String>,
    pub vid_plan_id: Option<u64>,
    pub vid_plan_level: Option<i64>,
    pub vid_imdb: Option<String>,
    pub vid_duration: Option<String>,
    pub vid_release_date: Option<String>,
    pub vid_trailer_type: Option<String>,
    pub vid_trailer_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct ContinueWatchRow {
    pub id: u64,
    pub entertainment_id: u64,
    pub user_id: u64,
    pub profile_id: Option<u64>,
    pub entertainment_type: Option<String>,
    pub episode_id: Option<u64>,
    pub watched_time: Option<String>,
    pub total_watched_time: Option<String>,
    pub ent_name: Option<String>,
    pub ent_slug: Option<String>,
    pub ent_desc: Option<String>,
    pub ent_poster: Option<String>,
    pub ent_thumb: Option<String>,
    pub ep_name: Option<String>,
    pub ep_poster: Option<String>,
    pub ep_season_id: Option<u64>,
    pub season_name: Option<String>,
    pub vid_name: Option<String>,
    pub vid_slug: Option<String>,
    pub vid_desc: Option<String>,
    pub vid_poster: Option<String>,
    pub vid_thumb: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct ReviewRow {
    pub id: u64,
    pub entertainment_id: u64,
    pub user_id: u64,
    pub rating: Option<f64>,
    pub review: Option<String>,
    pub created_at: Option<String>,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub user_avatar: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct SearchHistoryRow {
    pub id: u64,
    pub user_id: u64,
    pub profile_id: Option<u64>,
    pub search_query: Option<String>,
    pub search_id: Option<u64>,
    pub content_type: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct PopularSearchRow {
    pub search_id: u64,
    pub content_type: Option<String>,
    pub search_query: Option<String>,
    #[allow(dead_code)]
    pub total: i64,
    pub ent_name: Option<String>,
    #[allow(dead_code)]
    pub ent_slug: Option<String>,
    pub ep_name: Option<String>,
    pub vid_name: Option<String>,
    #[allow(dead_code)]
    pub vid_slug: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct EntertainmentSearchRow {
    pub id: u64,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    #[allow(dead_code)]
    pub description_bn: Option<String>,
    pub content_type: Option<String>,
    pub movie_access: Option<String>,
    pub plan_id: Option<u64>,
    pub plan_level: Option<i64>,
    pub imdb_rating: Option<String>,
    pub duration: Option<String>,
    pub release_date: Option<String>,
    #[allow(dead_code)]
    pub trailer_url_type: Option<String>,
    #[allow(dead_code)]
    pub trailer_url: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    #[allow(dead_code)]
    pub blurhash: Option<String>,
    pub is_restricted: Option<i8>,
}

#[derive(Debug, FromRow)]
pub struct VideoSearchRow {
    pub id: u64,
    pub name: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub access: Option<String>,
    #[allow(dead_code)]
    pub plan_id: Option<u64>,
    pub imdb_rating: Option<String>,
    pub duration: Option<String>,
    pub release_date: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct ChannelSearchRow {
    pub id: u64,
    pub name: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub access: Option<String>,
    #[allow(dead_code)]
    pub plan_id: Option<u64>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub category_name: Option<String>,
}
