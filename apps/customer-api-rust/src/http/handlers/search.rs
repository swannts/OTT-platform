use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct SearchFilters {
    pub search: Option<String>,
    pub genre_id: Option<String>,
    pub access: Option<String>,
    pub language: Option<String>,
    pub search_type: Option<String>,
    #[default = 10]
    pub per_page: u32,
}

#[derive(db::FromRow)]
struct EntertainmentSearchRow {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    content_type: Option<String>,
    movie_access: Option<String>,
    language: Option<String>,
    imdb_rating: Option<String>,
    duration: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    poster_url: Option<String>,
    thumbnail_url: Option<String>,
    is_restricted: Option<i64>,
}

#[derive(db::FromRow)]
struct VideoSearchRow {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    access: Option<String>,
    duration: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    poster_url: Option<String>,
    is_restricted: Option<i64>,
}

#[derive(db::FromRow)]
struct EpisodeSearchRow {
    id: String,
    entertainment_id: String,
    season_id: Option<String>,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    access: Option<String>,
    duration: Option<String>,
    release_date: Option<laravel::time::civil::Date>,
    poster_url: Option<String>,
    is_restricted: Option<i64>,
}

#[derive(db::FromRow)]
struct SeasonSearchRow {
    id: String,
    entertainment_id: String,
    name: Option<String>,
    access: Option<String>,
    poster_url: Option<String>,
}

#[derive(db::FromRow)]
struct PersonSearchRow {
    id: String,
    name: Option<String>,
    file_url: Option<String>,
}

#[derive(db::FromRow)]
struct ChannelSearchRow {
    id: String,
    name: Option<String>,
    name_bn: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    access: Option<String>,
    poster_url: Option<String>,
}

#[derive(Serialize)]
struct SearchResultItem {
    id: String,
    name: Option<String>,
    title: Option<String>,
    name_bn: Option<String>,
    name_en: Option<String>,
    slug: Option<String>,
    description: Option<String>,
    description_bn: Option<String>,
    #[serde(rename = "type")]
    kind: String,
    access: Option<String>,
    language: Option<String>,
    imdb_rating: Option<String>,
    duration: Option<String>,
    release_date: Option<String>,
    poster_image: Option<String>,
    thumbnail_image: Option<String>,
    is_restricted: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    entertainment_id: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    season_id: Option<String>,
}

pub async fn index(Query(filters): Query<SearchFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let search = filters
        .search
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty());
    let genre_id = filters
        .genre_id
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty());
    let access = filters
        .access
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty());
    let language = filters
        .language
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty());

    if search.is_none() && genre_id.is_none() && access.is_none() && language.is_none() {
        return Ok(Json(empty_search_envelope()));
    }

    let per_page = u64::from(filters.per_page.clamp(1, 50));
    let today = laravel::now().format("%Y-%m-%d").to_string();
    let requested_types = parse_search_types(filters.search_type.as_deref());
    let pattern = search.map(|term| format!("%{term}%"));

    let movie_list = if should_include(&requested_types, "movie") {
        search_entertainments("movie", pattern.as_deref(), access, language, &today, per_page).await?
    } else {
        Vec::new()
    };

    let tvshow_list = if should_include(&requested_types, "tvshow") {
        search_entertainments("tvshow", pattern.as_deref(), access, language, &today, per_page).await?
    } else {
        Vec::new()
    };

    let video_list = if should_include(&requested_types, "video") {
        search_videos(pattern.as_deref(), access, &today, per_page).await?
    } else {
        Vec::new()
    };

    let episode_list = if should_include(&requested_types, "episode") {
        search_episodes(pattern.as_deref(), access, &today, per_page).await?
    } else {
        Vec::new()
    };

    let season_list = if should_include(&requested_types, "season") {
        search_seasons(pattern.as_deref(), access, language, per_page).await?
    } else {
        Vec::new()
    };

    let channel_list = if should_include(&requested_types, "channel") || should_include(&requested_types, "livetv") {
        search_channels(pattern.as_deref(), access, per_page).await?
    } else {
        Vec::new()
    };
    let actors_list = if should_include(&requested_types, "actor") {
        search_people("actor", search, per_page).await?
    } else {
        Vec::new()
    };
    let directors_list = if should_include(&requested_types, "director") {
        search_people("director", search, per_page).await?
    } else {
        Vec::new()
    };

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Search list",
        "data": serde_json::Value::Null,
        "movieList": movie_list,
        "tvshowList": tvshow_list,
        "videoList": video_list,
        "seasonList": season_list,
        "episodeList": episode_list,
        "channelList": channel_list,
        "actors_list": actors_list,
        "directors_list": directors_list,
    })))
}

