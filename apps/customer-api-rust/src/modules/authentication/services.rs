use argon2::Argon2;
use argon2::password_hash::{PasswordHash, PasswordVerifier};
use laravel::prelude::Dates;
use laravel::time::ToSpan;
use serde_json::Value;
use uuid::Uuid;

use super::{
    contracts::CustomerAuthRepository,
    models::{
        CustomerManagementSession, CustomerViewer, LoginOutcome, LoginUser, PasswordChangeOutcome, RegistrationOutcome,
        RegistrationRecordOutcome, TvLoginOutcome,
    },
    repositories::CustomerLoginRepository,
    requests::{ValidatedChangePassword, ValidatedLogin, ValidatedRegister},
};

pub(crate) struct CustomerAuthenticationService<R> {
    repository: R,
}

impl<R: CustomerAuthRepository> CustomerAuthenticationService<R> {
    pub(crate) fn new(repository: R) -> Self {
        Self { repository }
    }

    pub(crate) async fn resolve_customer_viewer(
        &self,
        authorization: Option<&str>,
    ) -> laravel::Result<Option<CustomerViewer>> {
        let Some(identity) = self.repository.find_token_identity(authorization).await? else {
            return Ok(None);
        };
        if !identity.customer_is_active || !has_customer_api_ability(identity.abilities.as_deref()) {
            return Ok(None);
        }

        // No request-supplied device or profile identifier is trusted here.
        let Some(active_profile_id) = self
            .repository
            .find_device_profile(identity.user_id, identity.token_id)
            .await?
        else {
            return Ok(None);
        };

        Ok(Some(CustomerViewer {
            user_id: identity.user_id,
            sanctum_token_id: identity.token_id,
            active_profile_id,
        }))
    }

    pub(crate) async fn resolve_authenticated_customer(
        &self,
        authorization: Option<&str>,
    ) -> laravel::Result<Option<i64>> {
        let Some(identity) = self.repository.find_token_identity(authorization).await? else {
            return Ok(None);
        };
        Ok(
            (identity.customer_is_active && has_customer_api_ability(identity.abilities.as_deref()))
                .then_some(identity.user_id),
        )
    }

    pub(crate) async fn resolve_device_management_session(
        &self,
        authorization: Option<&str>,
    ) -> laravel::Result<Option<CustomerManagementSession>> {
        let Some(identity) = self.repository.find_token_identity(authorization).await? else {
            return Ok(None);
        };
        if !identity.customer_is_active {
            return Ok(None);
        }

        Ok(Some(CustomerManagementSession {
            user_id: identity.user_id,
            token_id: identity.token_id,
            token_name: identity.name,
            can_manage_devices: has_device_management_ability(identity.abilities.as_deref()),
        }))
    }
}

#[derive(Default)]
pub(super) struct CustomerLoginService {
    repository: CustomerLoginRepository,
}

impl CustomerLoginService {
    pub(super) async fn check_mobile_exists(&self, mobile: &str) -> laravel::Result<bool> {
        self.repository.mobile_exists(mobile).await
    }

    pub(super) async fn change_password(
        &self,
        viewer: &CustomerViewer,
        input: ValidatedChangePassword,
    ) -> laravel::Result<PasswordChangeOutcome> {
        if !writes_configured() {
            return Ok(PasswordChangeOutcome::WritesNotConfigured);
        }
        let password_hash = hash_password(input.new_password).await?;
        let token_name = app_token_name();
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let old_password = input.old_password;

        self.repository
            .rotate_password_and_session(
                viewer,
                move |stored_hash| verify_password(&old_password, stored_hash),
                password_hash,
                &input.device_name,
                &input.platform,
                &token_name,
                &now,
            )
            .await
    }

