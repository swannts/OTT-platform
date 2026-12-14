use laravel::config::Section;
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use uuid::Uuid;

use crate::config::firebase_auth::FirebaseAuth;
use crate::http::handlers::customer_login;

#[laravel::input]
#[derive(Default)]
struct SocialLoginInput {
    identity_token: Option<String>,
    login_type: Option<String>,
    email: Option<String>,
    mobile: Option<String>,
    first_name: Option<String>,
    last_name: Option<String>,
    device_name: Option<String>,
    platform: Option<String>,
}

#[derive(db::FromRow)]
struct SocialAccount {
    id: i64,
    login_type: Option<String>,
}

#[derive(db::FromRow)]
struct SocialRole {
    id: i64,
}

#[derive(Clone, Debug, PartialEq, Eq)]
struct VerifiedIdentity {
    email: Option<String>,
    phone: Option<String>,
}

/// Sign in with Firebase-verified Google, Apple, or phone credentials.
/// Client-supplied email/mobile fields are never treated as proof of identity.
pub async fn login(config: Section<FirebaseAuth>, request: Request) -> laravel::Result<Response> {
    let input: SocialLoginInput = request.parse()?;
    let Some(identity_token) = input
        .identity_token
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty() && value.len() <= 8192)
    else {
        return Ok(validation("identity_token", "A Firebase identity token is required."));
    };
    let Some(login_type) = input.login_type.as_deref().map(str::trim) else {
        return Ok(validation("login_type", "The login type is required."));
    };
    if !matches!(login_type, "google" | "apple" | "otp") {
        return Ok(validation("login_type", "The selected login type is invalid."));
    }
    let Some(api_key) = config
        .web_api_key
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
    else {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "Firebase identity verification is not configured.",
        ));
    };
    let identity = match verify_firebase_identity(identity_token, api_key, login_type).await {
        Ok(Some(identity)) => identity,
        Ok(None) => {
            return Ok(error(
                StatusCode::UNAUTHORIZED,
                "The Firebase identity token is invalid or expired.",
            ));
        }
        Err(_) => {
            return Ok(error(
                StatusCode::BAD_GATEWAY,
                "Firebase identity verification is unavailable.",
            ));
        }
    };
    let account_key = match login_type {
        "google" | "apple" => {
            let Some(email) = identity.email.as_deref().filter(|value| !value.trim().is_empty()) else {
                return Ok(error(
                    StatusCode::UNAUTHORIZED,
                    "The verified Firebase account has no email.",
                ));
            };
            if input
                .email
                .as_deref()
                .is_some_and(|submitted| !submitted.trim().eq_ignore_ascii_case(email))
            {
                return Ok(error(
                    StatusCode::UNAUTHORIZED,
                    "The submitted email does not match the verified account.",
                ));
            }
            AccountKey::Email(email.to_owned())
        }
        "otp" => {
            let Some(phone) = identity.phone.as_deref().filter(|value| !value.trim().is_empty()) else {
                return Ok(error(
                    StatusCode::UNAUTHORIZED,
                    "The verified Firebase account has no phone number.",
                ));
            };
            if input.mobile.as_deref().is_some_and(|mobile| mobile.trim() != phone) {
                return Ok(error(
                    StatusCode::UNAUTHORIZED,
                    "The submitted mobile number does not match the verified account.",
                ));
            }
            AccountKey::Mobile(phone.to_owned())
        }
        _ => unreachable!("login_type was validated above"),
    };

    let account: Option<SocialAccount> = match &account_key {
        AccountKey::Email(email) => {
            db::table("users")
                .select(["id", "login_type"])
                .filter(col("email").eq(email))
                .filter(col("deleted_at").is_null())
                .first()
                .await?
        }
        AccountKey::Mobile(mobile) => {
            db::table("users")
                .select(["id", "login_type"])
                .filter(col("mobile").eq(mobile))
                .filter(col("deleted_at").is_null())
                .first()
                .await?
        }
    };

    let user_id = if let Some(account) = account {
        if account.login_type.as_deref() != Some(login_type) {
            return Ok(error(
                StatusCode::CONFLICT,
                "This account is registered with a different login method.",
            ));
        }
        account.id
    } else {
        match (&account_key, login_type) {
            (AccountKey::Mobile(_), "otp") => {
                return Ok((
                    StatusCode::NOT_FOUND,
                    Json(json!({"status":false,"message":{"status":true,"is_user_exist":false}})),
                )
                    .into_response());
            }
            (AccountKey::Email(email), "google" | "apple") => {
                if !std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty()) {
                    return Ok(error(
                        StatusCode::SERVICE_UNAVAILABLE,
                        "Customer API write database is not configured.",
                    ));
                }
                let deleted: Option<SocialAccount> = db::table("users")
                    .select(["id", "login_type"])
                    .filter(col("email").eq(email))
                    .filter(col("deleted_at").is_not_null())
                    .first()
                    .await?;
                if deleted.is_some() {
                    return Ok(error(StatusCode::CONFLICT, "This account is not available."));
                }
                create_social_account(
                    email,
                    identity.phone.as_deref(),
                    login_type,
                    input.first_name.as_deref(),
                    input.last_name.as_deref(),
                )
                .await?
            }
            _ => {
                return Ok(error(
                    StatusCode::UNAUTHORIZED,
                    "The social account could not be verified.",
                ));
            }
        }
    };

    let device_name = input
        .device_name
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .unwrap_or("OTT device");
    let platform = input
        .platform
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .unwrap_or("unknown");
    customer_login::complete_tv_login(user_id, &Uuid::new_v4().to_string(), device_name, platform).await
}

