use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;
use sha2::{Digest, Sha256};
use uuid::Uuid;

#[laravel::input]
#[derive(Default)]
struct AnonymousIdentityInput {
    current_viewer_key: Option<String>,
}

/// Issue or renew the signed pseudonymous viewer identity used by analytics.
pub async fn issue(request: Request) -> laravel::Result<Response> {
    let input: AnonymousIdentityInput = request.parse()?;
    let Some(secret) = anonymous_secret() else {
        return Ok((
            StatusCode::SERVICE_UNAVAILABLE,
            Json(json!({ "message": "Anonymous analytics identity is not configured." })),
        )
            .into_response());
    };

    let now = laravel::now();
    let now_ts = now.timestamp().as_second();
    let ttl_days = std::env::var("ANALYTICS_ANONYMOUS_TOKEN_TTL_DAYS")
        .ok()
        .and_then(|value| value.parse::<i64>().ok())
        .unwrap_or(90)
        .max(1);
    let grace_days = std::env::var("ANALYTICS_ANONYMOUS_TOKEN_GRACE_DAYS")
        .ok()
        .and_then(|value| value.parse::<i64>().ok())
        .unwrap_or(7)
        .max(0);
    let (id, renewed) = input
        .current_viewer_key
        .as_deref()
        .filter(|key| key.len() <= 128)
        .and_then(|key| valid_identity_id(key, &secret, now_ts, grace_days))
        .map_or_else(|| (Uuid::new_v4().to_string(), false), |id| (id, true));

    let expires = now.clone() + std::time::Duration::from_secs((ttl_days as u64).saturating_mul(86_400));
    let expires_ts = expires.timestamp().as_second();
    let signature = signature(&secret, &format!("anon_v2|{id}|{expires_ts}"));
    let viewer_key = format!("anon_v2.{id}.{expires_ts}.{}", &signature[..24]);
    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": {
                "viewer_key": viewer_key,
                "issued_at": now.format("%Y-%m-%dT%H:%M:%S+00:00").to_string(),
                "expires_at": expires.format("%Y-%m-%dT%H:%M:%S+00:00").to_string(),
                "renewed": renewed,
            }
        })),
    )
        .into_response())
}

fn anonymous_secret() -> Option<String> {
    std::env::var("APP_KEY").ok().filter(|value| !value.trim().is_empty())
}

fn valid_identity_id(key: &str, secret: &str, now_ts: i64, grace_days: i64) -> Option<String> {
    let key = key.trim();
    let parts: Vec<&str> = key.split('.').collect();
    match parts.as_slice() {
        ["anon_v2", id, expiry, supplied_signature]
            if is_uuid_shape(id)
                && !expiry.is_empty()
                && expiry.bytes().all(|byte| byte.is_ascii_digit())
                && supplied_signature.len() == 24
                && supplied_signature.bytes().all(|byte| byte.is_ascii_hexdigit()) =>
        {
            let expiry = expiry.parse::<i64>().ok()?;
            let expected = signature(secret, &format!("anon_v2|{id}|{expiry}"));
            let grace = grace_days.saturating_mul(86_400);
            (constant_time_eq(&supplied_signature.to_ascii_lowercase(), &expected[..24])
                && expiry.saturating_add(grace) >= now_ts)
                .then(|| (*id).to_owned())
        }
        ["anon_v1", id, supplied_signature]
            if is_uuid_shape(id)
                && supplied_signature.len() == 24
                && supplied_signature.bytes().all(|byte| byte.is_ascii_hexdigit()) =>
        {
            let expected = signature(secret, &format!("anon_v1|{id}"));
            constant_time_eq(&supplied_signature.to_ascii_lowercase(), &expected[..24]).then(|| (*id).to_owned())
        }
        _ => None,
    }
}

fn is_uuid_shape(value: &str) -> bool {
    value.len() == 36
        && value.bytes().enumerate().all(|(index, byte)| match index {
            8 | 13 | 18 | 23 => byte == b'-',
            _ => byte.is_ascii_hexdigit(),
        })
}

fn signature(secret: &str, message: &str) -> String {
    let mut key = secret.as_bytes().to_vec();
    if key.len() > 64 {
        key = Sha256::digest(&key).to_vec();
    }
    key.resize(64, 0);
    let mut inner = Vec::with_capacity(64 + message.len());
    let mut outer = Vec::with_capacity(96);
    for byte in &key {
        inner.push(byte ^ 0x36);
        outer.push(byte ^ 0x5c);
    }
    inner.extend_from_slice(message.as_bytes());
    outer.extend_from_slice(&Sha256::digest(&inner));
    hex::encode(Sha256::digest(&outer))
}

fn constant_time_eq(left: &str, right: &str) -> bool {
    left.len() == right.len()
        && left
            .bytes()
            .zip(right.bytes())
            .fold(0_u8, |difference, (a, b)| difference | (a ^ b))
            == 0
}

#[cfg(test)]
mod tests {
    use super::{constant_time_eq, signature, valid_identity_id};

    #[test]
    fn renews_a_valid_unexpired_v2_identity() {
        let id = "a1b2c3d4-e5f6-47a8-9b0c-d1e2f3a4b5c6";
        let expiry = 2_000_000_000_i64;
        let sig = signature("shared-app-key", &format!("anon_v2|{id}|{expiry}"));
        let key = format!("anon_v2.{id}.{expiry}.{}", &sig[..24]);
        assert_eq!(
            valid_identity_id(&key, "shared-app-key", 1_900_000_000, 7),
            Some(id.to_owned())
        );
        let uppercase_key = format!("anon_v2.{id}.{expiry}.{}", sig[..24].to_ascii_uppercase());
        assert_eq!(
            valid_identity_id(&uppercase_key, "shared-app-key", 1_900_000_000, 7),
            Some(id.to_owned())
        );
    }

    #[test]
    fn hmac_matches_the_standard_sha256_vector_used_by_php_hash_hmac() {
        assert_eq!(
            signature("key", "The quick brown fox jumps over the lazy dog"),
            "f7bc83f430538424b13298e6aa6fb143ef4d59a14946175997479dbc2d1a3cd8"
        );
    }

    #[test]
    fn rejects_tampered_expired_and_wrong_secret_identities() {
        let id = "a1b2c3d4-e5f6-47a8-9b0c-d1e2f3a4b5c6";
        let expiry = 1_000_i64;
        let sig = signature("shared-app-key", &format!("anon_v2|{id}|{expiry}"));
        let key = format!("anon_v2.{id}.{expiry}.{}", &sig[..24]);
        assert_eq!(valid_identity_id(&key, "wrong-key", 1_001, 0), None);
        assert_eq!(valid_identity_id(&key, "shared-app-key", 1_001, 0), None);
        assert_eq!(valid_identity_id(&key, "shared-app-key", 1_001, 1), Some(id.to_owned()));
        assert!(!constant_time_eq("a", "b"));
    }
}
