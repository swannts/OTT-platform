use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

#[laravel::query]
pub struct ReviewFilters {
    pub entertainment_id: Option<i64>,
    pub movie_id: Option<i64>,
    pub sort: Option<String>,
    #[default = 10]
    pub per_page: u32,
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
