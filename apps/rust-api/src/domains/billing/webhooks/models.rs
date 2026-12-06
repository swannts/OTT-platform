use chrono::NaiveDateTime;
use sqlx::FromRow;

#[derive(FromRow)]
pub(crate) struct ProviderEventRow {
    pub id: i64,
    pub status: String,
    pub attempts: u32,
    pub updated_at: NaiveDateTime,
}

pub(crate) enum BeginEventResult {
    Process,
    Duplicate,
    InProgress,
}

pub(crate) enum WebhookOutcome {
    Received,
    Duplicate,
}

pub(crate) enum WebhookError {
    BadRequest(String),
    Unauthorized(String),
    Conflict(String),
    ServiceUnavailable(String),
    Internal(String),
}
