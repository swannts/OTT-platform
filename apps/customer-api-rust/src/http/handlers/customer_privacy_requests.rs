use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use uuid::Uuid;

use crate::http::handlers::customer_auth::resolve_authenticated_customer;

#[laravel::input]
#[derive(Default)]
struct CreatePrivacyRequestInput {
    request_type: Option<String>,
    customer_note: Option<String>,
}

#[derive(db::FromRow)]
struct CustomerVerification {
    email_verified_at: Option<String>,
}

#[derive(db::FromRow)]
struct CustomerPrivacyRequest {
    id: String,
    request_type: String,
    status: String,
    customer_note: Option<String>,
    created_at: String,
    updated_at: String,
    resolution_summary: Option<String>,
}

/// List the authenticated customer's latest privacy requests.
pub async fn index(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let records: Vec<CustomerPrivacyRequest> = db::table("admin_privacy_requests")
        .select([
            "id",
            "request_type",
            "status",
            "customer_note",
            "created_at",
            "updated_at",
            "resolution_summary",
        ])
        .filter(col("user_id").eq(user_id))
        .order_by(col("created_at").desc())
        .limit(50)
        .get()
        .await?;
    let data: Vec<Value> = records
        .into_iter()
        .map(|record| {
            json!({
                "id": record.id,
                "request_type": record.request_type,
                "status": record.status,
                "customer_note": record.customer_note,
                "created_at": record.created_at,
                "updated_at": record.updated_at,
                "resolution_summary": record.resolution_summary,
            })
        })
        .collect();
    Ok(Json(json!({ "data": data })).into_response())
}

/// Create an access/export or account-deletion request for the authenticated customer.
pub async fn store(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: CreatePrivacyRequestInput = request.parse()?;
    let Some(request_type) = input.request_type.as_deref() else {
        return Ok(validation_error("request_type", "The request type field is required."));
    };
    if !matches!(request_type, "access_export" | "account_deletion") {
        return Ok(validation_error(
            "request_type",
            "The selected request type is invalid.",
        ));
    }
    if input
        .customer_note
        .as_ref()
        .is_some_and(|note| note.chars().count() > 2000)
    {
        return Ok(validation_error(
            "customer_note",
            "The customer note may not be greater than 2000 characters.",
        ));
    }

    let id = Uuid::new_v4().to_string();
    let event_id = Uuid::new_v4().to_string();
    let active_key = hex::encode(Sha256::digest(format!("privacy-request:{user_id}").as_bytes()));
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let outcome: Result<CustomerPrivacyRequest, (&'static str, &'static str)> = db::transaction(async |_| {
        let customer: Option<CustomerVerification> = db::table("users")
            .select(["email_verified_at"])
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let Some(customer) = customer else {
            return Ok(Err(("request", "The customer account could not be verified.")));
        };
        if customer.email_verified_at.is_none() {
            return Ok(Err((
                "email",
                "Verify your account email before submitting a privacy request.",
            )));
        }
        let active = db::table("admin_privacy_requests")
            .filter(col("active_key").eq(active_key.as_str()))
            .count()
            .await?;
        if active > 0 {
            return Ok(Err(("request", "You already have an open privacy request.")));
        }
        db::table("admin_privacy_requests")
            .insert(db::values! {
                id: id.as_str(),
                user_id: user_id,
                request_type: request_type,
                status: "received",
                customer_note: input.customer_note.as_deref(),
                identity_verified_at: now.as_str(),
                active_key: active_key.as_str(),
                created_at: now.as_str(),
                updated_at: now.as_str(),
            })
            .await?;
        db::table("admin_privacy_request_events")
            .insert(db::values! {
                id: event_id.as_str(),
                request_id: id.as_str(),
                actor_id: user_id,
                actor_kind: "customer",
                action: "submitted",
                from_status: Option::<&str>::None,
                to_status: "received",
                note: Option::<&str>::None,
                created_at: now.as_str(),
                updated_at: now.as_str(),
            })
            .await?;
        let created: Option<CustomerPrivacyRequest> = db::table("admin_privacy_requests")
            .select([
                "id",
                "request_type",
                "status",
                "customer_note",
                "created_at",
                "updated_at",
                "resolution_summary",
            ])
            .filter(col("id").eq(id.as_str()))
            .first()
            .await?;
        let created = created.ok_or_else(|| {
            laravel::Error::from(std::io::Error::other(
                "Privacy request could not be loaded after creation.",
            ))
        })?;
        Ok(Ok(created))
    })
    .await?;
    let created = match outcome {
        Ok(created) => created,
        Err((field, message)) => return Ok(validation_error(field, message)),
    };

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": {
                "id": created.id,
                "request_type": created.request_type,
                "status": created.status,
                "customer_note": created.customer_note,
                "created_at": created.created_at,
                "updated_at": created.updated_at,
                "resolution_summary": created.resolution_summary,
            }
        })),
    )
        .into_response())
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
