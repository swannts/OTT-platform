use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::resolve_customer_viewer;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct ReviewFilters {
    pub entertainment_id: Option<i64>,
    pub movie_id: Option<i64>,
    pub sort: Option<String>,
    #[default = 10]
    pub per_page: u32,
}

#[laravel::input]
#[derive(Default)]
struct SaveReviewInput {
    entertainment_id: Option<Value>,
    rating: Option<Value>,
    review: Option<String>,
}

#[laravel::input]
#[derive(Default)]
struct DeleteReviewInput {
    id: Option<Value>,
}

#[derive(db::FromRow)]
struct ReviewRecord {
    id: i64,
    entertainment_id: Option<i64>,
    rating: i64,
    review: Option<String>,
    user_id: Option<i64>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

#[derive(db::FromRow)]
struct ReviewUser {
    id: i64,
    username: Option<String>,
    first_name: Option<String>,
    last_name: Option<String>,
    file_url: Option<String>,
}

#[derive(Serialize)]
struct ReviewItem {
    id: i64,
    entertainment_id: Option<i64>,
    rating: i64,
    review: Option<String>,
    user_id: Option<i64>,
    username: String,
    profile_image: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

pub async fn index(Query(filters): Query<ReviewFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let per_page = u64::from(filters.per_page.clamp(1, 100));
    let mut query = db::table("reviews")
        .select([
            "id",
            "entertainment_id",
            "rating",
            "review",
            "user_id",
            "created_at",
            "updated_at",
        ])
        .filter(col("deleted_at").is_null());

    if let Some(entertainment_id) = filters.entertainment_id {
        query = query.filter(col("entertainment_id").eq(entertainment_id));
    }
    if let Some(movie_id) = filters.movie_id {
        query = query.filter(col("entertainment_id").eq(movie_id));
    }

    if filters.sort.as_deref() == Some("top_star") {
        query = query.order_by(col("rating").desc());
    } else {
        query = query.order_by(col("updated_at").desc());
    }
    query = query.order_by(col("id").desc());

    let reviews = query.paginate::<ReviewRecord>(per_page).await?.into_items();
    let user_ids: Vec<i64> = reviews.iter().filter_map(|row| row.user_id).collect();
    let users = if user_ids.is_empty() {
        HashMap::new()
    } else {
        db::table("users")
            .select(["id", "username", "first_name", "last_name", "file_url"])
            .filter(col("id").is_in(&user_ids))
            .filter(col("deleted_at").is_null())
            .get::<ReviewUser>()
            .await?
            .into_iter()
            .map(|user| (user.id, user))
            .collect()
    };

    let items: Vec<ReviewItem> = reviews
        .into_iter()
        .map(|review| {
            let user = review.user_id.and_then(|id| users.get(&id));
            let username = user
                .map(|user| {
                    user.username
                        .clone()
                        .filter(|name| !name.trim().is_empty())
                        .unwrap_or_else(|| {
                            let first = user.first_name.as_deref().unwrap_or_default().trim();
                            let last = user.last_name.as_deref().unwrap_or_default().trim();
                            let full = format!("{first} {last}").trim().to_owned();
                            if full.is_empty() { "NOOR user".to_owned() } else { full }
                        })
                })
                .unwrap_or_else(|| "NOOR user".to_owned());

            ReviewItem {
                id: review.id,
                entertainment_id: review.entertainment_id,
                rating: review.rating,
                review: review.review,
                user_id: review.user_id,
                username,
                profile_image: user.and_then(|user| public_asset_url(user.file_url.clone(), "users", "image")),
                created_at: review.created_at,
                updated_at: review.updated_at,
            }
        })
        .collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Review list",
        "data": items,
    })))
}