    pub(super) async fn register(&self, input: ValidatedRegister) -> laravel::Result<RegistrationOutcome> {
        if !writes_configured() {
            return Ok(RegistrationOutcome::WritesNotConfigured);
        }
        let password_hash = hash_password(input.password.clone()).await?;
        let now_text = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let token_name = app_token_name();
        let (profile_avatar, kid_avatar) = default_profile_avatars();

        let record_outcome = self
            .repository
            .register_customer(
                &input,
                &password_hash,
                &token_name,
                &profile_avatar,
                &kid_avatar,
                &now_text,
            )
            .await?;

        Ok(match record_outcome {
            RegistrationRecordOutcome::EmailTaken => RegistrationOutcome::EmailTaken,
            RegistrationRecordOutcome::MobileTaken => RegistrationOutcome::MobileTaken,
            RegistrationRecordOutcome::Created { user_id, token } => RegistrationOutcome::Created {
                user_id,
                first_name: input.first_name,
                last_name: input.last_name,
                username: input.username,
                email: input.email,
                mobile: input.mobile,
                token,
                login_type: input.login_type,
            },
        })
    }

    pub(super) async fn login(&self, input: ValidatedLogin) -> laravel::Result<LoginOutcome> {
        if !writes_configured() {
            return Ok(LoginOutcome::WritesNotConfigured);
        }
        let Some(user) = self.repository.find_user_by_email(&input.email).await? else {
            return Ok(LoginOutcome::UserNotFound);
        };

        let demo_enabled = self.repository.is_demo_login_enabled().await?;
        if is_demo_login_blocked(demo_enabled, &input.email, user.user_type.as_deref()) {
            return Ok(LoginOutcome::DemoLoginDisabled);
        }

        if !user
            .password_hash
            .as_deref()
            .is_some_and(|hash| verify_password(&input.password, hash))
        {
            return Ok(LoginOutcome::InvalidCredentials);
        }
        if !is_account_active(&user) {
            return Ok(LoginOutcome::AccountInactive);
        }

        let subscription = self.repository.active_subscription(user.id).await?;
        let device_count = self.repository.count_user_devices(user.id).await?;
        let limit = resolve_device_limit(subscription.as_ref().and_then(|record| record.plan_type.as_deref()));
        if device_count >= limit {
            let devices = self.repository.list_user_devices(user.id).await?;
            let now = laravel::now();
            let now_text = now.format("%Y-%m-%d %H:%M:%S").to_string();
            let expires_at = now
                .checked_add(5.minutes())
                .map_err(|_| laravel::Error::msg("Unable to calculate token expiry"))?
                .format("%Y-%m-%d %H:%M:%S")
                .to_string();
            let management_token = self
                .repository
                .issue_device_management_token(user.id, expires_at, &now_text)
                .await?;
            return Ok(LoginOutcome::DeviceLimitReached {
                devices,
                management_token,
                now_text,
            });
        }

        let profile_id = self.repository.find_primary_profile_id(user.id).await?;
        let now_text = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let token_name = app_token_name();
        let session_id = Uuid::new_v4().to_string();
        let (token, session_id) = self
            .repository
            .create_device_session(
                user.id,
                &token_name,
                &input.device_name,
                &input.platform,
                profile_id,
                session_id,
                &now_text,
            )
            .await?;

        Ok(LoginOutcome::Authenticated {
            user,
            subscription,
            token,
            session_id,
        })
    }

    pub(super) async fn complete_tv_login(
        &self,
        user_id: i64,
        session_id: &str,
        device_name: &str,
        platform: &str,
    ) -> laravel::Result<TvLoginOutcome> {
        let Some(user) = self.repository.find_user_by_id(user_id).await? else {
            return Ok(TvLoginOutcome::UserNotFound);
        };

        let subscription = self.repository.active_subscription(user_id).await?;
        let device_count = self.repository.count_user_devices(user_id).await?;
        let limit = resolve_device_limit(subscription.as_ref().and_then(|record| record.plan_type.as_deref()));
        if device_count >= limit {
            let devices = self.repository.list_tv_user_devices(user_id).await?;
            return Ok(TvLoginOutcome::DeviceLimitReached { devices });
        }
        if !is_account_active(&user) {
            return Ok(TvLoginOutcome::AccountInactive);
        }
        if !writes_configured() {
            return Ok(TvLoginOutcome::WritesNotConfigured);
        }

        let profile_id = self.repository.find_primary_profile_id(user_id).await?;
        let now_text = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let token_name = app_token_name();
        let (token, session_id) = self
            .repository
            .create_device_session(
                user_id,
                &token_name,
                device_name,
                platform,
                profile_id,
                session_id.to_owned(),
                &now_text,
            )
            .await?;

        Ok(TvLoginOutcome::Authenticated {
            user,
            subscription,
            token,
            session_id,
        })
    }
}

