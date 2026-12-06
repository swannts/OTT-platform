use std::collections::{HashMap, HashSet};

use serde::Deserialize;
use sqlx::FromRow;

use crate::shared::AuthUser;

#[derive(Debug, Deserialize)]
pub struct DashboardQuery {
    pub is_restricted: Option<i8>,
    pub profile_id: Option<u64>,
    pub banner_for: Option<String>,
    pub slug: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

pub struct DashboardContext {
    pub auth: Option<AuthUser>,
    pub profile_id: Option<u64>,
    pub child_only: bool,
    pub user_plan_id: u64,
    pub user_plan_level: i64,
    pub purchased: HashMap<String, HashSet<u64>>,
}

#[derive(Debug, Clone, FromRow)]
pub struct EntSummaryRow {
    pub id: u64,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub content_type: Option<String>,
    pub movie_access: Option<String>,
    pub plan_id: Option<u64>,
    pub plan_level: Option<i64>,
    pub imdb_rating: Option<String>,
    pub duration: Option<String>,
    pub release_date: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub trailer_url_type: Option<String>,
    pub trailer_url: Option<String>,
    pub blurhash: Option<String>,
    pub is_restricted: Option<i8>,
}

#[derive(Debug, FromRow)]
pub struct BannerRow {
    pub id: u64,
    pub banner_for: Option<String>,
    #[sqlx(rename = "type")]
    pub content_type: Option<String>,
    pub type_id: Option<u64>,
    pub type_name: Option<String>,
    pub type_name_bn: Option<String>,
    pub title: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub file_url: Option<String>,
    pub click_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct ContinueWatchRow {
    pub id: u64,
    pub entertainment_id: u64,
    pub entertainment_type: Option<String>,
    pub episode_id: Option<u64>,
    pub watched_time: Option<String>,
    pub total_watched_time: Option<String>,
    pub ent_name: Option<String>,
    pub ent_poster: Option<String>,
    pub ep_name: Option<String>,
    pub ep_poster: Option<String>,
    pub vid_name: Option<String>,
    pub vid_poster: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct VideoSummaryRow {
    pub id: u64,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub access: Option<String>,
    #[allow(dead_code)]
    pub plan_id: Option<u64>,
    pub imdb_rating: Option<String>,
    pub duration: Option<String>,
    pub release_date: Option<String>,
    pub poster_url: Option<String>,
    #[allow(dead_code)]
    pub poster_tv_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct ChannelSummaryRow {
    pub id: u64,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub access: Option<String>,
    #[allow(dead_code)]
    pub plan_id: Option<u64>,
    pub poster_url: Option<String>,
    #[allow(dead_code)]
    pub poster_tv_url: Option<String>,
    pub category_name: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct GenreRow {
    pub id: u64,
    pub name: Option<String>,
    pub slug: Option<String>,
    pub file_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct PersonalityRow {
    pub id: u64,
    pub name: Option<String>,
    #[sqlx(rename = "type")]
    pub talent_type: Option<String>,
    pub file_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct CustomAdRow {
    #[sqlx(rename = "type")]
    pub ad_type: Option<String>,
    pub media: Option<String>,
    pub redirect_url: Option<String>,
}

#[derive(Debug, FromRow)]
pub struct MobileSettingRow {
    pub slug: String,
    pub name: Option<String>,
    #[sqlx(rename = "type")]
    #[allow(dead_code)]
    pub setting_type: Option<String>,
    pub value: Option<String>,
}
