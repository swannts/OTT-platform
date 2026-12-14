//! Shared customer identity and token authorization.

mod identity;
pub(crate) mod routes;
pub(crate) mod login;
pub(crate) mod password_reset;
pub(crate) mod social_login;

pub(crate) use identity::{
    CustomerManagementSession, CustomerViewer, resolve_authenticated_customer,
    resolve_customer_viewer, resolve_device_management_session,
};
