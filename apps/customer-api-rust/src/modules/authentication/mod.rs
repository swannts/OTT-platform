//! Shared customer identity and token authorization.

mod contracts;
mod identity;
pub(crate) mod login;
mod models;
pub(crate) mod password_reset;
mod repositories;
mod requests;
mod resources;
pub(crate) mod routes;
mod services;
pub(crate) mod social_login;

pub(crate) use identity::{resolve_authenticated_customer, resolve_customer_viewer, resolve_device_management_session};
pub(crate) use models::{CustomerManagementSession, CustomerViewer};
