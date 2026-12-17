use laravel::db::{self, col};
use laravel::prelude::Dates;
use sha2::{Digest, Sha256};
use uuid::Uuid;

use super::{
    contracts::{AuthenticatedToken, CustomerAuthRepository},
    models::{
        CustomerViewer, LoginDeviceRecord, LoginSubscription, LoginUser, PasswordChangeOutcome,
        RegistrationRecordOutcome, TvDeviceRecord, UserPasswordSnapshot,
    },
    requests::ValidatedRegister,
};

const LOGIN_USER_COLUMNS: [&str; 22] = [
    "id",
    "first_name",
    "last_name",
    "email",
    "mobile",
    "login_type",
    "gender",
    "date_of_birth",
    "email_verified_at",
    "is_banned",
    "is_subscribe",
    "is_parental_lock_enable",
    "status",
    "last_notification_seen",
    "created_at",
    "updated_at",
    "deleted_at",
    "file_url",
    "country_code",
    "address",
    "user_type",
    "password as password_hash",
];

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

#[derive(db::FromRow)]
struct SettingValue {
    val: Option<String>,
}

#[derive(db::FromRow)]
struct ProfileId {
    id: i64,
}

#[derive(db::FromRow)]
struct RoleId {
    id: i64,
}

#[derive(db::FromRow)]
struct MobileRecord {
    id: i64,
}

#[derive(Default)]
pub(crate) struct DatabaseCustomerAuthRepository;

