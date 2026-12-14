use laravel::db::{self, col};
use laravel::prelude::{Dates, Request};
use sha2::{Digest, Sha256};

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CustomerViewer {
    pub user_id: i64,
    pub sanctum_token_id: i64,
    pub active_profile_id: Option<i64>,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CustomerManagementSession {
    pub user_id: i64,
    pub token_id: i64,
    pub token_name: String,
    pub can_manage_devices: bool,
}

#[derive(db::FromRow)]
struct PersonalAccessTokenRecord {
    id: i64,
    user_id: i64,
    tokenable_type: String,
    token: String,
    abilities: Option<String>,
    name: String,
}

#[derive(db::FromRow)]
struct DeviceRecord {
    active_profile: Option<String>,
}

#[derive(db::FromRow)]
struct ExistingUser {
    id: i64,
    is_banned: i8,
    status: i8,
}

/// Resolve a Laravel Sanctum bearer token and its server-bound device/profile.
/// Client-supplied user and profile identifiers are never used for identity.
pub async fn resolve_customer_viewer(request: &Request) -> laravel::Result<Option<CustomerViewer>> {
    let Some((token_id, user_id, abilities, _)) = resolve_token_identity(request.header("authorization")).await? else {
        return Ok(None);
    };
    if !has_customer_api_ability(abilities.as_deref()) {
        return Ok(None);
    }

    // Laravel's checkApiDevice middleware requires a live device row tied to
    // the same Sanctum token; request device_id headers are not an identity.
    let device: Option<DeviceRecord> = db::table("devices")
        .select(["active_profile"])
        .filter(col("user_id").eq(user_id))
        .filter(col("sanctum_token_id").eq(token_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(device) = device else {
        return Ok(None);
    };

    Ok(Some(CustomerViewer {
        user_id,
        sanctum_token_id: token_id,
        active_profile_id: device
            .active_profile
            .as_deref()
            .and_then(|profile| profile.parse::<i64>().ok())
            .filter(|profile| *profile > 0),
    }))
}

/// Resolve a valid Sanctum customer without requiring a device row, matching
/// PHP routes protected by auth:sanctum but not checkApiDevice.
pub async fn resolve_authenticated_customer(request: &Request) -> laravel::Result<Option<i64>> {
    Ok(resolve_token_identity(request.header("authorization")).await?.and_then(
        |(_, user_id, abilities, _)| has_customer_api_ability(abilities.as_deref()).then_some(user_id),
    ))
}

fn has_customer_api_ability(abilities: Option<&str>) -> bool {
    abilities
        .and_then(|value| serde_json::from_str::<Vec<String>>(value).ok())
        .is_some_and(|abilities| abilities.iter().any(|ability| ability == "*"))
}

/// Resolve an authenticated short-lived Sanctum session and its scoped ability.
pub async fn resolve_device_management_session(
    request: &Request,
) -> laravel::Result<Option<CustomerManagementSession>> {
    Ok(resolve_token_identity(request.header("authorization")).await?.map(
        |(token_id, user_id, abilities, token_name)| {
            let can_manage_devices = has_device_management_ability(abilities.as_deref());
            CustomerManagementSession {
                user_id,
                token_id,
                token_name,
                can_manage_devices,
            }
        },
    ))
}

fn has_device_management_ability(abilities: Option<&str>) -> bool {
    abilities
        .and_then(|value| serde_json::from_str::<Vec<String>>(value).ok())
        .is_some_and(|abilities| {
            abilities
                .iter()
                .any(|ability| ability == "*" || ability == "device-sessions:manage")
        })
}

async fn resolve_token_identity(header: Option<&str>) -> laravel::Result<Option<(i64, i64, Option<String>, String)>> {
    let Some((token_id, secret)) = header.and_then(parse_bearer_token) else {
        return Ok(None);
    };

    let now_utc = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let token: Option<PersonalAccessTokenRecord> = db::table("personal_access_tokens")
        .select([
            "id",
            "tokenable_id as user_id",
            "tokenable_type",
            "token",
            "abilities",
            "name",
        ])
        .filter(col("id").eq(token_id))
        .filter(col("expires_at").is_null() | col("expires_at").gt(now_utc))
        .first()
        .await?;
    let Some(token) = token else {
        return Ok(None);
    };
    if token.tokenable_type != "App\\Models\\User" || !token_secret_matches(&secret, &token.token) {
        return Ok(None);
    }

    let user: Option<ExistingUser> = db::table("users")
        .select(["id", "is_banned", "status"])
        .filter(col("id").eq(token.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    if !is_active_customer(user, token.user_id) {
        return Ok(None);
    }
    Ok(Some((token.id, token.user_id, token.abilities, token.name)))
}

fn is_active_customer(user: Option<ExistingUser>, token_user_id: i64) -> bool {
    user.is_some_and(|user| user.id == token_user_id && user.is_banned == 0 && user.status != 0)
}

fn parse_bearer_token(header: &str) -> Option<(i64, String)> {
    let (scheme, credential) = header.trim().split_once(' ')?;
    if !scheme.eq_ignore_ascii_case("Bearer") {
        return None;
    }
    let (id, secret) = credential.trim().split_once('|')?;
    let id = id.parse::<i64>().ok()?;
    if id <= 0 || secret.is_empty() || secret.len() > 256 {
        return None;
    }
    Some((id, secret.to_owned()))
}

fn token_secret_matches(secret: &str, stored_hash: &str) -> bool {
    let digest = Sha256::digest(secret.as_bytes());
    let stored = stored_hash.as_bytes();
    if stored.len() != digest.len() * 2 {
        return false;
    }
    let mut difference = 0_u8;
    for (index, byte) in digest.iter().enumerate() {
        let high = hex_nibble(stored[index * 2]);
        let low = hex_nibble(stored[index * 2 + 1]);
        difference |= high.1 | low.1 | ((byte >> 4) ^ high.0) | ((byte & 0x0f) ^ low.0);
    }
    difference == 0
}

fn hex_nibble(byte: u8) -> (u8, u8) {
    match byte {
        b'0'..=b'9' => (byte - b'0', 0),
        b'a'..=b'f' => (byte - b'a' + 10, 0),
        b'A'..=b'F' => (byte - b'A' + 10, 0),
        _ => (0, 1),
    }
}

#[cfg(test)]
mod tests {
    use super::{
        has_customer_api_ability, has_device_management_ability, is_active_customer,
        parse_bearer_token, token_secret_matches, ExistingUser,
    };

    #[test]
    fn inactive_banned_or_mismatched_customers_cannot_use_existing_tokens() {
        assert!(is_active_customer(
            Some(ExistingUser { id: 42, is_banned: 0, status: 1 }),
            42,
        ));
        assert!(!is_active_customer(
            Some(ExistingUser { id: 42, is_banned: 1, status: 1 }),
            42,
        ));
        assert!(!is_active_customer(
            Some(ExistingUser { id: 42, is_banned: 0, status: 0 }),
            42,
        ));
        assert!(!is_active_customer(
            Some(ExistingUser { id: 24, is_banned: 0, status: 1 }),
            42,
        ));
        assert!(!is_active_customer(None, 42));
    }

    #[test]
    fn general_customer_routes_require_the_unrestricted_sanctum_ability() {
        assert!(has_customer_api_ability(Some(r#"["*"]"#)));
        assert!(!has_customer_api_ability(Some(r#"["device-sessions:manage"]"#)));
        assert!(!has_customer_api_ability(Some(r#"["profile:read"]"#)));
        assert!(!has_customer_api_ability(Some("invalid")));
        assert!(!has_customer_api_ability(None));
    }

    #[test]
    fn parses_only_well_formed_sanctum_bearer_credentials() {
        assert_eq!(parse_bearer_token("Bearer 42|secret"), Some((42, "secret".into())));
        assert_eq!(parse_bearer_token("bearer 42|secret"), Some((42, "secret".into())));
        assert_eq!(parse_bearer_token("Basic 42|secret"), None);
        assert_eq!(parse_bearer_token("Bearer 0|secret"), None);
        assert_eq!(parse_bearer_token("Bearer 42|"), None);
        assert_eq!(parse_bearer_token("Bearer secret"), None);
    }

    #[test]
    fn compares_the_sha256_token_hash_without_returning_or_logging_the_secret() {
        let known_hash = "2bb80d537b1da3e38bd30361aa855686bde0eacd7162fef6a25fe97bf527a25b";
        assert!(token_secret_matches("secret", known_hash));
        assert!(!token_secret_matches("not-the-token", known_hash));
        assert!(!token_secret_matches("secret", "invalid"));
    }

    #[test]
    fn device_management_requires_the_exact_scoped_sanctum_ability() {
        assert!(has_device_management_ability(Some(r#"["device-sessions:manage"]"#)));
        assert!(has_device_management_ability(Some(r#"["*"]"#)));
        assert!(!has_device_management_ability(Some(r#"["profile:read"]"#)));
        assert!(!has_device_management_ability(Some("invalid")));
        assert!(!has_device_management_ability(None));
    }
}
