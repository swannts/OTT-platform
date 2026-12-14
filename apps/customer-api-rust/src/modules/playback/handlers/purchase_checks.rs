use laravel::db::{self, col};
use laravel::prelude::*;
use serde_json::json;

use crate::modules::authentication::resolve_authenticated_customer;

#[laravel::query]
pub struct PurchaseCheckQuery {
    pub movie_id: Option<String>,
    pub episode_id: Option<String>,
}

#[derive(db::FromRow)]
struct MovieAccess {
    movie_access: Option<String>,
}

#[derive(db::FromRow)]
struct EpisodeAccess {
    access: Option<String>,
}

pub async fn check_movie(Query(query): Query<PurchaseCheckQuery>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(Json(json!({
            "status": false,
            "message": "User not authenticated",
            "is_purchased": false
        }))
        .into_response());
    };
    let Some(movie_id) = valid_id(query.movie_id.as_deref()) else {
        return Ok(Json(json!({
            "status": false,
            "message": "Movie not found",
            "is_purchased": false
        }))
        .into_response());
    };

    let movie: Option<MovieAccess> = db::table("entertainments")
        .select(["movie_access"])
        .filter(col("id").eq(movie_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(movie) = movie else {
        return Ok(Json(json!({
            "status": false,
            "message": "Movie not found",
            "is_purchased": false
        }))
        .into_response());
    };

    let is_pay_per_view = movie.movie_access.as_deref() == Some("pay-per-view");
    if !is_pay_per_view {
        return Ok(Json(json!({
            "status": true,
            "message": "Movie is not pay-per-view",
            "is_purchased": true
        }))
        .into_response());
    }

    let purchased =
        crate::modules::playback::handlers::playback_sessions::has_available_ppv_rental(user_id, movie_id, "movie").await?;
    Ok(Json(json!({
        "status": true,
        "message": if purchased { "Movie is purchased" } else { "Movie is not purchased" },
        "is_purchased": purchased,
        "is_pay_per_view": true,
        "movie_id": movie_id
    }))
    .into_response())
}

pub async fn check_episode(Query(query): Query<PurchaseCheckQuery>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(Json(json!({
            "status": false,
            "message": "User not authenticated",
            "is_purchased": false
        }))
        .into_response());
    };
    let Some(episode_id) = valid_id(query.episode_id.as_deref()) else {
        return Ok(Json(json!({
            "status": false,
            "message": "Episode not found",
            "is_purchased": false
        }))
        .into_response());
    };

    let episode: Option<EpisodeAccess> = db::table("episodes")
        .select(["access"])
        .filter(col("id").eq(episode_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(episode) = episode else {
        return Ok(Json(json!({
            "status": false,
            "message": "Episode not found",
            "is_purchased": false
        }))
        .into_response());
    };

    let is_pay_per_view = episode.access.as_deref() == Some("pay-per-view");
    if !is_pay_per_view {
        return Ok(Json(json!({
            "status": true,
            "message": "Episode is not pay-per-view",
            "is_purchased": true
        }))
        .into_response());
    }

    let purchased =
        crate::modules::playback::handlers::playback_sessions::has_available_ppv_rental(user_id, episode_id, "episode").await?;
    Ok(Json(json!({
        "status": true,
        "message": if purchased { "Episode is purchased" } else { "Episode is not purchased" },
        "is_purchased": purchased,
        "is_pay_per_view": true,
        "episode_id": episode_id
    }))
    .into_response())
}

fn valid_id(id: Option<&str>) -> Option<&str> {
    id.map(str::trim)
        .filter(|id| !id.is_empty() && id.len() <= 64 && !id.chars().any(char::is_control))
}

#[cfg(test)]
mod tests {
    use super::valid_id;

    #[test]
    fn purchase_check_identifiers_are_trimmed_and_bounded() {
        assert_eq!(valid_id(Some("  42 ")), Some("42"));
        assert_eq!(
            valid_id(Some("019a7c11-2d72-7a20-a65f-11aa22334455")),
            Some("019a7c11-2d72-7a20-a65f-11aa22334455")
        );
        assert_eq!(valid_id(None), None);
        assert_eq!(valid_id(Some("  ")), None);
        assert_eq!(valid_id(Some(&"x".repeat(65))), None);
    }
}
