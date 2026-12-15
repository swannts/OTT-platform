use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Value, json};

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct ContentDetailsQuery {
    pub id: Option<String>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
}

#[derive(db::FromRow)]
struct ContentRecord {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    content_type: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    content_rating: Option<String>,
    language: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    rating_legacy: Option<String>,
    imdb_rating: Option<String>,
    access: Option<String>,
    thumbnail_url: Option<String>,
    poster_url: Option<String>,
    poster_tv_url: Option<String>,
    blurhash: Option<String>,
    trailer_url_type: Option<String>,
    trailer_url: Option<String>,
    meta_title: Option<String>,
    meta_keywords: Option<String>,
    meta_description: Option<String>,
    canonical_url: Option<String>,
    seo_image: Option<String>,
    short_description: Option<String>,
}

#[derive(Serialize)]
struct PublicDetails {
    id: String,
    name: Option<String>,
    title: Option<String>,
    name_bn: Option<String>,
    name_en: Option<String>,
    #[serde(rename = "type")]
    content_type: Option<String>,
    description: String,
    description_bn: Option<String>,
    description_en: String,
    language: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    imdb_rating: Option<String>,
    access: Option<String>,
    poster_image: Option<String>,
    thumbnail_image: Option<String>,
    blurhash: Option<String>,
    genres: Vec<String>,
    content_rating: Option<String>,
    meta_title: String,
    meta_keywords: Vec<String>,
    meta_description: String,
    seo_image: Option<String>,
    canonical_url: Option<String>,
    subtitle_info: Vec<Value>,
}

pub async fn show(Query(query): Query<ContentDetailsQuery>) -> laravel::Result<Response> {
    let Some(id) = query.id.as_deref().map(str::trim).filter(|id| !id.is_empty()) else {
        return Ok(error_response(
            StatusCode::BAD_REQUEST,
            "The id query parameter is required.",
        ));
    };
    let Some(content_type) = query.content_type.as_deref().map(str::trim) else {
        return Ok(error_response(
            StatusCode::BAD_REQUEST,
            "The type query parameter is required.",
        ));
    };
    if !matches!(content_type, "movie" | "tvshow" | "episode" | "video") {
        return Ok(error_response(
            StatusCode::BAD_REQUEST,
            "The requested content type is not supported.",
        ));
    }

    let record = find_record(id, content_type).await?;
    let Some(record) = record else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Content not found."));
    };

    let genres = load_genres(&record.id).await?;
    let record_type = record.content_type.clone().unwrap_or_default();
    let (actors, directors, subtitle_info) = if matches!(record_type.as_str(), "movie" | "tvshow") {
        (
            load_cast(&record.id, "actor").await?,
            load_cast(&record.id, "director").await?,
            load_subtitles(&record.id).await?,
        )
    } else {
        (Vec::new(), Vec::new(), Vec::new())
    };
    let suggested_content = if matches!(record_type.as_str(), "movie" | "tvshow") {
        load_related_content(&record.id).await?
    } else {
        Vec::new()
    };
    let public_reviews = load_public_review_summary(&record.id).await?;
    let description = record.description.as_deref().map(ammonia::clean).unwrap_or_default();
    let description_en = record.description.as_deref().map(ammonia::clean).unwrap_or_default();
    let meta_title = record
        .meta_title
        .clone()
        .or_else(|| record.name.clone())
        .unwrap_or_default();
    let meta_description = record
        .meta_description
        .clone()
        .or_else(|| record.short_description.clone())
        .unwrap_or_else(|| description.clone());
    let seo_image = record.seo_image.clone().or_else(|| record.poster_url.clone());
    let details = PublicDetails {
        id: record.id.clone(),
        name: record.name.clone(),
        title: record.name.clone(),
        name_bn: record.name_bn.clone(),
        name_en: record.name.clone(),
        content_type: record.content_type.clone(),
        description,
        description_bn: record.description_bn.as_deref().map(ammonia::clean),
        description_en,
        language: record.language.clone(),
        duration: record.duration.clone(),
        release_date: record.release_date.clone(),
        imdb_rating: record.rating_legacy.clone().or(record.imdb_rating.clone()),
        access: record.access.clone(),
        poster_image: public_asset_url(record.poster_url.clone(), &record_type, "image"),
        thumbnail_image: public_asset_url(record.thumbnail_url.clone(), &record_type, "image"),
        blurhash: record.blurhash.clone(),
        genres: genres.clone(),
        content_rating: record.content_rating.clone(),
        meta_title: meta_title.clone(),
        meta_keywords: record
            .meta_keywords
            .as_deref()
            .map(parse_keywords)
            .unwrap_or_else(|| genres.clone()),
        meta_description: meta_description.clone(),
        seo_image: public_asset_url(seo_image.clone(), &record_type, "image"),
        canonical_url: record.canonical_url.clone(),
        subtitle_info: subtitle_info.clone(),
    };

    let seo = json!({
        "meta_title": meta_title,
        "meta_keywords": record.meta_keywords.as_deref().map(parse_keywords).unwrap_or(genres),
        "meta_description": meta_description,
        "seo_image": public_asset_url(seo_image.clone(), &record_type, "image"),
        "canonical_url": record.canonical_url,
    });
    Ok(Json(json!({
        "status": true,
        "id": record.id,
        "details": details,
        "seo": seo,
        "trailer_data": {
            "id": record.id,
            "url_type": record.trailer_url_type,
            "url": record.trailer_url,
            "poster_image": public_asset_url(if record_type == "tvshow" { record.poster_tv_url } else { record.poster_url }, &record_type, "image"),
        },
        "actors": actors,
        "directors": directors,
        "suggested_content": suggested_content,
        "video_qualities": [],
        "download_data": { "download_enable": 0, "download_quality": [] },
        "subtitle_info": subtitle_info,
        "review": public_reviews,
    }))
    .into_response())
}

