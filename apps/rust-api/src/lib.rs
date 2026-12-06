pub mod app;
pub mod core;
pub mod domains;

pub use app::router;
pub use core::{ApiError, AppState};

/// Backwards-compatible re-export for domain modules importing `crate::shared::*`.
pub mod shared {
    pub use crate::core::*;
}
