use laravel::db::{self, col};
use laravel::prelude::Dates;
use sha2::{Digest, Sha256};

use super::contracts::{AuthenticatedToken, CustomerAuthRepository};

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

#[derive(Default)]
pub(crate) struct DatabaseCustomerAuthRepository;

impl CustomerAuthRepository for DatabaseCustomerAuthRepository {
    async fn find_token_identity(
        &self,
        authorization: Option<&str>,
    ) -> laravel::Result<Option<AuthenticatedToken>> {
        let Some((token_id, secret)) = authorization.and_then(parse_bearer_token) else {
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
        if token.tokenable_type != "App\\Models\\User"
            || !token_secret_matches(&secret, &token.token)
        {
            return Ok(None);
        }

        let user: Option<ExistingUser> = db::table("users")
            .select(["id", "is_banned", "status"])
            .filter(col("id").eq(token.user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        let customer_is_active = is_active_customer(user, token.user_id);

        Ok(Some(AuthenticatedToken {
            token_id: token.id,
            user_id: token.user_id,
            abilities: token.abilities,
            name: token.name,
            customer_is_active,
        }))
    }

    async fn find_device_profile(
        &self,
        user_id: i64,
        token_id: i64,
    ) -> laravel::Result<Option<Option<i64>>> {
        let device: Option<DeviceRecord> = db::table("devices")
            .select(["active_profile"])
            .filter(col("user_id").eq(user_id))
            .filter(col("sanctum_token_id").eq(token_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        Ok(device.map(|device| {
            device
                .active_profile
                .as_deref()
                .and_then(|profile| profile.parse::<i64>().ok())
                .filter(|profile| *profile > 0)
        }))
    }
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
    use super::{is_active_customer, parse_bearer_token, token_secret_matches, ExistingUser};

    #[test]
    fn only_active_non_banned_matching_customers_are_eligible() {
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
}
