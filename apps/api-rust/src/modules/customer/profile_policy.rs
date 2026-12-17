use serde::Serialize;
use serde_json::Value;

use super::profile_repository::ProfileRecord;
use super::security_service::verify_pin_value;

#[derive(Serialize)]
pub(crate) struct ProfileItem {
    pub(crate) id: i64,
    pub(crate) user_id: i64,
    pub(crate) name: String,
    pub(crate) avatar: Option<String>,
    pub(crate) is_active: i64,
    pub(crate) is_child_profile: i64,
    pub(crate) is_protected_profile: i64,
}

#[derive(Debug, PartialEq, Eq)]
pub(crate) enum PinSwitchDecision {
    Allowed { needs_hash_upgrade: bool },
    PinRequiredOrInvalid,
}

/// Build the mobile/web-compatible profile payload with server-derived active and protection flags.
pub(crate) fn make_profile_item(
    profile: ProfileRecord,
    active_profile_id: Option<i64>,
    parental_lock_enabled: bool,
) -> ProfileItem {
    let is_child_profile = profile.is_child_profile.unwrap_or(0);
    ProfileItem {
        id: profile.id,
        user_id: profile.user_id,
        name: profile.name,
        avatar: profile_avatar_url(
            profile.avatar,
            std::env::var("PUBLIC_ASSET_BASE_URL")
                .or_else(|_| std::env::var("APP_URL"))
                .ok()
                .as_deref(),
        ),
        is_active: i64::from(active_profile_id == Some(profile.id)),
        is_child_profile,
        is_protected_profile: i64::from(requires_parental_pin(is_child_profile != 0, parental_lock_enabled)),
    }
}

/// Adult (non-child) profiles require a parental PIN when the account's parental lock is enabled.
pub(crate) fn requires_parental_pin(is_child_profile: bool, parental_lock_enabled: bool) -> bool {
    !is_child_profile && parental_lock_enabled
}

/// Evaluate whether switching to a target profile is authorized under parental lock rules.
pub(crate) fn evaluate_profile_switch_pin(
    is_child_profile: bool,
    parental_lock_enabled: bool,
    supplied_pin: Option<&str>,
    pin_hash: Option<&str>,
    legacy_pin: Option<&str>,
) -> PinSwitchDecision {
    if !requires_parental_pin(is_child_profile, parental_lock_enabled) {
        return PinSwitchDecision::Allowed {
            needs_hash_upgrade: false,
        };
    }
    let Some(pin_value) = supplied_pin else {
        return PinSwitchDecision::PinRequiredOrInvalid;
    };
    let stored = pin_hash.or(legacy_pin).unwrap_or("");
    if !verify_pin_value(pin_value, stored) {
        return PinSwitchDecision::PinRequiredOrInvalid;
    }
    PinSwitchDecision::Allowed {
        needs_hash_upgrade: pin_hash.is_none(),
    }
}

/// Every account must retain at least one parent profile when converting an existing profile to a child profile.
pub(crate) fn can_convert_to_child_profile(total_profile_count: u64, other_parent_count: u64) -> bool {
    total_profile_count > 1 && other_parent_count > 0
}

/// Every account must retain at least one parent profile when deleting a profile.
pub(crate) fn can_delete_profile(is_child_profile: bool, other_parent_count: u64) -> bool {
    is_child_profile || other_parent_count > 0
}

/// Resolve the maximum allowed profile count for an account based on subscription status and plan snapshot.
pub(crate) fn effective_max_profiles(is_subscribed: bool, active_plan_limit: Option<i64>) -> u64 {
    let limit = if is_subscribed {
        active_plan_limit.unwrap_or(1)
    } else {
        1
    };
    u64::try_from(limit).unwrap_or(1)
}

/// Determine whether creating a new profile is allowed under the account's profile limit.
pub(crate) fn can_create_profile(
    current_profile_count: u64,
    is_subscribed: bool,
    active_plan_limit: Option<i64>,
) -> bool {
    current_profile_count < effective_max_profiles(is_subscribed, active_plan_limit)
}

/// Extract the enabled `profile-limit` value from a serialized subscription plan snapshot.
pub(crate) fn profile_limit_from_snapshot(snapshot: &Value) -> Option<i64> {
    match snapshot {
        Value::Array(items) => items.iter().find_map(profile_limit_from_snapshot),
        Value::Object(item) => {
            if item.get("slug").and_then(Value::as_str) == Some("profile-limit") {
                let enabled = item
                    .get("limitation_value")
                    .or_else(|| item.get("enabled"))
                    .is_some_and(json_truthy);
                if !enabled {
                    return None;
                }
                let limit = item.get("limit")?;
                let raw_limit = limit.get("value").unwrap_or(limit);
                return raw_limit
                    .as_i64()
                    .or_else(|| raw_limit.as_str()?.parse::<i64>().ok())
                    .filter(|value| *value >= 1);
            }
            item.values().find_map(profile_limit_from_snapshot)
        }
        _ => None,
    }
}