fn has_customer_api_ability(abilities: Option<&str>) -> bool {
    abilities
        .and_then(|value| serde_json::from_str::<Vec<String>>(value).ok())
        .is_some_and(|abilities| abilities.iter().any(|ability| ability == "*"))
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

async fn hash_password(password: String) -> laravel::Result<String> {
    tokio::task::spawn_blocking(move || bcrypt::hash(password, 12))
        .await
        .map_err(|_| laravel::Error::msg("Password hashing task failed"))?
        .map_err(|_| laravel::Error::msg("Password hashing failed"))
}

fn verify_password(password: &str, hash: &str) -> bool {
    if hash.starts_with("$2") {
        return bcrypt::verify(password, hash).unwrap_or(false);
    }
    let Ok(parsed) = PasswordHash::new(hash) else {
        return false;
    };
    Argon2::default().verify_password(password.as_bytes(), &parsed).is_ok()
}

fn is_demo_login_blocked(demo_enabled: bool, email: &str, user_type: Option<&str>) -> bool {
    !demo_enabled && (email.eq_ignore_ascii_case("demo@swann.com") || user_type == Some("demo_admin"))
}

fn is_account_active(user: &LoginUser) -> bool {
    user.is_banned.unwrap_or(0) != 1 && user.status.unwrap_or(0) != 0
}

fn resolve_device_limit(plan_type: Option<&str>) -> u64 {
    let limit = plan_type.and_then(device_limit).unwrap_or_else(configured_device_limit);
    u64::try_from(limit).unwrap_or(1)
}

fn device_limit(plan_type: &str) -> Option<i64> {
    fn find(value: &Value) -> Option<i64> {
        match value {
            Value::Object(object) => {
                if object.get("slug").and_then(Value::as_str) == Some("device-limit")
                    && object
                        .get("limitation_value")
                        .or_else(|| object.get("enabled"))
                        .is_some_and(truthy)
                {
                    let raw = object.get("limit")?;
                    let raw = raw.get("value").unwrap_or(raw);
                    return raw
                        .as_i64()
                        .or_else(|| raw.as_str()?.parse().ok())
                        .map(|limit: i64| limit.max(1));
                }
                object.values().find_map(find)
            }
            Value::Array(values) => values.iter().find_map(find),
            _ => None,
        }
    }
    find(&serde_json::from_str::<Value>(plan_type).ok()?)
}

fn truthy(value: &Value) -> bool {
    match value {
        Value::Bool(value) => *value,
        Value::Number(value) => value.as_i64().unwrap_or(0) != 0,
        Value::String(value) => matches!(value.as_str(), "1" | "true" | "on"),
        _ => false,
    }
}

fn configured_device_limit() -> i64 {
    std::env::var("CUSTOMER_API_DEVICE_LIMIT")
        .ok()
        .and_then(|value| value.parse::<i64>().ok())
        .filter(|limit| *limit > 0)
        .unwrap_or(1)
}

fn writes_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}

fn app_token_name() -> String {
    std::env::var("APP_NAME").unwrap_or_else(|_| "OTT Platform".to_owned())
}

