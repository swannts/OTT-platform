use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::modules::authentication::resolve_customer_viewer;
use crate::modules::customer::account_retirement::{AccountRetirementError, AccountRetirementService};

/// Retire the authenticated customer account without destroying required financial
/// or entitlement history. Revokes active access, anonymizes PII, and soft-deletes
/// the user row in alignment with Laravel's governed privacy deletion workflow.
pub async fn delete(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    match AccountRetirementService::retire(viewer.user_id).await? {
        Ok(()) => Ok(Json(json!({ "status": true, "data": null, "message": "Account deleted." })).into_response()),
        Err(AccountRetirementError::WriteDbUnavailable) => Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        )),
        Err(AccountRetirementError::AccountNotFound) => {
            Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."))
        }
    }
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}
