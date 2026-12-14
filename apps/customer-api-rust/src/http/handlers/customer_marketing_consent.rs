use laravel::axum::body::Body;
use laravel::axum::http::{HeaderValue, Uri, header};
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use uuid::Uuid;

use crate::http::handlers::customer_auth::resolve_authenticated_customer;

#[laravel::input]
#[derive(Default)]
struct UpdateConsentInput {
    channel: Option<String>,
    consented: Option<Value>,
}

#[derive(db::FromRow)]
struct ConsentRecord {
    channel: String,
    consented: Option<i64>,
    updated_at: Option<String>,
}

#[derive(db::FromRow)]
struct LockedCustomer {
    id: i64,
}

#[derive(db::FromRow)]
struct ExistingConsent {
    consented: Option<i64>,
}

#[derive(db::FromRow)]
struct UnsubscribeDelivery {
    id: i64,
    user_id: i64,
}

#[derive(db::FromRow)]
struct ClickDelivery {
    id: i64,
    variant: String,
    destination_url: Option<String>,
    variant_b: Option<String>,
}

#[derive(db::FromRow)]
struct TrackingDeliveryId {
    id: i64,
}

/// Display the confirmation form for a one-time email unsubscribe token.
pub async fn unsubscribe_prompt(Params(token): Params<String>) -> laravel::Result<Response> {
    if !valid_unsubscribe_token(&token) {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    }
    let token_hash = hex::encode(Sha256::digest(token.as_bytes()));
    let found = db::table("marketing_campaign_deliveries")
        .filter(col("unsubscribe_token_hash").eq(token_hash))
        .filter(col("channel").eq("email"))
        .first::<UnsubscribeDelivery>()
        .await?
        .is_some();
    if !found {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    }
    Ok(html_response(&format!(
        "<!doctype html><html><head><meta charset=\"utf-8\"><title>Email preferences</title></head><body><main><h1>Email preferences</h1><p>Confirm that you want to stop marketing email.</p><form method=\"post\" action=\"/api/marketing/unsubscribe/{token}\"><button type=\"submit\">Unsubscribe</button></form></main></body></html>"
    )))
}

/// Revoke email consent using the hashed one-time campaign delivery token.
pub async fn unsubscribe(Params(token): Params<String>) -> laravel::Result<Response> {
    if !valid_unsubscribe_token(&token) {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    }
    let token_hash = hex::encode(Sha256::digest(token.as_bytes()));
    let event_id = Uuid::new_v4().to_string();
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let completed = db::transaction(async |_| {
        let delivery: Option<UnsubscribeDelivery> = db::table("marketing_campaign_deliveries")
            .select(["id", "user_id"])
            .filter(col("unsubscribe_token_hash").eq(token_hash.as_str()))
            .filter(col("channel").eq("email"))
            .lock_for_update()
            .first()
            .await?;
        let Some(delivery) = delivery else {
            return Ok(false);
        };
        let customer: Option<LockedCustomer> = db::table("users")
            .select(["id"])
            .filter(col("id").eq(delivery.user_id))
            .lock_for_update()
            .first()
            .await?;
        if customer.is_none() {
            return Ok(false);
        }
        let existing: Option<ExistingConsent> = db::table("marketing_consents")
            .select(["consented"])
            .filter(col("user_id").eq(delivery.user_id))
            .filter(col("channel").eq("email"))
            .lock_for_update()
            .first()
            .await?;
        if existing.is_some() {
            db::table("marketing_consents")
                .filter(col("user_id").eq(delivery.user_id))
                .filter(col("channel").eq("email"))
                .update(db::values! {
                    consented: false,
                    consented_at: Option::<&str>::None,
                    source: "unsubscribe_link",
                    updated_at: now.as_str(),
                })
                .await?;
        } else {
            db::table("marketing_consents")
                .insert(db::values! {
                    user_id: delivery.user_id,
                    channel: "email",
                    consented: false,
                    consented_at: Option::<&str>::None,
                    source: "unsubscribe_link",
                    created_at: now.as_str(),
                    updated_at: now.as_str(),
                })
                .await?;
        }
        db::table("marketing_consent_events")
            .insert(db::values! {
                id: event_id.as_str(),
                user_id: delivery.user_id,
                channel: "email",
                consented: false,
                source: "unsubscribe_link",
                actor_type: "unsubscribe_link",
                actor_id: Option::<i64>::None,
                changed_at: now.as_str(),
            })
            .await?;
        db::table("marketing_campaign_deliveries")
            .filter(col("id").eq(delivery.id))
            .filter(col("unsubscribe_token_hash").eq(token_hash.as_str()))
            .update(db::values! { unsubscribe_token_hash: Option::<&str>::None, updated_at: now.as_str() })
            .await?;
        Ok(true)
    })
    .await?;
    if !completed {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    }
    Ok(html_response(
        "<!doctype html><html><head><meta charset=\"utf-8\"><title>Email preferences updated</title></head><body><main><h1>Email preferences updated</h1><p>You have been unsubscribed from marketing email.</p></main></body></html>",
    ))
}

