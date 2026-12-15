use laravel::axum::extract::Path as RoutePath;
use laravel::http::StatusCode;
use laravel::prelude::*;

use crate::modules::authentication::resolve_authenticated_customer;

use super::super::repository;
use super::super::requests;
use super::super::resources;

/// Download only the authenticated customer's completed, unexpired export.
pub async fn download(RoutePath(request_id): RoutePath<String>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(resources::export_error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !requests::is_valid_request_id(&request_id) {
        return Ok(resources::export_error(
            StatusCode::NOT_FOUND,
            "Privacy request not found.",
        ));
    }

    let Some(record) = repository::find_export_for_customer(user_id, &request_id).await? else {
        return Ok(resources::export_error(
            StatusCode::NOT_FOUND,
            "Privacy request not found.",
        ));
    };
    if !record.is_ready_for_download() {
        return Ok(resources::export_error(
            StatusCode::CONFLICT,
            "Export is not completed.",
        ));
    }
    if record.is_expired() {
        return Ok(resources::export_error(
            StatusCode::GONE,
            "This privacy export has expired under the configured retention policy.",
        ));
    }
    let Some(relative_path) = record.export_path.as_deref() else {
        return Ok(resources::export_error(
            StatusCode::NOT_FOUND,
            "Privacy export archive is not available.",
        ));
    };
    let Some(path) = repository::resolve_export_file(relative_path) else {
        return Ok(resources::export_error(
            StatusCode::NOT_FOUND,
            "Export file not found on storage.",
        ));
    };
    let Some((file, length)) = repository::open_export_file(&path).await else {
        return Ok(resources::export_error(
            StatusCode::NOT_FOUND,
            "Export file not found on storage.",
        ));
    };

    Ok(resources::export_download_response(&request_id, file, length))
}