/// Create or update a review owned by the authenticated customer.
pub async fn save(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: SaveReviewInput = request.parse()?;
    let Some(entertainment_id) = input.entertainment_id.as_ref().and_then(parse_identifier) else {
        return Ok(validation_error("entertainment_id", "An entertainment_id is required."));
    };
    let Some(rating) = input.rating.as_ref().and_then(parse_rating) else {
        return Ok(validation_error(
            "rating",
            "The rating must be a number between 1 and 5.",
        ));
    };
    if input
        .review
        .as_deref()
        .is_some_and(|review| review.chars().count() > 1000)
    {
        return Ok(validation_error("review", "The review may not exceed 1000 characters."));
    }
    let review = input.review.as_deref().map(str::trim).filter(|text| !text.is_empty());
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::transaction(async |_| {
        let existing: Option<ReviewRecord> = db::table("reviews")
            .select([
                "id",
                "entertainment_id",
                "rating",
                "review",
                "user_id",
                "created_at",
                "updated_at",
            ])
            .filter(col("entertainment_id").eq(entertainment_id))
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        if let Some(existing) = existing {
            db::table("reviews")
                .filter(col("id").eq(existing.id))
                .filter(col("user_id").eq(viewer.user_id))
                .update(db::values! { rating: rating, review: review, updated_at: now.clone() })
                .await?;
        } else {
            db::table("reviews")
                .insert(db::values! {
                    entertainment_id: entertainment_id,
                    user_id: viewer.user_id,
                    rating: rating,
                    review: review,
                    created_at: now.clone(),
                    updated_at: now.clone(),
                })
                .await?;
        }
        Ok(())
    })
    .await?;

    let saved: Option<ReviewRecord> = db::table("reviews")
        .select([
            "id",
            "entertainment_id",
            "rating",
            "review",
            "user_id",
            "created_at",
            "updated_at",
        ])
        .filter(col("entertainment_id").eq(entertainment_id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").desc())
        .first()
        .await?;
    let Some(saved) = saved else {
        return Ok(error_response(
            StatusCode::INTERNAL_SERVER_ERROR,
            "The review could not be saved.",
        ));
    };
    let user: Option<ReviewUser> = db::table("users")
        .select(["id", "username", "first_name", "last_name", "file_url"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let username = user
        .as_ref()
        .map(|user| {
            user.username
                .clone()
                .filter(|name| !name.trim().is_empty())
                .unwrap_or_else(|| {
                    let name = format!(
                        "{} {}",
                        user.first_name.as_deref().unwrap_or_default().trim(),
                        user.last_name.as_deref().unwrap_or_default().trim()
                    )
                    .trim()
                    .to_owned();
                    if name.is_empty() { "NOOR user".to_owned() } else { name }
                })
        })
        .unwrap_or_else(|| "NOOR user".to_owned());
    let data = json!({
        "id": saved.id,
        "entertainment_id": saved.entertainment_id,
        "rating": saved.rating,
        "review": saved.review,
        "user_id": saved.user_id,
        "username": username,
        "profile_image": user.and_then(|user| public_asset_url(user.file_url, "users", "image")),
        "created_at": saved.created_at,
        "updated_at": saved.updated_at,
    });
    Ok(Json(json!({ "status": true, "data": data, "message": "Rating saved." })).into_response())
}

/// Delete only a review owned by the authenticated customer.
pub async fn delete(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: DeleteReviewInput = request.parse()?;
    let Some(id) = input.id.as_ref().and_then(parse_positive_id) else {
        return Ok(validation_error("id", "A valid review ID is required."));
    };
    let review: Option<ReviewRecord> = db::table("reviews")
        .select([
            "id",
            "entertainment_id",
            "rating",
            "review",
            "user_id",
            "created_at",
            "updated_at",
        ])
        .filter(col("id").eq(id))
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(review) = review else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Review not found."));
    };
    db::table("reviews")
        .filter(col("id").eq(id))
        .filter(col("user_id").eq(viewer.user_id))
        .delete()
        .await?;
    let rating_count = db::table("reviews")
        .filter(col("entertainment_id").eq(review.entertainment_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    Ok(
        Json(json!({ "status": true, "data": null, "message": "Rating deleted.", "rating_count": rating_count }))
            .into_response(),
    )
}

fn parse_identifier(value: &Value) -> Option<i64> {
    let id = match value {
        Value::Number(value) => value.as_i64()?,
        Value::String(value) => value.trim().parse::<i64>().ok()?,
        _ => return None,
    };
    (id > 0).then_some(id)
}

fn parse_positive_id(value: &Value) -> Option<i64> {
    parse_identifier(value)
}

fn parse_rating(value: &Value) -> Option<i64> {
    let rating = match value {
        Value::Number(value) => value.as_f64()?,
        Value::String(value) => value.parse::<f64>().ok()?,
        _ => return None,
    };
    (1.0..=5.0).contains(&rating).then_some(rating.round() as i64)
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] }, "code": 422 })),
    )
        .into_response()
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::ReviewItem;

    #[test]
    fn public_review_uses_client_field_names() {
        let review = ReviewItem {
            id: 7,
            entertainment_id: Some(12),
            rating: 5,
            review: Some("Good".into()),
            user_id: Some(3),
            username: "Viewer".into(),
            profile_image: None,
            created_at: None,
            updated_at: None,
        };
        let json = serde_json::to_value(review).unwrap();
        assert_eq!(json["entertainment_id"], 12);
        assert_eq!(json["username"], "Viewer");
        assert_eq!(json["profile_image"], serde_json::Value::Null);
    }
}
