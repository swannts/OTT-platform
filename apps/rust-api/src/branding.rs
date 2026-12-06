use std::collections::HashMap;

use axum::{
    extract::State,
    http::{header::HeaderName, HeaderValue},
    response::{IntoResponse, Response},
    routing::get,
    Json, Router,
};
use serde_json::json;
use sqlx::FromRow;

use crate::{ApiError, AppState};

#[derive(FromRow)]
struct SettingRow {
    name: String,
    val: Option<String>,
}

pub fn router() -> Router<AppState> {
    Router::new().route("/api/v3/branding", get(branding))
}

async fn branding(State(state): State<AppState>) -> Result<Response, ApiError> {
    let rows = sqlx::query_as::<_, SettingRow>(
        "SELECT name, val FROM settings WHERE deleted_at IS NULL AND name IN \
         ('app_name', 'user_app_name', 'short_description', 'inquriy_email', \
          'helpline_number', 'copyright_text')",
    )
    .fetch_all(&state.pool)
    .await?;

    let settings: HashMap<String, Option<String>> =
        rows.into_iter().map(|row| (row.name, row.val)).collect();
    let text = |name: &str| {
        settings
            .get(name)
            .and_then(|value| value.as_deref())
            .and_then(clean_text)
    };

    let support_email = text("inquriy_email").filter(|email| valid_email(email));
    let request_id = uuid::Uuid::new_v4().to_string();
    let mut response = Json(json!({
        "success": true,
        "data": {
            "platform_name": text("user_app_name").unwrap_or_else(|| "NOOR Islamic Cinema".to_owned()),
            "business_name": text("app_name").unwrap_or_else(|| "NOOR Islamic Cinema".to_owned()),
            "description": text("short_description"),
            "support_email": support_email,
            "support_phone": text("helpline_number"),
            "copyright_text": text("copyright_text"),
        },
        "meta": { "request_id": request_id },
    }))
    .into_response();
    response.headers_mut().insert(
        HeaderName::from_static("x-request-id"),
        HeaderValue::from_str(&request_id).expect("generated UUID is a valid header value"),
    );
    Ok(response)
}

fn clean_text(value: &str) -> Option<String> {
    // Branding text is displayed to visitors; Laravel removes tags before returning it.
    let mut result = String::with_capacity(value.len());
    let mut in_tag = false;
    for ch in value.chars() {
        match ch {
            '<' if !in_tag => in_tag = true,
            '>' if in_tag => in_tag = false,
            _ if !in_tag => result.push(ch),
            _ => {}
        }
    }
    let result = result.trim();
    (!result.is_empty()).then(|| result.to_owned())
}

fn valid_email(value: &str) -> bool {
    let Some((local, domain)) = value.split_once('@') else {
        return false;
    };
    !local.is_empty()
        && !domain.is_empty()
        && !domain.starts_with('.')
        && !domain.ends_with('.')
        && domain.contains('.')
        && !value
            .chars()
            .any(|ch| ch.is_whitespace() || ch.is_control())
        && !domain.contains('@')
}

#[cfg(test)]
mod tests {
    use super::{clean_text, valid_email};

    #[test]
    fn branding_text_drops_tags_and_empty_values() {
        assert_eq!(
            clean_text(" <strong>Example Cinema</strong> "),
            Some("Example Cinema".into())
        );
        assert_eq!(clean_text(" <em> </em> "), None);
    }

    #[test]
    fn support_email_rejects_invalid_values() {
        assert!(valid_email("help@example.com"));
        assert!(!valid_email("invalid email"));
        assert!(!valid_email("help@@example.com"));
    }
}