async fn load_cast(content_id: &str, person_type: &str) -> laravel::Result<Vec<Value>> {
    #[derive(db::FromRow)]
    struct CastRecord {
        id: String,
        name: Option<String>,
        file_url: Option<String>,
    }
    let records: Vec<CastRecord> = db::table("entertainment_talent_mapping as etm")
        .join("cast_crew as cc", col("cc.id").eq(col("etm.talent_id")))
        .select(["cc.id", "cc.name", "cc.file_url"])
        .filter(col("etm.entertainment_id").eq(content_id))
        .filter(col("etm.deleted_at").is_null())
        .filter(col("cc.type").eq(person_type))
        .filter(col("cc.deleted_at").is_null())
        .limit(5)
        .get()
        .await?;
    Ok(records
        .into_iter()
        .map(|person| {
            json!({
                "id": person.id,
                "type": person_type,
                "name": person.name,
                "profile_image": public_asset_url(person.file_url, "castcrew", "image"),
            })
        })
        .collect())
}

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

async fn load_related_content(content_id: &str) -> laravel::Result<Vec<Value>> {
    #[derive(db::FromRow)]
    struct RelatedRecord {
        id: String,
        name: Option<String>,
        name_bn: Option<String>,
        content_type: Option<String>,
        access: Option<String>,
        plan_id: Option<i64>,
        poster_url: Option<String>,
        poster_tv_url: Option<String>,
        is_restricted: Option<i64>,
    }
    let genres = db::table("entertainment_gener_mapping")
        .select(["genre_id"])
        .filter(col("entertainment_id").eq(content_id))
        .filter(col("deleted_at").is_null());
    let today = laravel::now().format("%Y-%m-%d").to_string();
    let records: Vec<RelatedRecord> = db::table("entertainments")
        .select([
            "id",
            "name",
            "name_bn",
            "type as content_type",
            "movie_access as access",
            "plan_id",
            "poster_url",
            "poster_tv_url",
            "is_restricted",
        ])
        .filter(col("id").ne(content_id))
        .filter(col("type").is_in(["movie", "tvshow"]))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("release_date").le(&today) | col("release_date").is_null())
        .filter(db::exists(
            db::table("entertainment_gener_mapping as related_genres")
                .filter(col("related_genres.entertainment_id").eq(col("entertainments.id")))
                .filter(col("related_genres.genre_id").is_in(genres))
                .filter(col("related_genres.deleted_at").is_null()),
        ))
        .order_by(col("id").desc())
        .limit(10)
        .get()
        .await?;
    Ok(records
        .into_iter()
        .map(|item| {
            json!({
                "id": item.id,
                "poster_image": public_asset_url(item.poster_url, item.content_type.as_deref().unwrap_or("movie"), "image"),
                "poster_tv_image": public_asset_url(item.poster_tv_url, item.content_type.as_deref().unwrap_or("movie"), "image"),
                "details": {
                    "name": item.name,
                    "name_bn": item.name_bn,
                    "type": item.content_type,
                    "access": item.access,
                    "has_content_access": 0,
                    "required_plan_level": item.plan_id.unwrap_or_default(),
                    "is_restricted": item.is_restricted.unwrap_or_default(),
                }
            })
        })
        .collect())
}

