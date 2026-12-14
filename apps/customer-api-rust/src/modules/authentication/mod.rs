//! Shared customer identity and token authorization.

mod identity;
mod contracts;
mod models;
mod repositories;
mod services;
pub(crate) mod routes;
pub(crate) mod login;
pub(crate) mod password_reset;
pub(crate) mod social_login;

pub(crate) use identity::{
    resolve_authenticated_customer, resolve_customer_viewer, resolve_device_management_session,
};
pub(crate) use models::{CustomerManagementSession, CustomerViewer};