async fn search_people(kind: &str, search: Option<&str>, limit: u64) -> laravel::Result<Vec<serde_json::Value>> {
    let mut query = db::table("cast_crew")
        .select(["id", "name", "file_url"])
        .filter(col("type").eq(kind))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());
    if let Some(search) = search {
        query = query.filter(col("name").like(format!("%{search}%")));
    }
    let records: Vec<PersonSearchRow> = query.order_by(col("updated_at").desc()).limit(limit).get().await?;
    Ok(records
        .into_iter()
        .map(|person| {
            serde_json::json!({
                "id": person.id,
                "name": person.name,
                "role": kind,
                "profile_image": public_asset_url(person.file_url, "castcrew", "image"),
            })
        })
        .collect())
}

async fn search_seasons(
    pattern: Option<&str>,
    access: Option<&str>,
    language: Option<&str>,
    limit: u64,
) -> laravel::Result<Vec<SearchResultItem>> {
    let mut query = db::table("seasons")
        .join(
            "entertainments",
            col("entertainments.id").eq(col("seasons.entertainment_id")),
        )
        .select([
            "seasons.id",
            "seasons.entertainment_id",
            "seasons.name",
            "seasons.access",
            "seasons.poster_url",
        ])
        .filter(col("seasons.status").eq(1))
        .filter(col("seasons.deleted_at").is_null())
        .filter(col("entertainments.status").eq(1))
        .filter(col("entertainments.type").eq("tvshow"))
        .filter(col("entertainments.deleted_at").is_null());
    if let Some(pattern) = pattern {
        query = query.filter(col("seasons.name").like(pattern));
    }
    if let Some(access) = access {
        query = query.filter(col("seasons.access").eq(access));
    }
    if let Some(language) = language {
        query = query.filter(col("entertainments.language").eq(language));
    }
    let records: Vec<SeasonSearchRow> = query.order_by(col("seasons.id").desc()).limit(limit).get().await?;
    Ok(records
        .into_iter()
        .map(|row| SearchResultItem {
            id: row.id,
            name: row.name.clone(),
            title: row.name.clone(),
            name_en: row.name.clone(),
            name_bn: None,
            slug: None,
            description: None,
            description_bn: None,
            kind: "season".to_owned(),
            access: row.access,
            language: None,
            imdb_rating: None,
            duration: None,
            release_date: None,
            poster_image: public_asset_url(row.poster_url, "tvshow/season", "image"),
            thumbnail_image: None,
            is_restricted: false,
            entertainment_id: Some(row.entertainment_id),
            season_id: None,
        })
        .collect())
}

