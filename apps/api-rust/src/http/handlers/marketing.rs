use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;
use serde_json::Value;

#[derive(db::FromRow)]
struct CampaignRecord {
    id: i64,
    name: String,
    slug: Option<String>,
    body: Option<String>,
    call_to_action: Option<String>,
    destination_url: Option<String>,
    featured_content: Option<String>,
    landing_page: Option<String>,
    coupon_id: Option<i64>,
    published_at: Option<String>,
    expires_at: Option<String>,
}

#[derive(db::FromRow)]
struct CouponRecord {
    code: String,
    discount_type: String,
    discount: f64,
}

#[derive(Serialize)]
struct FeaturedCollection {
    id: i64,
    name: String,
    slug: Option<String>,
    featured_content: Value,
    published_at: Option<String>,
    expires_at: Option<String>,
}

pub async fn featured_collections() -> laravel::Result<Json<Value>> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let rows: Vec<CampaignRecord> = db::table("marketing_campaigns")
        .select([
            "id",
            "name",
            "slug",
            "body",
            "call_to_action",
            "destination_url",
            "featured_content",
            "landing_page",
            "coupon_id",
            "expires_at",
            "published_at",
        ])
        .filter(col("kind").eq("featured_collection"))
        .filter(col("status").eq("published"))
        .filter(col("expires_at").is_null() | col("expires_at").gt(&now))
        .order_by(col("published_at").desc())
        .limit(20)
        .get()
        .await?;

    let data: Vec<FeaturedCollection> = rows
        .into_iter()
        .map(|row| FeaturedCollection {
            id: row.id,
            name: row.name,
            slug: row.slug,
            featured_content: parse_json(row.featured_content.as_deref(), Value::Array(Vec::new())),
            published_at: row.published_at,
            expires_at: row.expires_at,
        })
        .collect();

    Ok(Json(serde_json::json!({"data": data})))
}

pub async fn landing(Params(slug): Params<String>) -> laravel::Result<Response> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let Some(row) = db::table("marketing_campaigns")
        .select([
            "id",
            "name",
            "slug",
            "body",
            "call_to_action",
            "destination_url",
            "featured_content",
            "landing_page",
            "coupon_id",
            "expires_at",
            "published_at",
        ])
        .filter(col("slug").eq(slug.trim()))
        .filter(col("kind").eq("landing_page") | col("kind").eq("promotion"))
        .filter(col("status").eq("published"))
        .filter(col("expires_at").is_null() | col("expires_at").gt(&now))
        .first::<CampaignRecord>()
        .await?
    else {
        return Ok((StatusCode::NOT_FOUND, Json(serde_json::json!({"message": "Not Found"}))).into_response());
    };

    let coupon = if let Some(coupon_id) = row.coupon_id {
        let today = laravel::now().format("%Y-%m-%d").to_string();
        let found = db::table("coupons")
            .select(["code", "discount_type", "discount"])
            .filter(col("id").eq(coupon_id))
            .filter(col("status").eq(1))
            .filter(col("deleted_at").is_null())
            .filter(col("start_date").is_null() | col("start_date").le(&today))
            .filter(col("expire_date").is_null() | col("expire_date").ge(&today))
            .first::<CouponRecord>()
            .await?;
        let Some(coupon) = found else {
            return Ok((
                StatusCode::NOT_FOUND,
                Json(serde_json::json!({"message": "This promotion is no longer eligible."})),
            )
                .into_response());
        };
        Some(
            serde_json::json!({ "code": coupon.code, "discount_type": coupon.discount_type, "discount": coupon.discount }),
        )
    } else {
        None
    };

    let landing = parse_json(row.landing_page.as_deref(), Value::Object(Default::default()));
    let result = serde_json::json!({
        "name": row.name,
        "headline": landing.get("headline").and_then(Value::as_str).unwrap_or(&row.name),
        "description": landing.get("description").and_then(Value::as_str).or(row.body.as_deref()),
        "hero_image": landing.get("hero_image").cloned().unwrap_or(Value::Null),
        "call_to_action": row.call_to_action,
        "destination_url": row.destination_url,
        "featured_content": parse_json(row.featured_content.as_deref(), Value::Array(Vec::new())),
        "coupon": coupon,
        "expires_at": row.expires_at,
    });

    Ok(Json(serde_json::json!({"data": result})).into_response())
}

fn parse_json(raw: Option<&str>, fallback: Value) -> Value {
    raw.and_then(|value| serde_json::from_str(value).ok())
        .unwrap_or(fallback)
}

#[cfg(test)]
mod tests {
    use super::parse_json;
    use serde_json::json;

    #[test]
    fn invalid_json_uses_contract_fallback() {
        assert_eq!(parse_json(Some("not json"), json!([])), json!([]));
    }

    #[test]
    fn parses_valid_json_values() {
        assert_eq!(parse_json(Some("[1,2]"), json!([])), json!([1, 2]));
    }
}