impl CustomerAuthRepository for DatabaseCustomerAuthRepository {
    async fn find_token_identity(&self, authorization: Option<&str>) -> laravel::Result<Option<AuthenticatedToken>> {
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
        if token.tokenable_type != "App\\Models\\User" || !token_secret_matches(&secret, &token.token) {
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

    async fn find_device_profile(&self, user_id: i64, token_id: i64) -> laravel::Result<Option<Option<i64>>> {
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

#[derive(Default)]
pub(super) struct CustomerLoginRepository;

impl CustomerLoginRepository {
    pub(super) async fn mobile_exists(&self, mobile: &str) -> laravel::Result<bool> {
        let user_id: Option<i64> = db::table("users")
            .select(["id"])
            .filter(col("mobile").eq(mobile))
            .filter(col("deleted_at").is_null())
            .first::<MobileRecord>()
            .await?
            .map(|record| record.id);
        Ok(user_id.is_some())
    }

    pub(super) async fn find_user_by_email(&self, email: &str) -> laravel::Result<Option<LoginUser>> {
        db::table("users")
            .select(LOGIN_USER_COLUMNS)
            .filter(col("email").eq(email))
            .filter(col("deleted_at").is_null())
            .first()
            .await
    }

    pub(super) async fn find_user_by_id(&self, user_id: i64) -> laravel::Result<Option<LoginUser>> {
        db::table("users")
            .select(LOGIN_USER_COLUMNS)
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await
    }

    pub(super) async fn is_demo_login_enabled(&self) -> laravel::Result<bool> {
        let enabled = db::table("settings")
            .select(["val"])
            .filter(col("name").eq("demo_login"))
            .first::<SettingValue>()
            .await?
            .and_then(|setting| setting.val)
            .is_some_and(|value| matches!(value.as_str(), "1" | "true" | "on"));
        Ok(enabled)
    }

    pub(super) async fn active_subscription(&self, user_id: i64) -> laravel::Result<Option<LoginSubscription>> {
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        db::table("subscriptions")
            .select([
                "id",
                "plan_id",
                "user_id",
                "start_date",
                "end_date",
                "status",
                "amount",
                "discount_percentage",
                "tax_amount",
                "total_amount",
                "name",
                "identifier",
                "type",
                "duration",
                "level",
                "plan_type",
                "payment_id",
                "device_id",
                "coupon_discount",
                "is_trial",
                "is_manual",
                "cancel_at_period_end",
                "cancelled_at",
                "cancellation_reason",
                "created_at",
                "updated_at",
            ])
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .filter(col("end_date").is_null() | col("end_date").ge(now))
            .order_by(col("id").desc())
            .first()
            .await
    }

    pub(super) async fn count_user_devices(&self, user_id: i64) -> laravel::Result<u64> {
        db::table("devices").filter(col("user_id").eq(user_id)).count().await
    }

    pub(super) async fn list_user_devices(&self, user_id: i64) -> laravel::Result<Vec<LoginDeviceRecord>> {
        db::table("devices")
            .select([
                "id",
                "user_id",
                "device_id",
                "device_name",
                "active_profile",
                "platform",
                "created_at",
                "updated_at",
            ])
            .filter(col("user_id").eq(user_id))
            .order_by(col("id").asc())
            .get()
            .await
    }

    pub(super) async fn list_tv_user_devices(&self, user_id: i64) -> laravel::Result<Vec<TvDeviceRecord>> {
        db::table("devices")
            .select([
                "id",
                "user_id",
                "device_id",
                "device_name",
                "active_profile",
                "platform",
                "created_at",
                "updated_at",
                "deleted_at",
            ])
            .filter(col("user_id").eq(user_id))
            .order_by(col("id").asc())
            .get()
            .await
    }

    pub(super) async fn find_primary_profile_id(&self, user_id: i64) -> laravel::Result<Option<i64>> {
        let profile: Option<ProfileId> = db::table("user_multi_profiles")
            .select(["id"])
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .order_by(col("id").asc())
            .first()
            .await?;
        Ok(profile.map(|record| record.id))
    }

    pub(super) async fn issue_device_management_token(
        &self,
        user_id: i64,
        expires_at: String,
        now_text: &str,
    ) -> laravel::Result<String> {
        let (_token_id, plain_token) = create_token(
            user_id,
            "device-management",
            "[\"device-sessions:manage\"]",
            Some(expires_at),
            now_text,
        )
        .await?;
        Ok(plain_token)
    }

    #[allow(clippy::too_many_arguments)]
    pub(super) async fn create_device_session(
        &self,
        user_id: i64,
        token_name: &str,
        device_name: &str,
        platform: &str,
        active_profile_id: Option<i64>,
        session_id: String,
        now_text: &str,
    ) -> laravel::Result<(String, String)> {
        db::transaction(async |_| {
            let (token_id, plain_token) = create_token(user_id, token_name, "[\"*\"]", None, now_text).await?;
            let device_id = Uuid::new_v4().to_string();
            db::table("devices")
                .insert(db::values! {
                    user_id: user_id,
                    sanctum_token_id: token_id,
                    device_id: device_id,
                    device_name: device_name,
                    platform: platform,
                    active_profile: active_profile_id.map(|id| id.to_string()),
                    session_id: session_id.clone(),
                    last_activity: now_text,
                    created_at: now_text,
                    updated_at: now_text,
                })
                .await?;
            Ok((plain_token, session_id))
        })
        .await
    }

    pub(super) async fn register_customer(
        &self,
        input: &ValidatedRegister,
        password_hash: &str,
        token_name: &str,
        profile_avatar: &str,
        kid_avatar: &str,
        now_text: &str,
    ) -> laravel::Result<RegistrationRecordOutcome> {
        db::transaction(async |_| {
            if db::table("users")
                .filter(col("email").eq(input.email.as_str()))
                .count()
                .await?
                > 0
            {
                return Ok(RegistrationRecordOutcome::EmailTaken);
            }
            if db::table("users")
                .filter(col("mobile").eq(input.mobile.as_str()))
                .count()
                .await?
                > 0
            {
                return Ok(RegistrationRecordOutcome::MobileTaken);
            }
            let role: Option<RoleId> = db::table("roles")
                .select(["id"])
                .filter(col("name").eq("user"))
                .filter(col("guard_name").eq("web"))
                .first()
                .await?;
            let role_id = if let Some(role) = role {
                role.id
            } else {
                db::table("roles")
                    .insert_get_id(
                        db::values! {
                            name: "user",
                            title: "user",
                            guard_name: "web",
                            is_fixed: false,
                            created_at: now_text,
                            updated_at: now_text,
                        },
                        "id",
                    )
                    .await?
            };
            let user_id = db::table("users")
                .insert_get_id(
                    db::values! {
                        first_name: input.first_name.as_str(),
                        last_name: input.last_name.as_str(),
                        username: input.username.clone(),
                        name: input.full_name.as_str(),
                        email: input.email.as_str(),
                        mobile: input.mobile.as_str(),
                        address: input.address.clone(),
                        date_of_birth: input.date_of_birth.clone(),
                        password: password_hash,
                        user_type: "user",
                        login_type: input.login_type.clone(),
                        gender: input.gender.clone(),
                        country_code: input.country_code.clone(),
                        created_at: now_text,
                        updated_at: now_text,
                    },
                    "id",
                )
                .await?;
            db::table("model_has_roles")
                .insert(db::values! {
                    role_id: role_id,
                    model_type: "App\\Models\\User",
                    model_id: user_id,
                })
                .await?;

            let profile_id = db::table("user_multi_profiles")
                .insert_get_id(
                    db::values! {
                        user_id: user_id,
                        name: input.first_name.as_str(),
                        avatar: profile_avatar,
                        is_child_profile: 0,
                        created_at: now_text,
                        updated_at: now_text,
                    },
                    "id",
                )
                .await?;
            db::table("user_multi_profiles")
                .insert(db::values! {
                    user_id: user_id,
                    name: "Kids",
                    avatar: kid_avatar,
                    is_child_profile: 1,
                    created_at: now_text,
                    updated_at: now_text,
                })
                .await?;

            let (token_id, plain_token) = create_token(user_id, token_name, "[\"*\"]", None, now_text).await?;
            let session_id = Uuid::new_v4().to_string();
            db::table("devices")
                .insert(db::values! {
                    user_id: user_id,
                    sanctum_token_id: token_id,
                    device_id: Uuid::new_v4().to_string(),
                    device_name: input.device_name.as_str(),
                    platform: input.platform.as_str(),
                    active_profile: profile_id.to_string(),
                    session_id: session_id,
                    last_activity: now_text,
                    created_at: now_text,
                    updated_at: now_text,
                })
                .await?;
            Ok(RegistrationRecordOutcome::Created {
                user_id,
                token: plain_token,
            })
        })
        .await
    }

    #[allow(clippy::too_many_arguments)]
    pub(super) async fn rotate_password_and_session<F>(
        &self,
        viewer: &CustomerViewer,
        verify_old_password: F,
        new_password_hash: String,
        device_name: &str,
        platform: &str,
        token_name: &str,
        now_text: &str,
    ) -> laravel::Result<PasswordChangeOutcome>
    where
        F: FnOnce(&str) -> bool,
    {
        let mut verify_old_password = Some(verify_old_password);
        db::transaction(async |_| {
            let user: Option<UserPasswordSnapshot> = db::table("users")
                .select(["name", "password as password_hash"])
                .filter(col("id").eq(viewer.user_id))
                .filter(col("deleted_at").is_null())
                .lock_for_update()
                .first()
                .await?;
            let Some(user) = user else {
                return Ok(PasswordChangeOutcome::AccountMissing);
            };
            let matches = verify_old_password
                .take()
                .is_some_and(|verify| verify(&user.password_hash));
            if !matches {
                return Ok(PasswordChangeOutcome::OldPasswordMismatch);
            }
            let profile: Option<ProfileId> = db::table("user_multi_profiles")
                .select(["id"])
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("deleted_at").is_null())
                .order_by(col("id").asc())
                .first()
                .await?;
            db::table("playback_sessions")
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("device_token_id").eq(viewer.sanctum_token_id))
                .filter(col("ended_at").is_null())
                .update(db::values! { ended_at: now_text, updated_at: now_text })
                .await?;
            db::table("devices")
                .filter(col("user_id").eq(viewer.user_id))
                .filter(col("sanctum_token_id").eq(viewer.sanctum_token_id))
                .delete()
                .await?;
            db::table("personal_access_tokens")
                .filter(col("id").eq(viewer.sanctum_token_id))
                .filter(col("tokenable_id").eq(viewer.user_id))
                .filter(col("tokenable_type").eq("App\\Models\\User"))
                .delete()
                .await?;
            db::table("users")
                .filter(col("id").eq(viewer.user_id))
                .update(db::values! { password: new_password_hash.as_str(), updated_at: now_text })
                .await?;
            let (token_id, plain_token) = create_token(viewer.user_id, token_name, "[\"*\"]", None, now_text).await?;
            let session_id = Uuid::new_v4().to_string();
            db::table("devices")
                .insert(db::values! {
                    user_id: viewer.user_id,
                    sanctum_token_id: token_id,
                    device_id: Uuid::new_v4().to_string(),
                    device_name: device_name,
                    platform: platform,
                    active_profile: profile.map(|profile| profile.id.to_string()),
                    session_id: session_id,
                    last_activity: now_text,
                    created_at: now_text,
                    updated_at: now_text,
                })
                .await?;
            Ok(PasswordChangeOutcome::Changed {
                token: plain_token,
                name: user.name,
            })
        })
        .await
    }
}

async fn create_token(
    user_id: i64,
    name: &str,
    abilities: &str,
    expires_at: Option<String>,
    now: &str,
) -> laravel::Result<(i64, String)> {
    let secret = format!("{}{}", Uuid::new_v4().simple(), Uuid::new_v4().simple());
    let token_hash = hex::encode(Sha256::digest(secret.as_bytes()));
    let token_id = db::table("personal_access_tokens")
        .insert_get_id(
            db::values! {
                tokenable_type: "App\\Models\\User",
                tokenable_id: user_id,
                name: name,
                token: token_hash,
                abilities: abilities,
                last_used_at: Option::<String>::None,
                expires_at: expires_at,
                created_at: now,
                updated_at: now,
            },
            "id",
        )
        .await?;
    Ok((token_id, format!("{token_id}|{secret}")))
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
    use super::{ExistingUser, is_active_customer, parse_bearer_token, token_secret_matches};

    #[test]
    fn only_active_non_banned_matching_customers_are_eligible() {
        assert!(is_active_customer(
            Some(ExistingUser {
                id: 42,
                is_banned: 0,
                status: 1
            }),
            42,
        ));
        assert!(!is_active_customer(
            Some(ExistingUser {
                id: 42,
                is_banned: 1,
                status: 1
            }),
            42,
        ));
        assert!(!is_active_customer(
            Some(ExistingUser {
                id: 42,
                is_banned: 0,
                status: 0
            }),
            42,
        ));
        assert!(!is_active_customer(
            Some(ExistingUser {
                id: 24,
                is_banned: 0,
                status: 1
            }),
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
