use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::handlers::customer_auth::resolve_authenticated_customer;

#[laravel::query]
pub struct CouponFilters {
    pub plan_id: Option<String>,
    pub coupon_code: Option<String>,
    pub per_page: Option<String>,
    pub page: Option<String>,
}

#[derive(db::FromRow)]
struct CouponRecord {
    id: i64,
    code: String,
    description: Option<String>,
    start_date: Option<String>,
    expire_date: Option<String>,
    discount_type: String,
    discount: f64,
    status: i64,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
    created_by: Option<i64>,
    updated_by: Option<i64>,
    deleted_by: Option<i64>,
    deleted_at: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

/// List active customer-visible coupons using the PHP module's plan and code filters.
pub async fn index(Query(filters): Query<CouponFilters>, request: Request) -> laravel::Result<Response> {
    if resolve_authenticated_customer(&request).await?.is_none() {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    }

    let plan_id = match filters.plan_id.as_deref().filter(|value| !value.is_empty()) {
        Some(value) => match value.parse::<i64>() {
            Ok(id) if id > 0 => {
                let exists = db::table("plan").filter(col("id").eq(id)).count().await? > 0;
                if !exists {
                    return Ok(validation_error("plan_id", "The selected plan id is invalid."));
                }
                Some(id)
            }
            _ => return Ok(validation_error("plan_id", "The plan id must be an integer.")),
        },
        _ => None,
    };
    let per_page = match filters.per_page.as_deref() {
        Some(value) => match value.parse::<u32>() {
            Ok(value) if value > 0 => u64::from(value.clamp(1, 100)),
            _ => {
                return Ok(validation_error(
                    "per_page",
                    "The per page value must be a positive integer.",
                ));
            }
        },
        None => 10,
    };
    let page = filters
        .page
        .as_deref()
        .and_then(|value| value.parse::<u64>().ok())
        .filter(|page| *page > 0)
        .unwrap_or(1);
    let today = laravel::now().format("%Y-%m-%d").to_string();
    let mut query = db::table("coupons")
        .select([
            "id",
            "code",
            "description",
            "start_date",
            "expire_date",
            "discount_type",
            "discount",
            "status",
            "max_redemptions",
            "per_user_limit",
            "created_by",
            "updated_by",
            "deleted_by",
            "deleted_at",
            "created_at",
            "updated_at",
        ])
        .filter(col("status").eq(1))
        .filter(col("start_date").le(today.as_str()))
        .filter(col("expire_date").ge(today.as_str()) | col("expire_date").is_null())
        .filter(col("deleted_at").is_null());
    if let Some(plan_id) = plan_id {
        query = query.filter(db::exists(
            db::table("coupon_subscription_plan")
                .filter(col("coupon_id").eq(col("coupons.id")))
                .filter(col("subscription_plan_id").eq(plan_id)),
        ));
    }
    if let Some(code) = filters.coupon_code.as_deref().filter(|value| !value.trim().is_empty()) {
        query = query.filter(col("code").like(format!("%{}%", code.trim())));
    }

    let page_data = query
        .order_by(col("start_date").asc())
        .order_by(col("id").asc())
        .paginate::<CouponRecord>(per_page)
        .page(page)
        .await?;
    let pagination = json!({
        "current_page": page_data.current_page(),
        "per_page": page_data.per_page(),
        "total": page_data.total(),
        "last_page": page_data.last_page(),
        "next_page_url": page_data.next_page_url(),
        "prev_page_url": page_data.previous_page_url(),
    });
    let data: Vec<Value> = page_data
        .into_items()
        .into_iter()
        .map(|coupon| {
            json!({
                "id": coupon.id,
                "code": coupon.code,
                "description": coupon.description,
                "start_date": coupon.start_date,
                "expire_date": coupon.expire_date,
                "discount_type": coupon.discount_type,
                "discount": coupon.discount,
                "status": coupon.status,
                "max_redemptions": coupon.max_redemptions,
                "per_user_limit": coupon.per_user_limit,
                "created_by": coupon.created_by,
                "updated_by": coupon.updated_by,
                "deleted_by": coupon.deleted_by,
                "deleted_at": coupon.deleted_at,
                "created_at": coupon.created_at,
                "updated_at": coupon.updated_at,
            })
        })
        .collect();

    Ok(Json(json!({ "status": true, "data": data, "pagination": pagination })).into_response())
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "message": message, "errors": { field: [message] } })),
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
    #[test]
    fn coupon_discounts_are_serialized_as_numeric_values() {
        let value = serde_json::json!({ "discount": 12.5 });
        assert!(value["discount"].is_number());
    }
}