#[derive(Clone, Debug)]
enum AccountKey {
    Email(String),
    Mobile(String),
}

async fn verify_firebase_identity(
    token: &str,
    api_key: &str,
    login_type: &str,
) -> Result<Option<VerifiedIdentity>, reqwest::Error> {
    let response = reqwest::Client::builder()
        .timeout(std::time::Duration::from_secs(8))
        .build()?
        .post("https://identitytoolkit.googleapis.com/v1/accounts:lookup")
        .query(&[("key", api_key)])
        .json(&json!({"idToken": token}))
        .send()
        .await?;
    if !response.status().is_success() {
        return Ok(None);
    }
    let data: Value = response.json().await?;
    let Some(user) = data
        .get("users")
        .and_then(Value::as_array)
        .and_then(|users| users.first())
    else {
        return Ok(None);
    };
    Ok(Some(identity_from_firebase_user(user, login_type)))
}

fn identity_from_firebase_user(user: &Value, login_type: &str) -> VerifiedIdentity {
    let providers = user
        .get("providerUserInfo")
        .and_then(Value::as_array)
        .into_iter()
        .flatten()
        .filter_map(|provider| provider.get("providerId").and_then(Value::as_str))
        .collect::<Vec<_>>();
    let expected_provider = match login_type {
        "google" => "google.com",
        "apple" => "apple.com",
        _ => "",
    };
    let email = user
        .get("email")
        .and_then(Value::as_str)
        .filter(|_| user.get("emailVerified").and_then(Value::as_bool) == Some(true))
        .map(str::to_owned)
        .filter(|_| providers.contains(&expected_provider));
    let phone = user
        .get("phoneNumber")
        .and_then(Value::as_str)
        .map(str::to_owned)
        .filter(|_| login_type == "otp" && providers.contains(&"phone"));
    VerifiedIdentity { email, phone }
}