async fn load_public_review_summary(content_id: &str) -> laravel::Result<Value> {
    #[derive(db::FromRow)]
    struct PublicReview {
        id: i64,
        rating: i64,
        review: Option<String>,
        username: Option<String>,
        first_name: Option<String>,
        last_name: Option<String>,
        file_url: Option<String>,
        updated_at: Option<String>,
    }
    let total_reviews = db::table("reviews")
        .filter(col("entertainment_id").eq(content_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    let reviews: Vec<PublicReview> = db::table("reviews")
        .left_join("users", col("users.id").eq(col("reviews.user_id")))
        .select([
            "reviews.id",
            "reviews.rating",
            "reviews.review",
            "users.username",
            "users.first_name",
            "users.last_name",
            "users.file_url",
            "reviews.updated_at",
        ])
        .filter(col("reviews.entertainment_id").eq(content_id))
        .filter(col("reviews.deleted_at").is_null())
        .order_by(col("reviews.updated_at").desc())
        .order_by(col("reviews.id").desc())
        .limit(3)
        .get()
        .await?;
    let other_reviews: Vec<Value> = reviews
        .into_iter()
        .map(|item| {
            let full_name = [item.first_name, item.last_name]
                .into_iter()
                .flatten()
                .map(|part| part.trim().to_owned())
                .filter(|part| !part.is_empty())
                .collect::<Vec<_>>()
                .join(" ");
            let username = if !full_name.is_empty() {
                full_name
            } else {
                item.username.unwrap_or_default()
            };
            json!({
                "id": item.id,
                "rating": item.rating,
                "review": item.review,
                "username": username,
                "profile_image": public_asset_url(item.file_url, "users", "image"),
                "updated_at": item.updated_at,
            })
        })
        .collect();
    Ok(json!({ "total_reviews": total_reviews, "my_review": null, "other_reviews": other_reviews }))
}

async fn find_record(id: &str, content_type: &str) -> laravel::Result<Option<ContentRecord>> {
    let record = match content_type {
        "movie" | "tvshow" => {
            db::table("entertainments")
                .select([
                    "id",
                    "name",
                    "name_bn",
                    "type as content_type",
                    "description",
                    "description_bn",
                    "content_rating",
                    "language",
                    "duration",
                    "release_date",
                    "IMDb_rating as rating_legacy",
                    "imdb_rating",
                    "movie_access as access",
                    "thumbnail_url",
                    "poster_url",
                    "poster_tv_url",
                    "blurhash",
                    "trailer_url_type",
                    "trailer_url",
                    "meta_title",
                    "meta_keywords",
                    "meta_description",
                    "canonical_url",
                    "seo_image",
                    "short_description",
                ])
                .filter(col("id").eq(id))
                .filter(col("type").eq(content_type))
                .filter(col("status").eq(1))
                .filter(col("deleted_at").is_null())
                .first::<ContentRecord>()
                .await?
        }
        "video" => {
            db::table("videos")
                .select([
                    "id",
                    "name",
                    "name_bn",
                    "'video' as content_type",
                    "description",
                    "description_bn",
                    "content_rating",
                    "NULL as language",
                    "duration",
                    "release_date",
                    "IMDb_rating as rating_legacy",
                    "NULL as imdb_rating",
                    "access",
                    "thumbnail_url",
                    "poster_url",
                    "poster_tv_url",
                    "blurhash",
                    "trailer_url_type",
                    "trailer_url",
                    "meta_title",
                    "meta_keywords",
                    "meta_description",
                    "canonical_url",
                    "seo_image",
                    "short_desc as short_description",
                ])
                .filter(col("id").eq(id))
                .filter(col("status").eq(1))
                .filter(col("deleted_at").is_null())
                .first::<ContentRecord>()
                .await?
        }
        "episode" => {
            db::table("episodes")
                .select([
                    "id",
                    "name",
                    "name_bn",
                    "'episode' as content_type",
                    "description",
                    "description_bn",
                    "content_rating",
                    "NULL as language",
                    "duration",
                    "release_date",
                    "IMDb_rating as rating_legacy",
                    "NULL as imdb_rating",
                    "access",
                    "NULL as thumbnail_url",
                    "poster_url",
                    "poster_tv_url",
                    "blurhash",
                    "trailer_url_type",
                    "trailer_url",
                    "meta_title",
                    "meta_keywords",
                    "meta_description",
                    "canonical_url",
                    "seo_image",
                    "short_desc as short_description",
                ])
                .filter(col("id").eq(id))
                .filter(col("status").eq(1))
                .filter(col("deleted_at").is_null())
                .first::<ContentRecord>()
                .await?
        }
        _ => None,
    };
    Ok(record)
}

async fn load_genres(content_id: &str) -> laravel::Result<Vec<String>> {
    #[derive(db::FromRow)]
    struct GenreName {
        name: Option<String>,
    }

    let records = db::table("entertainment_gener_mapping as egm")
        .join("genres as g", col("g.id").eq(col("egm.genre_id")))
        .select(["g.name"])
        .filter(col("egm.entertainment_id").eq(content_id))
        .filter(col("egm.deleted_at").is_null())
        .filter(col("g.status").eq(1))
        .filter(col("g.deleted_at").is_null())
        .order_by(col("g.id"))
        .get::<GenreName>()
        .await?;
    Ok(records.into_iter().filter_map(|row| row.name).collect())
}

fn parse_keywords(value: &str) -> Vec<String> {
    value
        .split(',')
        .map(str::trim)
        .filter(|keyword| !keyword.is_empty())
        .map(str::to_owned)
        .collect()
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "status": false, "message": message }))).into_response()
}

#[cfg(test)]
mod tests {
    use super::parse_keywords;

    #[test]
    fn seo_keywords_are_trimmed_and_empty_values_removed() {
        assert_eq!(
            parse_keywords(" Islamic, Family , , History "),
            vec!["Islamic", "Family", "History"]
        );
    }
}
