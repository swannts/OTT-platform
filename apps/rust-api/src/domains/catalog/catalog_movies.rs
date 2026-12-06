//! Query core for Laravel's `/api/v3/movie-list`.
//!
//! This module deliberately has no router. The Laravel response includes
//! session/profile and entitlement decisions that cannot be inferred from a
//! public query string or the current Rust `AppState` database pool.

use sqlx::{types::chrono::NaiveDate, FromRow, MySql, MySqlPool, QueryBuilder};

#[derive(Debug, Default)]
pub struct MovieListFilters {
    pub page: u64,
    pub per_page: u64,
    pub search: Option<String>,
    pub genre_id: Option<String>,
    pub actor_id: Option<String>,
    pub language: Option<String>,
    pub is_restricted: Option<bool>,
    /// Derived from the authenticated profile session, never a client claim.
    pub child_profile: bool,
    /// Values must come from Laravel's module settings, not the request.
    pub movie_module_enabled: bool,
    pub tvshow_module_enabled: bool,
}

#[derive(Debug, FromRow)]
pub struct MovieCandidate {
    pub id: String,
    pub name: Option<String>,
    pub name_bn: Option<String>,
    pub slug: Option<String>,
    pub description: Option<String>,
    pub description_bn: Option<String>,
    pub content_type: Option<String>,
    pub trailer_url_type: Option<String>,
    pub trailer_url: Option<String>,
    pub movie_access: Option<String>,
    pub imdb_rating: Option<String>,
    pub plan_id: Option<String>,
    pub language: Option<String>,
    pub duration: Option<String>,
    pub release_date: Option<NaiveDate>,
    pub poster_url: Option<String>,
    pub poster_tv_url: Option<String>,
    pub bunny_video_url: Option<String>,
    pub blurhash: Option<String>,
    pub is_restricted: i8,
}

#[derive(Debug)]
pub struct MovieCandidatesPage {
    pub rows: Vec<MovieCandidate>,
    pub has_more: bool,
}

/// Reproduces Laravel's released/active/soft-delete constraints and optional
/// search, genre, talent, language and restriction filters. The caller must
/// supply trusted profile and module state before this is used for a response.
pub async fn query_movie_candidates(
    pool: &MySqlPool,
    filters: &MovieListFilters,
) -> Result<MovieCandidatesPage, sqlx::Error> {
    let per_page = if filters.per_page == 0 {
        10
    } else {
        filters.per_page
    };
    let page = if filters.page == 0 { 1 } else { filters.page };
    let offset = page.saturating_sub(1).saturating_mul(per_page);

    let mut query = QueryBuilder::<MySql>::new(
        "SELECT CAST(e.id AS CHAR) AS id, e.name, e.name_bn, e.slug, e.description, \
         e.description_bn, e.type AS content_type, e.trailer_url_type, e.trailer_url, \
         e.movie_access, e.imdb_rating, CAST(e.plan_id AS CHAR) AS plan_id, e.language, \
         e.duration, e.release_date, e.poster_url, e.poster_tv_url, e.bunny_video_url, \
         e.blurhash, e.is_restricted FROM entertainments e \
         WHERE e.deleted_at IS NULL AND e.status = 1 \
         AND (e.release_date IS NULL OR e.release_date <= CURRENT_DATE())",
    );

    let filled = |value: &Option<String>| value.as_ref().is_some_and(|value| !value.is_empty());
    if !filled(&filters.language) && !filled(&filters.genre_id) && !filled(&filters.actor_id) {
        query.push(" AND e.type = 'movie'");
    }
    if let Some(restricted) = filters.is_restricted {
        query.push(" AND e.is_restricted = ").push_bind(restricted);
    }
    if filters.child_profile {
        query.push(" AND e.is_restricted = 0");
    }
    if let Some(search) = filters.search.as_deref().filter(|value| !value.is_empty()) {
        query
            .push(" AND e.name LIKE ")
            .push_bind(format!("%{search}%"));
    }
    if let Some(genre_id) = filters
        .genre_id
        .as_deref()
        .filter(|value| !value.is_empty())
    {
        query.push(" AND e.id IN (SELECT entertainment_id FROM entertainment_gener_mapping WHERE genre_id = ")
            .push_bind(genre_id).push(")");
    }
    if let Some(actor_id) = filters
        .actor_id
        .as_deref()
        .filter(|value| !value.is_empty())
    {
        query.push(" AND e.id IN (SELECT entertainment_id FROM entertainment_talent_mapping WHERE talent_id = ")
            .push_bind(actor_id).push(")");
        match (filters.movie_module_enabled, filters.tvshow_module_enabled) {
            (true, true) => query.push(" AND e.type IN ('movie', 'tvshow')"),
            (true, false) => query.push(" AND e.type = 'movie'"),
            (false, true) => query.push(" AND e.type = 'tvshow'"),
            (false, false) => &mut query,
        };
    }
    if let Some(language) = filters
        .language
        .as_deref()
        .filter(|value| !value.is_empty())
    {
        query.push(" AND e.language = ").push_bind(language);
    }
    query
        .push(" ORDER BY e.id DESC LIMIT ")
        .push_bind(per_page.saturating_add(1));
    query.push(" OFFSET ").push_bind(offset);

    let mut rows: Vec<MovieCandidate> = query.build_query_as().fetch_all(pool).await?;
    let has_more = rows.len() as u64 > per_page;
    rows.truncate(per_page as usize);
    Ok(MovieCandidatesPage { rows, has_more })
}