async fn create_social_account(
    email: &str,
    mobile: Option<&str>,
    login_type: &str,
    first_name: Option<&str>,
    last_name: Option<&str>,
) -> laravel::Result<i64> {
    if !std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty()) {
        return Err(laravel::Error::msg("Customer API write database is not configured."));
    }
    let fallback_first_name = email.split('@').next().unwrap_or("Customer");
    let first_name = first_name
        .map(str::trim)
        .filter(|value| !value.is_empty() && value.chars().count() <= 191)
        .unwrap_or(fallback_first_name);
    let last_name = last_name
        .map(str::trim)
        .filter(|value| value.chars().count() <= 191)
        .unwrap_or("");
    let full_name = format!("{first_name} {last_name}").trim().to_owned();
    let password = laravel::str::random(48);
    let password_hash = tokio::task::spawn_blocking(move || bcrypt::hash(password, 12))
        .await
        .map_err(|_| laravel::Error::msg("Social account password hashing task failed"))?
        .map_err(|_| laravel::Error::msg("Social account password hashing failed"))?;
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let assets_base = std::env::var("PUBLIC_ASSET_BASE_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_default();
    let profile_avatar = format!("{}/storage/avatars/image/icon2.png", assets_base.trim_end_matches('/'));
    let kid_avatar = format!("{}/storage/avatars/image/icon4.png", assets_base.trim_end_matches('/'));

    db::transaction(async |_| {
        let role: Option<SocialRole> = db::table("roles")
            .select(["id"])
            .filter(col("name").eq("user"))
            .filter(col("guard_name").eq("web"))
            .first()
            .await?;
        let role_id = match role {
            Some(role) => role.id,
            None => {
                db::table("roles")
                    .insert_get_id(
                        db::values! {
                            name: "user", title: "user", guard_name: "web", is_fixed: false,
                            created_at: now.clone(), updated_at: now.clone(),
                        },
                        "id",
                    )
                    .await?
            }
        };
        let user_id = db::table("users")
            .insert_get_id(
                db::values! {
                    first_name: first_name.to_owned(), last_name: last_name.to_owned(),
                    name: full_name.clone(), email: email.to_owned(), mobile: mobile.map(str::to_owned),
                    password: password_hash.clone(), user_type: "user", login_type: login_type.to_owned(),
                    email_verified_at: now.clone(), created_at: now.clone(), updated_at: now.clone(),
                },
                "id",
            )
            .await?;
        db::table("model_has_roles")
            .insert(db::values! { role_id: role_id, model_type: "App\\Models\\User", model_id: user_id })
            .await?;
        let profile_id = db::table("user_multi_profiles")
            .insert_get_id(
                db::values! {
                    user_id: user_id, name: first_name.to_owned(), avatar: profile_avatar,
                    is_child_profile: 0, created_at: now.clone(), updated_at: now.clone(),
                },
                "id",
            )
            .await?;
        db::table("user_multi_profiles")
            .insert(db::values! {
                user_id: user_id, name: "Kids", avatar: kid_avatar,
                is_child_profile: 1, created_at: now.clone(), updated_at: now.clone(),
            })
            .await?;
        Ok((user_id, profile_id))
    })
    .await
    .map(|(user_id, _)| user_id)
}

fn validation(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({"status":false,"message":message,"errors":{field:[message]}})),
    )
        .into_response()
}

fn error(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({"status":false,"message":message,"code":status.as_u16()})),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::identity_from_firebase_user;
    use serde_json::json;

    #[test]
    fn email_identity_requires_a_verified_matching_provider() {
        let user = json!({
            "email": "verified@example.com",
            "emailVerified": true,
            "providerUserInfo": [{"providerId":"google.com"}]
        });
        assert_eq!(
            identity_from_firebase_user(&user, "google").email.as_deref(),
            Some("verified@example.com")
        );
        assert_eq!(identity_from_firebase_user(&user, "apple").email, None);
        let unverified = json!({
            "email": "verified@example.com",
            "emailVerified": false,
            "providerUserInfo": [{"providerId":"google.com"}]
        });
        assert_eq!(identity_from_firebase_user(&unverified, "google").email, None);
    }

    #[test]
    fn phone_identity_is_only_accepted_for_firebase_phone_login() {
        let user = json!({
            "phoneNumber": "+8801712345678",
            "providerUserInfo": [{"providerId":"phone"}]
        });
        assert_eq!(
            identity_from_firebase_user(&user, "otp").phone.as_deref(),
            Some("+8801712345678")
        );
        assert_eq!(identity_from_firebase_user(&user, "google").phone, None);
    }
}
