use laravel::db::{self, col};
#[derive(db::FromRow)]
struct SettingRecord {
    name: String,
    val: Option<String>,
}

pub(super) struct BunnyPlaybackSettings {
    pub(super) enabled: bool,
    pub(super) host: Option<String>,
    pub(super) token_key: Option<String>,
    pub(super) ttl: i64,
}

pub(super) async fn bunny_playback_settings() -> laravel::Result<BunnyPlaybackSettings> {
    let rows: Vec<SettingRecord> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in([
            "bunny_enabled",
            "bunny_cdn_hostname",
            "bunny_token_auth_key",
            "bunny_playback_token_ttl",
        ]))
        .get()
        .await?;
    let values: std::collections::HashMap<String, Option<String>> =
        rows.into_iter().map(|row| (row.name, row.val)).collect();
    let env_or_setting = |key: &str, env_key: &str| {
        values
            .get(key)
            .and_then(|value| value.clone())
            .filter(|value| !value.trim().is_empty())
            .or_else(|| std::env::var(env_key).ok().filter(|value| !value.trim().is_empty()))
    };
    let enabled = env_or_setting("bunny_enabled", "BUNNY_STREAM_ENABLED")
        .as_deref()
        .is_some_and(is_enabled_value);
    let host = env_or_setting("bunny_cdn_hostname", "BUNNY_STREAM_CDN_HOSTNAME")
        .or_else(|| std::env::var("BUNNY_CDN_HOSTNAME").ok());
    let token_key = if let Some(encrypted) = values
        .get("bunny_token_auth_key")
        .and_then(|value| value.as_deref())
        .filter(|value| !value.trim().is_empty())
    {
        std::env::var("APP_KEY")
            .ok()
            .and_then(|app_key| crate::config::laravel_encryption::decrypt_string(encrypted, &app_key).ok())
    } else {
        std::env::var("BUNNY_STREAM_TOKEN_AUTH_KEY")
            .ok()
            .filter(|value| !value.trim().is_empty())
    };
    let ttl = env_or_setting("bunny_playback_token_ttl", "BUNNY_STREAM_PLAYBACK_TOKEN_TTL")
        .and_then(|value| value.parse::<i64>().ok())
        .unwrap_or(300);
    Ok(BunnyPlaybackSettings {
        enabled,
        host,
        token_key,
        ttl,
    })
}

pub(crate) async fn bunny_is_configured() -> laravel::Result<bool> {
    let settings = bunny_playback_settings().await?;
    Ok(settings.enabled
        && settings.host.as_deref().is_some_and(valid_bunny_host)
        && settings.token_key.as_deref().is_some_and(|key| !key.trim().is_empty()))
}

fn is_enabled_value(value: &str) -> bool {
    matches!(value.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes" | "on")
}

pub(super) fn valid_bunny_host(host: &str) -> bool {
    !host.is_empty()
        && host.len() <= 253
        && !host.contains("..")
        && host
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'.' | b'-'))
}
