use laravel::prelude::Request;

use super::{
    models::{CustomerManagementSession, CustomerViewer},
    repositories::DatabaseCustomerAuthRepository,
    services::CustomerAuthenticationService,
};

/// Resolve a Sanctum customer and the device/profile bound to that token.
pub async fn resolve_customer_viewer(request: &Request) -> laravel::Result<Option<CustomerViewer>> {
    CustomerAuthenticationService::new(DatabaseCustomerAuthRepository)
        .resolve_customer_viewer(request.header("authorization"))
        .await
}

/// Resolve an active customer without requiring an associated device row.
pub async fn resolve_authenticated_customer(request: &Request) -> laravel::Result<Option<i64>> {
    CustomerAuthenticationService::new(DatabaseCustomerAuthRepository)
        .resolve_authenticated_customer(request.header("authorization"))
        .await
}

/// Resolve an active customer session and report whether its token can manage devices.
pub async fn resolve_device_management_session(
    request: &Request,
) -> laravel::Result<Option<CustomerManagementSession>> {
    CustomerAuthenticationService::new(DatabaseCustomerAuthRepository)
        .resolve_device_management_session(request.header("authorization"))
        .await
}