async fn search_entertainments(
    kind: &str,
    pattern: Option<&str>,
    access: Option<&str>,
    language: Option<&str>,
    today: &str,
    limit: u64,
) -> laravel::Result<Vec<SearchResultItem>> {
    let mut query = db::table("entertainments")
        .select([
            "id",
            "name",
            "name_bn",
            "slug",
            "description",
            "description_bn",
            "type as content_type",
            "movie_access",
            "language",
            "IMDb_rating as imdb_rating",
            "duration",
            "release_date",
            "poster_url",
            "thumbnail_url",
            "is_restricted",
        ])
        .filter(col("type").eq(kind))
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("release_date").le(today) | col("release_date").is_null());

    if let Some(pattern) = pattern {
        query = query.filter(
            col("name").like(pattern)
                | col("name_bn").like(pattern)
                | col("description").like(pattern)
                | col("description_bn").like(pattern),
        );
    }

    if let Some(access) = access {
        query = query.filter(col("movie_access").eq(access));
    }

    if let Some(language) = language {
        query = query.filter(col("language").eq(language));
    }

    let rows: Vec<EntertainmentSearchRow> = query.order_by(col("id").desc()).limit(limit).get().await?;
    Ok(rows
        .into_iter()
        .map(|row| SearchResultItem {
            id: row.id,
            title: row.name.clone(),
            name_en: row.name.clone(),
            name: row.name,
            name_bn: row.name_bn,
            slug: row.slug,
            description: row.description,
            description_bn: row.description_bn,
            kind: row.content_type.unwrap_or_else(|| kind.to_owned()),
            access: row.movie_access,
            language: row.language,
            imdb_rating: row.imdb_rating,
            duration: row.duration,
            release_date: row.release_date.map(|date| date.to_string()),
            poster_image: public_asset_url(row.poster_url, kind, "image"),
            thumbnail_image: public_asset_url(row.thumbnail_url, kind, "image"),
            is_restricted: row.is_restricted.unwrap_or(0) != 0,
            entertainment_id: None,
            season_id: None,
        })
        .collect())
}

async fn search_videos(
    pattern: Option<&str>,
    access: Option<&str>,
    today: &str,
    limit: u64,
) -> laravel::Result<Vec<SearchResultItem>> {
    let mut query = db::table("videos")
        .select([
            "id",
            "name",
            "name_bn",
            "slug",
            "description",
            "description_bn",
            "access",
            "duration",
            "release_date",
            "poster_url",
            "is_restricted",
        ])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("release_date").le(today) | col("release_date").is_null());

    if let Some(pattern) = pattern {
        query = query.filter(
            col("name").like(pattern)
                | col("name_bn").like(pattern)
                | col("description").like(pattern)
                | col("description_bn").like(pattern),
        );
    }

    if let Some(access) = access {
        query = query.filter(col("access").eq(access));
    }

    let rows: Vec<VideoSearchRow> = query.order_by(col("id").desc()).limit(limit).get().await?;
    Ok(rows
        .into_iter()
        .map(|row| SearchResultItem {
            id: row.id,
            title: row.name.clone(),
            name_en: row.name.clone(),
            name: row.name,
            name_bn: row.name_bn,
            slug: row.slug,
            description: row.description,
            description_bn: row.description_bn,
            kind: "video".into(),
            access: row.access,
            language: None,
            imdb_rating: None,
            duration: row.duration,
            release_date: row.release_date.map(|date| date.to_string()),
            poster_image: public_asset_url(row.poster_url, "video", "image"),
            thumbnail_image: None,
            is_restricted: row.is_restricted.unwrap_or(0) != 0,
            entertainment_id: None,
            season_id: None,
        })
        .collect())
}

async fn search_episodes(
    pattern: Option<&str>,
    access: Option<&str>,
    today: &str,
    limit: u64,
) -> laravel::Result<Vec<SearchResultItem>> {
    let mut query = db::table("episodes")
        .select([
            "id",
            "entertainment_id",
            "season_id",
            "name",
            "name_bn",
            "slug",
            "description",
            "description_bn",
            "access",
            "duration",
            "release_date",
            "poster_url",
            "is_restricted",
        ])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .filter(col("release_date").le(today) | col("release_date").is_null());

    if let Some(pattern) = pattern {
        query = query.filter(
            col("name").like(pattern)
                | col("name_bn").like(pattern)
                | col("description").like(pattern)
                | col("description_bn").like(pattern),
        );
    }

    if let Some(access) = access {
        query = query.filter(col("access").eq(access));
    }

    let rows: Vec<EpisodeSearchRow> = query.order_by(col("id").desc()).limit(limit).get().await?;
    Ok(rows
        .into_iter()
        .map(|row| SearchResultItem {
            id: row.id,
            title: row.name.clone(),
            name_en: row.name.clone(),
            name: row.name,
            name_bn: row.name_bn,
            slug: row.slug,
            description: row.description,
            description_bn: row.description_bn,
            kind: "episode".into(),
            access: row.access,
            language: None,
            imdb_rating: None,
            duration: row.duration,
            release_date: row.release_date.map(|date| date.to_string()),
            poster_image: public_asset_url(row.poster_url, "episode", "image"),
            thumbnail_image: None,
            is_restricted: row.is_restricted.unwrap_or(0) != 0,
            entertainment_id: Some(row.entertainment_id),
            season_id: row.season_id,
        })
        .collect())
}

