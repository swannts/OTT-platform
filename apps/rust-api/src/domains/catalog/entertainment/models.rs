use std::collections::{HashMap, HashSet};

use serde::Deserialize;
use sqlx::FromRow;

use crate::shared::AuthUser;

#[derive(Debug, Deserialize)]
pub struct EntertainmentListQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub cursor: Option<u64>,
    pub search: Option<String>,
    pub genre_id: Option<String>,
    pub actor_id: Option<String>,
    pub director_id: Option<String>,
    pub language: Option<String>,
    pub access: Option<String>,
    pub is_restricted: Option<i8>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    #[allow(dead_code)]
    pub content_type_alt: Option<String>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct ContentListV3Query {
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    #[serde(rename = "content_type")]
    pub content_type_new: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub is_restricted: Option<i8>,
    pub profile_id: Option<u64>,
}

#[derive(Debug, Deserialize)]
pub struct DetailsQuery {
    pub id: Option<u64>,
    pub movie_id: Option<u64>,
    pub tvshow_id: Option<u64>,
    pub episode_id: Option<u64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub profile_id: Option<u64>,
    #[allow(dead_code)]
    pub device_id: Option<String>,
}

#[derive(Debug, Deserialize)]
pub struct EpisodeListQuery {
    pub tvshow_id: Option<u64>,
    pub season_id: Option<u64>,
    pub search: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub profile_id: Option<u64>,
}

pub struct UserContext {
    pub auth: Option<AuthUser>,
    pub profile_id: Option<u64>,
    pub child_only: bool,
    pub user_plan_id: u64,
    pub user_plan_level: i64,
    pub purchased: HashMap<String, HashSet<u64>>,
}

#[derive(Debug, FromRow)]
pub struct EntRow {
    pub id: u64,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub content_type: Option<String>,
    pub trailer_url_type: Option<String>,
    pub trailer_url: Option<String>,
    pub video_upload_type: Option<String>,
    pub video_url_input: Option<String>,
    pub movie_access: Option<String>,
    pub imdb_rating: Option<String>,
    pub content_rating: Option<String>,
    pub plan_id: Option<u64>,
    pub plan_level: Option<i64>,
    pub language: Option<String>,
    pub duration: Option<String>,
    pub release_date: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub thumbnail_url: Option<String>,
    #[allow(dead_code)]
    pub bunny_video_url: Option<String>,
    pub blurhash: Option<String>,
    pub is_restricted: Option<i8>,
    #[allow(dead_code)]
    pub status: Option<i8>,
}

#[derive(Debug, FromRow)]
pub struct EpisodeRow {
    pub id: u64,
    pub entertainment_id: u64,
    pub season_id: Option<u64>,
    pub episode_number: Option<String>,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    #[allow(dead_code)]
    pub description_bn: Option<String>,
    pub access: Option<String>,
    pub plan_id: Option<u64>,
    pub plan_level: Option<i64>,
    pub duration: Option<String>,
    pub release_date: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    #[allow(dead_code)]
    pub trailer_url_type: Option<String>,
    #[allow(dead_code)]
    pub trailer_url: Option<String>,
    #[allow(dead_code)]
    pub video_upload_type: Option<String>,
    #[allow(dead_code)]
    pub video_url_input: Option<String>,
    pub imdb_rating: Option<String>,
    pub is_restricted: Option<i8>,
}

#[derive(Debug, FromRow)]
pub struct VideoRow {
    pub id: u64,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    #[allow(dead_code)]
    pub description_bn: Option<String>,
    pub access: Option<String>,
    pub plan_id: Option<u64>,
    pub plan_level: Option<i64>,
    pub duration: Option<String>,
    pub release_date: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub trailer_url_type: Option<String>,
    pub trailer_url: Option<String>,
    #[allow(dead_code)]
    pub video_upload_type: Option<String>,
    #[allow(dead_code)]
    pub video_url_input: Option<String>,
    pub imdb_rating: Option<String>,
    pub is_restricted: Option<i8>,
}

#[derive(Debug, FromRow)]
pub struct SeasonRow {
    pub id: u64,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub total_episode: i64,
}

#[derive(Debug, FromRow)]
pub struct StreamQualityRow {
    pub id: u64,
    pub url_type: Option<String>,
    pub url: Option<String>,
    pub quality: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct GenreMapRow {
    pub entertainment_id: u64,
    pub genre_id: u64,
    pub genre_name: Option<String>,
}
