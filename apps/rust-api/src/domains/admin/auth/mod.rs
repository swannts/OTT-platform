//! Bearer-token subset of Laravel Sanctum's administrative API.
//! Session-cookie auth remains on Laravel until its CSRF/session contract is ported.

pub mod controller;
pub mod models;
pub mod repository;
pub mod service;

pub use controller::router;
