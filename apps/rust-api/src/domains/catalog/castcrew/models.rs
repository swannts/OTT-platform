use serde::{Deserialize, Serialize};
use sqlx::FromRow;

#[derive(Default, Deserialize)]
pub struct CastCrewQuery {
    pub per_page: Option<i64>,
    pub page: Option<i64>,
    pub search: Option<String>,
    pub r#type: Option<String>,
    pub entertainment_id: Option<String>,
    pub is_ajax: Option<String>,
}

#[derive(FromRow)]
pub struct CastCrewRow {
    pub id: String,
    pub name: Option<String>,
    pub r#type: Option<String>,
    pub bio: Option<String>,
    pub place_of_birth: Option<String>,
    pub dob: Option<String>,
    pub designation: Option<String>,
    pub file_url: Option<String>,
}

#[derive(Serialize)]
pub struct CastCrewItem {
    pub id: String,
    pub name: Option<String>,
    pub r#type: Option<String>,
    pub bio: Option<String>,
    pub place_of_birth: Option<String>,
    pub dob: Option<String>,
    pub designation: Option<String>,
    pub profile_image: String,
}
