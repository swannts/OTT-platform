use laravel::prelude::*;

use super::{requests::GenreFilters, services};

pub(super) async fn index(
    Query(filters): Query<GenreFilters>,
) -> laravel::Result<Json<serde_json::Value>> {
    let data = services::list(&filters).await?;

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Genres list",
        "data": data,
    })))
}

#[cfg(test)]
mod tests {
    use super::super::{models::GenreRecord, resources::GenreResource};

    #[test]
    fn genre_resource_preserves_english_and_bangla_names_and_only_exposes_absolute_artwork() {
        let item = GenreResource::from(GenreRecord {
            id: "019a7c11-2d72-7a20-a65f-11aa22334455".into(),
            name: "Documentary".into(),
            name_bn: Some("প্রামাণ্যচিত্র".into()),
            file_url: Some("genres/documentary.jpg".into()),
            status: 1,
        });

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["name"], "Documentary");
        assert_eq!(json["title"], "Documentary");
        assert_eq!(json["name_en"], "Documentary");
        assert_eq!(json["name_bn"], "প্রামাণ্যচিত্র");
        assert!(json["poster_image"].is_null());
    }
}
