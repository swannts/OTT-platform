use crate::http::assets::public_asset_url;
use laravel::db::{self, col};
use serde_json::{Value, json};

pub(crate) async fn load_subtitles(content_id: &str) -> laravel::Result<Vec<Value>> {
    #[derive(db::FromRow)]
    struct SubtitleRecord {
        id: i64,
        language: Option<String>,
        subtitle_file: Option<String>,
        is_default: i64,
    }
    let records: Vec<SubtitleRecord> = db::table("subtitles")
        .select(["id", "language", "subtitle_file", "is_default"])
        .filter(col("entertainment_id").eq(content_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("is_default").desc())
        .order_by(col("id").asc())
        .get()
        .await?;
    Ok(records
        .into_iter()
        .map(|subtitle| {
            json!({
                    "id": subtitle.id,
                    "language": subtitle.language,
                    "is_default": subtitle.is_default,
            "subtitle_file": public_asset_url(subtitle.subtitle_file, "subtitles", "subtitle"),
                })
        })
        .collect())
}