/// Record an open for a sent delivery in an active published campaign.
pub async fn track_open(Params(token): Params<String>) -> laravel::Result<Response> {
    if !valid_unsubscribe_token(&token) {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    }
    let token_hash = hex::encode(Sha256::digest(token.as_bytes()));
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let delivery: Option<TrackingDeliveryId> = db::table("marketing_campaign_deliveries as d")
        .join("marketing_campaigns as c", col("c.id").eq(col("d.campaign_id")))
        .select(["d.id"])
        .filter(col("d.tracking_token_hash").eq(token_hash.as_str()))
        .filter(col("d.status").eq("sent"))
        .filter(col("c.status").eq("published"))
        .filter(col("c.expires_at").is_null() | col("c.expires_at").gt(now.as_str()))
        .first()
        .await?;
    if let Some(delivery) = delivery {
        db::table("marketing_campaign_deliveries")
            .filter(col("id").eq(delivery.id))
            .filter(col("opened_at").is_null())
            .update(db::values! { opened_at: now.as_str() })
            .await?;
    }

    // The one-pixel response must not be cached by mail clients or intermediaries.
    let mut response = Response::new(Body::from(
        hex::decode("4749463839610100010000ff002c00000000010001000002003b").expect("the embedded 1x1 GIF is valid"),
    ));
    response
        .headers_mut()
        .insert(header::CONTENT_TYPE, HeaderValue::from_static("image/gif"));
    response.headers_mut().insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("no-store, no-cache, must-revalidate, max-age=0"),
    );
    Ok(response)
}

/// Record a click and redirect only to the campaign's validated HTTP(S) destination.
pub async fn track_click(Params(token): Params<String>) -> laravel::Result<Response> {
    if !valid_unsubscribe_token(&token) {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    }
    let token_hash = hex::encode(Sha256::digest(token.as_bytes()));
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let delivery: Option<ClickDelivery> = db::table("marketing_campaign_deliveries as d")
        .join("marketing_campaigns as c", col("c.id").eq(col("d.campaign_id")))
        .select(["d.id", "d.variant", "c.destination_url", "c.variant_b"])
        .filter(col("d.tracking_token_hash").eq(token_hash.as_str()))
        .filter(col("d.status").eq("sent"))
        .filter(col("c.status").eq("published"))
        .filter(col("c.expires_at").is_null() | col("c.expires_at").gt(now.as_str()))
        .first()
        .await?;
    let Some(delivery) = delivery else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    };
    let destination = click_destination(
        &delivery.variant,
        delivery.variant_b.as_deref(),
        delivery.destination_url.as_deref(),
    );
    let Some(destination) = destination.filter(|value| is_http_url(value)) else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    };
    let Ok(location) = HeaderValue::from_str(&destination) else {
        return Ok(error_response(StatusCode::NOT_FOUND, "Not found."));
    };

    db::table("marketing_campaign_deliveries")
        .filter(col("id").eq(delivery.id))
        .filter(col("clicked_at").is_null())
        .update(db::values! { clicked_at: now.as_str() })
        .await?;

    let mut response = Response::new(Body::empty());
    *response.status_mut() = StatusCode::FOUND;
    response.headers_mut().insert(header::LOCATION, location);
    Ok(response)
}

fn click_destination(variant: &str, variant_b: Option<&str>, default: Option<&str>) -> Option<String> {
    if variant == "B"
        && let Some(variant_b) = variant_b
        && let Ok(value) = serde_json::from_str::<Value>(variant_b)
        && let Some(destination) = value.get("destination_url").and_then(Value::as_str)
    {
        return Some(destination.to_owned());
    }
    default.map(str::to_owned)
}

fn is_http_url(value: &str) -> bool {
    let Ok(uri) = value.parse::<Uri>() else {
        return false;
    };
    uri.scheme_str()
        .is_some_and(|scheme| scheme.eq_ignore_ascii_case("http") || scheme.eq_ignore_ascii_case("https"))
        && uri
            .authority()
            .is_some_and(|authority| !authority.host().is_empty() && !authority.as_str().contains('@'))
}

fn valid_unsubscribe_token(token: &str) -> bool {
    token.len() == 64 && token.bytes().all(|byte| byte.is_ascii_hexdigit())
}

fn html_response(body: &str) -> Response {
    let mut response = Response::new(Body::from(body.to_owned()));
    response.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/html; charset=UTF-8"),
    );
    response
}

/// Return email and push marketing preferences for the authenticated customer.
pub async fn show(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let records: Vec<ConsentRecord> = db::table("marketing_consents")
        .select(["channel", "consented", "updated_at"])
        .filter(col("user_id").eq(user_id))
        .filter(col("channel").is_in(["email", "push"]))
        .get()
        .await?;
    let mut email = json!({ "consented": false, "updated_at": null });
    let mut push = json!({ "consented": false, "updated_at": null });
    for record in records {
        let item = json!({
            "consented": record.consented.unwrap_or(0) != 0,
            "updated_at": record.updated_at,
        });
        match record.channel.as_str() {
            "email" => email = item,
            "push" => push = item,
            _ => {}
        }
    }
    Ok(Json(json!({ "data": { "email": email, "push": push } })).into_response())
}

