use crate::http::response::{success, Envelope};
use axum::Json;
use serde::Serialize;

#[derive(Serialize)]
pub struct Config {
    feature_name: &'static str,
    feature_icon: Option<String>,
    is_active: bool,
}

// The checked-in platform does not include the optional ShortDrama module.
pub async fn config() -> Json<Envelope<Config>> {
    success(Config { feature_name: "Shorts", feature_icon: None, is_active: false },
            "Short Drama config loaded")
}