fn default_profile_avatars() -> (String, String) {
    let assets_base = std::env::var("PUBLIC_ASSET_BASE_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_default();
    let trimmed = assets_base.trim_end_matches('/');
    (
        format!("{trimmed}/storage/avatars/image/icon2.png"),
        format!("{trimmed}/storage/avatars/image/icon4.png"),
    )
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::{
        CustomerAuthRepository, CustomerAuthenticationService, device_limit, has_customer_api_ability,
        has_device_management_ability, is_demo_login_blocked, verify_password,
    };
    use crate::modules::authentication::contracts::AuthenticatedToken;

    #[test]
    fn general_customer_routes_require_the_unrestricted_sanctum_ability() {
        assert!(has_customer_api_ability(Some(r#"["*"]"#)));
        assert!(!has_customer_api_ability(Some(r#"["device-sessions:manage"]"#)));
        assert!(!has_customer_api_ability(Some(r#"["profile:read"]"#)));
        assert!(!has_customer_api_ability(Some("invalid")));
        assert!(!has_customer_api_ability(None));
    }

    #[test]
    fn device_management_requires_the_exact_scoped_sanctum_ability() {
        assert!(has_device_management_ability(Some(r#"["device-sessions:manage"]"#)));
        assert!(has_device_management_ability(Some(r#"["*"]"#)));
        assert!(!has_device_management_ability(Some(r#"["profile:read"]"#)));
        assert!(!has_device_management_ability(Some("invalid")));
        assert!(!has_device_management_ability(None));
    }

    struct DeviceFixture(Option<Option<i64>>);

    impl CustomerAuthRepository for DeviceFixture {
        async fn find_token_identity(
            &self,
            authorization: Option<&str>,
        ) -> laravel::Result<Option<AuthenticatedToken>> {
            assert_eq!(authorization, Some("Bearer fixture"));
            Ok(Some(AuthenticatedToken {
                token_id: 12,
                user_id: 34,
                abilities: Some(r#"["*"]"#.into()),
                name: "fixture".into(),
                customer_is_active: true,
            }))
        }

        async fn find_device_profile(&self, user_id: i64, token_id: i64) -> laravel::Result<Option<Option<i64>>> {
            assert_eq!((user_id, token_id), (34, 12));
            Ok(self.0)
        }
    }

    #[test]
    fn viewer_requires_a_device_but_allows_an_unselected_profile() {
        let runtime = tokio::runtime::Builder::new_current_thread().build().unwrap();
        runtime.block_on(async {
            for device in [None, Some(None), Some(Some(56))] {
                let service = CustomerAuthenticationService::new(DeviceFixture(device));
                let viewer = service.resolve_customer_viewer(Some("Bearer fixture")).await.unwrap();
                assert_eq!(viewer.map(|v| v.active_profile_id), device);
            }
        });
    }

    #[test]
    fn device_limit_reads_nested_subscription_snapshots() {
        let snapshot =
            json!([{ "group": [{ "slug": "device-limit", "limitation_value": true, "limit": { "value": 4 } }] }]);
        assert_eq!(device_limit(&snapshot.to_string()), Some(4));
        assert_eq!(
            device_limit("[{\"slug\":\"device-limit\",\"limitation_value\":false,\"limit\":3}]"),
            None
        );
    }

    #[test]
    fn password_verification_handles_php_bcrypt_and_rejects_malformed_hashes() {
        let bcrypt_hash = bcrypt::hash("secret", 4).expect("test bcrypt hash is generated");
        let php_bcrypt_hash = format!("$2y${}", &bcrypt_hash[4..]);
        assert!(verify_password("secret", &php_bcrypt_hash));
        assert!(!verify_password("wrong", &php_bcrypt_hash));
        assert!(!verify_password("secret", "not-a-password-hash"));
    }

    #[test]
    fn demo_login_policy_blocks_demo_accounts_only_when_disabled() {
        assert!(is_demo_login_blocked(false, "demo@swann.com", Some("user")));
        assert!(is_demo_login_blocked(false, "DEMO@SWANN.COM", Some("user")));
        assert!(is_demo_login_blocked(false, "user@example.org", Some("demo_admin")));
        assert!(!is_demo_login_blocked(true, "demo@swann.com", Some("demo_admin")));
        assert!(!is_demo_login_blocked(false, "amina@example.org", Some("user")));
    }
}
