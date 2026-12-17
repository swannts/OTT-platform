use serde::Serialize;

use crate::http::assets::public_asset_url;

use super::models::GenreRecord;

/// Explicit public representation. Database-only columns are never serialized.
#[derive(Serialize)]
pub(super) struct GenreResource {
    id: String,
    name: String,
    title: String,
    name_bn: Option<String>,
    name_en: String,
    poster_image: Option<String>,
    status: i64,
}

impl From<GenreRecord> for GenreResource {
    fn from(record: GenreRecord) -> Self {
        let poster_image = public_asset_url(record.file_url, "genre", "image");

        Self {
            id: record.id,
            name: record.name.clone(),
            title: record.name.clone(),
            name_en: record.name,
            name_bn: record.name_bn,
            poster_image,
            status: record.status,
        }
    }
}