pub(crate) fn parse_child_flag(value: &Value) -> Result<bool, ()> {
    match value {
        Value::Bool(value) => Ok(*value),
        Value::Number(value) if value.as_i64() == Some(0) => Ok(false),
        Value::Number(value) if value.as_i64() == Some(1) => Ok(true),
        Value::String(value) if matches!(value.trim(), "0" | "false") => Ok(false),
        Value::String(value) if matches!(value.trim(), "1" | "true") => Ok(true),
        _ => Err(()),
    }
}

pub(crate) fn parse_profile_id(value: Option<&Value>) -> Option<i64> {
    value
        .and_then(|value| {
            value
                .as_i64()
                .or_else(|| value.as_str().and_then(|raw| raw.parse::<i64>().ok()))
        })
        .filter(|id| *id > 0)
}

pub(crate) fn parse_pin(value: &Value) -> Result<String, ()> {
    let Value::Array(digits) = value else {
        return Err(());
    };
    if digits.len() > 8 {
        return Err(());
    }
    digits
        .iter()
        .map(|digit| match digit {
            Value::Number(number) if (0..=9).contains(&number.as_i64().unwrap_or(-1)) => Ok(number.to_string()),
            Value::String(value) if value.len() == 1 && value.as_bytes()[0].is_ascii_digit() => Ok(value.clone()),
            _ => Err(()),
        })
        .collect::<Result<String, ()>>()
}

