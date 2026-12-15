use laravel::http::StatusCode;
use laravel::prelude::*;

use crate::modules::authentication::resolve_authenticated_customer;

use super::super::repository;
use super::super::requests::CreatePrivacyRequestInput;
use super::super::resources;

/// List the authenticated customer's latest privacy requests.
pub async fn index(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(resources::api_error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let records = repository::list_for_customer(user_id).await?;
    Ok(resources::privacy_request_collection(records))
}

/// Create an access/export or account-deletion request for the authenticated customer.
pub async fn store(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(resources::api_error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: CreatePrivacyRequestInput = request.parse()?;
    let validated = match input.validate() {
        Ok(validated) => validated,
        Err(error) => return Ok(resources::validation_error(error)),
    };
    let created = match repository::create_for_customer(user_id, &validated).await? {
        Ok(created) => created,
        Err(error) => return Ok(resources::validation_error(error)),
    };
    Ok(resources::privacy_request_created(created))
}