/// Update a single account-owned marketing preference and record its consent history.
pub async fn update(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let input: UpdateConsentInput = request.parse()?;
    let Some(channel) = input.channel.as_deref() else {
        return Ok(validation_error("channel", "The channel field is required."));
    };
    if !matches!(channel, "email" | "push") {
        return Ok(validation_error("channel", "The selected channel is invalid."));
    }
    let Some(consented) = input.consented.as_ref().and_then(parse_boolean) else {
        return Ok(validation_error(
            "consented",
            "The consented field must be true or false.",
        ));
    };

    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let consented_at = consented.then(|| now.clone());
    let event_id = Uuid::new_v4().to_string();
    db::transaction(async |_| {
        let customer: Option<LockedCustomer> = db::table("users")
            .select(["id"])
            .filter(col("id").eq(user_id))
            .lock_for_update()
            .first()
            .await?;
        if customer.as_ref().is_none_or(|customer| customer.id != user_id) {
            return Ok(());
        }
        let existing: Option<ExistingConsent> = db::table("marketing_consents")
            .select(["consented"])
            .filter(col("user_id").eq(user_id))
            .filter(col("channel").eq(channel))
            .lock_for_update()
            .first()
            .await?;
        let changed = existing
            .as_ref()
            .is_none_or(|previous| previous.consented.unwrap_or(0) != i64::from(consented));
        if existing.is_some() {
            db::table("marketing_consents")
                .filter(col("user_id").eq(user_id))
                .filter(col("channel").eq(channel))
                .update(db::values! {
                    consented: consented,
                    consented_at: consented_at.as_deref(),
                    source: "account",
                    updated_at: now.as_str(),
                })
                .await?;
        } else {
            db::table("marketing_consents")
                .insert(db::values! {
                    user_id: user_id,
                    channel: channel,
                    consented: consented,
                    consented_at: consented_at.as_deref(),
                    source: "account",
                    created_at: now.as_str(),
                    updated_at: now.as_str(),
                })
                .await?;
        }
        if changed {
            db::table("marketing_consent_events")
                .insert(db::values! {
                    id: event_id.as_str(),
                    user_id: user_id,
                    channel: channel,
                    consented: consented,
                    source: "account",
                    actor_type: "customer",
                    actor_id: user_id,
                    changed_at: now.as_str(),
                })
                .await?;
        }
        Ok(())
    })
    .await?;

    Ok(Json(json!({
        "data": {
            "channel": channel,
            "consented": consented,
            "consented_at": consented_at,
        }
    }))
    .into_response())
}

fn parse_boolean(value: &Value) -> Option<bool> {
    match value {
        Value::Bool(value) => Some(*value),
        Value::Number(value) if value.as_i64() == Some(0) => Some(false),
        Value::Number(value) if value.as_i64() == Some(1) => Some(true),
        Value::String(value) if value == "0" => Some(false),
        Value::String(value) if value == "1" => Some(true),
        _ => None,
    }
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "message": message, "errors": { field: [message] } })),
    )
        .into_response()
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::parse_boolean;
    use serde_json::json;

    #[test]
    fn consent_boolean_accepts_laravel_boolean_values() {
        assert_eq!(parse_boolean(&json!(true)), Some(true));
        assert_eq!(parse_boolean(&json!(false)), Some(false));
        assert_eq!(parse_boolean(&json!(1)), Some(true));
        assert_eq!(parse_boolean(&json!(0)), Some(false));
        assert_eq!(parse_boolean(&json!("1")), Some(true));
        assert_eq!(parse_boolean(&json!("0")), Some(false));
        assert_eq!(parse_boolean(&json!("yes")), None);
    }

    #[test]
    fn unsubscribe_tokens_must_be_exactly_64_hex_characters() {
        assert!(super::valid_unsubscribe_token(&"a".repeat(64)));
        assert!(!super::valid_unsubscribe_token(&"a".repeat(63)));
        assert!(!super::valid_unsubscribe_token(&format!("{}z", "a".repeat(63))));
    }

    #[test]
    fn tracked_clicks_use_variant_b_destination_and_reject_non_http_urls() {
        assert_eq!(
            super::click_destination(
                "B",
                Some(r#"{"destination_url":"https://variant.example/path"}"#),
                Some("https://default.example")
            ),
            Some("https://variant.example/path".to_owned())
        );
        assert_eq!(
            super::click_destination("A", None, Some("https://default.example")),
            Some("https://default.example".to_owned())
        );
        assert!(super::is_http_url("https://example.com/campaign"));
        assert!(super::is_http_url("http://example.com/campaign"));
        assert!(!super::is_http_url("javascript:alert(1)"));
        assert!(!super::is_http_url("//example.com/path"));
        assert!(!super::is_http_url("https://user@example.com/path"));
    }
}