pub(crate) fn asset_base_url() -> String {
    std::env::var("PUBLIC_ASSET_BASE_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_default()
}

pub(crate) fn default_avatar_url() -> String {
    format!(
        "{}/storage/avatars/image/icon2.png",
        asset_base_url().trim_end_matches('/')
    )
}

pub(crate) fn uploaded_avatar_url(stored_path: &str) -> String {
    format!("{}/storage/{}", asset_base_url().trim_end_matches('/'), stored_path)
}

pub(crate) fn is_allowed_avatar_url(value: &str) -> bool {
    let Ok(url) = reqwest::Url::parse(value) else {
        return !value.starts_with("//") && !value.contains('\\');
    };
    if !matches!(url.scheme(), "http" | "https") {
        return false;
    }
    let Ok(app_url) = reqwest::Url::parse(&asset_base_url()) else {
        return false;
    };
    url.host_str() == app_url.host_str()
}

pub(crate) fn profile_avatar_url(raw: Option<String>, app_url: Option<&str>) -> Option<String> {
    let raw = raw?.trim().to_owned();
    if raw.is_empty() {
        return None;
    }
    if raw.starts_with("https://") || raw.starts_with("http://") {
        return Some(raw);
    }
    if raw.contains('\\') || raw.split('/').any(|segment| matches!(segment, "." | "..")) {
        return None;
    }

    let file_name = raw.rsplit('/').next()?;
    if file_name.is_empty() {
        return None;
    }

    let app_url = app_url?;
    Some(format!(
        "{}/storage/avatars/{}",
        app_url.trim_end_matches('/'),
        file_name
    ))
}

fn json_truthy(value: &Value) -> bool {
    match value {
        Value::Bool(value) => *value,
        Value::Number(value) => value.as_i64().is_some_and(|value| value != 0),
        Value::String(value) => !value.is_empty() && value != "0",
        _ => false,
    }
}

#[cfg(test)]
mod tests {
    use super::{
        PinSwitchDecision, ProfileItem, can_convert_to_child_profile, can_create_profile, can_delete_profile,
        evaluate_profile_switch_pin, parse_child_flag, parse_pin, profile_avatar_url, profile_limit_from_snapshot,
    };
    use crate::modules::customer::security_service::verify_pin_value;
    use serde_json::json;

    #[test]
    fn profile_response_keeps_the_mobile_integer_flags_and_hides_parent_lock_for_child_profiles() {
        let profile = ProfileItem {
            id: 4,
            user_id: 9,
            name: "Family".to_owned(),
            avatar: None,
            is_active: 1,
            is_child_profile: 1,
            is_protected_profile: 0,
        };
        let value = serde_json::to_value(profile).expect("profile serializes");
        assert_eq!(value["is_active"], 1);
        assert_eq!(value["is_child_profile"], 1);
        assert_eq!(value["is_protected_profile"], 0);
    }

    #[test]
    fn avatar_urls_preserve_absolute_urls_and_map_local_avatar_paths() {
        assert_eq!(
            profile_avatar_url(Some("https://cdn.example/avatar.png".to_owned()), None),
            Some("https://cdn.example/avatar.png".to_owned())
        );
        assert_eq!(
            profile_avatar_url(Some("avatars/avatar.png".to_owned()), Some("https://noor.example")),
            Some("https://noor.example/storage/avatars/avatar.png".to_owned())
        );
        assert_eq!(
            profile_avatar_url(Some("../avatar.png".to_owned()), Some("https://noor.example")),
            None
        );
    }

    #[test]
    fn child_profile_flags_accept_json_and_multipart_boolean_shapes() {
        assert_eq!(parse_child_flag(&json!(true)), Ok(true));
        assert_eq!(parse_child_flag(&json!(0)), Ok(false));
        assert_eq!(parse_child_flag(&json!("1")), Ok(true));
        assert_eq!(parse_child_flag(&json!("invalid")), Err(()));
    }

    #[test]
    fn subscription_profile_limit_reads_enabled_nested_plan_snapshot() {
        let snapshot = json!([
            { "slug": "device-limit", "limitation_value": 1, "limit": { "value": "4" } },
            { "slug": "profile-limit", "limitation_value": 1, "limit": { "value": "5" } },
        ]);
        assert_eq!(profile_limit_from_snapshot(&snapshot), Some(5));
        let disabled = json!({ "slug": "profile-limit", "limitation_value": 0, "limit": { "value": "5" } });
        assert_eq!(profile_limit_from_snapshot(&disabled), None);
    }

    #[test]
    fn profile_pin_accepts_digit_arrays_and_verifies_legacy_and_hashed_values() {
        assert_eq!(parse_pin(&json!([1, "2", 3, "4"])), Ok("1234".to_owned()));
        assert!(parse_pin(&json!("1234")).is_err());
        assert!(parse_pin(&json!(["12"])).is_err());
        assert!(verify_pin_value("1234", "1234"));
        assert!(!verify_pin_value("", ""));
        assert!(!verify_pin_value("1235", "1234"));

        let hash = bcrypt::hash("1234", 4).expect("test PIN hash");
        assert!(verify_pin_value("1234", &hash));
        assert!(verify_pin_value("1234", &hash.replacen("$2b$", "$2y$", 1)));
        assert!(!verify_pin_value("1235", &hash));

        use argon2::password_hash::{PasswordHasher, SaltString};
        use argon2::{Algorithm, Argon2, Params, Version};
        let salt = SaltString::from_b64("MTIzNDU2Nzg5MDEyMzQ1Ng").expect("static salt");
        for algorithm in [Algorithm::Argon2i, Algorithm::Argon2id] {
            let params = Params::new(32, 1, 1, None).expect("test parameters");
            let argon = Argon2::new(algorithm, Version::V0x13, params);
            let hash = argon
                .hash_password("1234".as_bytes(), &salt)
                .expect("test Argon2 PIN hash")
                .to_string();
            assert!(verify_pin_value("1234", &hash));
            assert!(!verify_pin_value("1235", &hash));
        }
    }

    #[test]
    fn profile_policy_enforces_parent_profile_and_limit_invariants() {
        assert!(!can_convert_to_child_profile(1, 0));
        assert!(!can_convert_to_child_profile(2, 0));
        assert!(can_convert_to_child_profile(2, 1));

        assert!(can_delete_profile(true, 0));
        assert!(!can_delete_profile(false, 0));
        assert!(can_delete_profile(false, 1));

        assert!(can_create_profile(0, false, Some(5)));
        assert!(!can_create_profile(1, false, Some(5)));
        assert!(can_create_profile(2, true, Some(3)));
        assert!(!can_create_profile(3, true, Some(3)));
    }

    #[test]
    fn profile_switch_policy_enforces_pin_only_for_locked_parent_profiles() {
        assert_eq!(
            evaluate_profile_switch_pin(true, true, None, None, Some("1234")),
            PinSwitchDecision::Allowed {
                needs_hash_upgrade: false,
            }
        );
        assert_eq!(
            evaluate_profile_switch_pin(false, true, None, None, Some("1234")),
            PinSwitchDecision::PinRequiredOrInvalid
        );
        assert_eq!(
            evaluate_profile_switch_pin(false, true, Some("1234"), None, Some("1234")),
            PinSwitchDecision::Allowed {
                needs_hash_upgrade: true,
            }
        );
        let hash = bcrypt::hash("1234", 4).expect("test PIN hash");
        assert_eq!(
            evaluate_profile_switch_pin(false, true, Some("1234"), Some(&hash), None),
            PinSwitchDecision::Allowed {
                needs_hash_upgrade: false,
            }
        );
    }
}