async fn search_channels(
    pattern: Option<&str>,
    access: Option<&str>,
    limit: u64,
) -> laravel::Result<Vec<SearchResultItem>> {
    let mut query = db::table("live_tv_channel")
        .select([
            "id",
            "name",
            "name_bn",
            "slug",
            "description",
            "description_bn",
            "access",
            "poster_url",
        ])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null());

    if let Some(pattern) = pattern {
        query = query.filter(
            col("name").like(pattern)
                | col("name_bn").like(pattern)
                | col("description").like(pattern)
                | col("description_bn").like(pattern),
        );
    }

    if let Some(access) = access {
        query = query.filter(col("access").eq(access));
    }

    let rows: Vec<ChannelSearchRow> = query.order_by(col("id").desc()).limit(limit).get().await?;
    Ok(rows
        .into_iter()
        .map(|row| SearchResultItem {
            id: row.id,
            title: row.name.clone(),
            name_en: row.name.clone(),
            name: row.name,
            name_bn: row.name_bn,
            slug: row.slug,
            description: row.description,
            description_bn: row.description_bn,
            kind: "livetv".into(),
            access: row.access,
            language: None,
            imdb_rating: None,
            duration: None,
            release_date: None,
            poster_image: public_asset_url(row.poster_url, "livetv", "image"),
            thumbnail_image: None,
            is_restricted: false,
            entertainment_id: None,
            season_id: None,
        })
        .collect())
}

fn empty_search_envelope() -> serde_json::Value {
    serde_json::json!({
        "status": true,
        "message": "Search list",
        "data": serde_json::Value::Null,
        "movieList": [],
        "tvshowList": [],
        "videoList": [],
        "seasonList": [],
        "episodeList": [],
        "channelList": [],
        "actors_list": [],
        "directors_list": [],
    })
}

fn parse_search_types(raw: Option<&str>) -> Vec<String> {
    raw.map(|value| {
        value
            .split(',')
            .map(|part| part.trim().to_ascii_lowercase())
            .filter(|part| !part.is_empty())
            .collect()
    })
    .unwrap_or_default()
}

fn should_include(requested: &[String], kind: &str) -> bool {
    requested.is_empty() || requested.iter().any(|item| item == kind)
}

#[cfg(test)]
mod tests {
    use super::{empty_search_envelope, parse_search_types, should_include};

    #[test]
    fn empty_search_envelope_preserves_php_v3_keys() {
        let envelope = empty_search_envelope();
        assert_eq!(envelope["status"], true);
        assert!(envelope["data"].is_null());
        assert_eq!(envelope["movieList"], serde_json::json!([]));
        assert_eq!(envelope["tvshowList"], serde_json::json!([]));
        assert_eq!(envelope["videoList"], serde_json::json!([]));
        assert_eq!(envelope["seasonList"], serde_json::json!([]));
        assert_eq!(envelope["episodeList"], serde_json::json!([]));
        assert_eq!(envelope["channelList"], serde_json::json!([]));
        assert_eq!(envelope["actors_list"], serde_json::json!([]));
        assert_eq!(envelope["directors_list"], serde_json::json!([]));
    }

    #[test]
    fn search_type_filtering_supports_empty_default_and_comma_list() {
        let all = parse_search_types(None);
        assert!(should_include(&all, "movie"));
        assert!(should_include(&all, "video"));

        let subset = parse_search_types(Some("movie, tvshow"));
        assert!(should_include(&subset, "movie"));
        assert!(should_include(&subset, "tvshow"));
        assert!(!should_include(&subset, "video"));
        assert!(should_include(
            &parse_search_types(Some("season,actor,director")),
            "season"
        ));
    }
}
