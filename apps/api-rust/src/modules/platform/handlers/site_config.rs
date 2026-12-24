use std::collections::{HashMap, HashSet};

use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

use crate::http::assets::public_asset_url;

const BRANDING_SETTING_KEYS: [&str; 6] = [
    "app_name",
    "user_app_name",
    "short_description",
    "inquriy_email",
    "helpline_number",
    "copyright_text",
];
const APP_CONFIG_SETTING_KEYS: [&str; 47] = [
    "app_name",
    "footer_text",
    "primary",
    "onesignal_app_id",
    "onesignal_channel_id",
    "helpline_number",
    "copyright",
    "inquriy_email",
    "customer_app_play_store",
    "customer_app_app_store",
    "isForceUpdate",
    "version_code",
    "android_minimum_required_version",
    "android_latest_version",
    "ios_minimum_required_version",
    "ios_latest_version",
    "android_tv_minimum_required_version",
    "android_tv_latest_version",
    "ios_banner_id",
    "banner_ad_id",
    "android_url",
    "ios_url",
    "android_tv_url",
    "is_google_login",
    "is_apple_login",
    "is_otp_login",
    "site_description",
    "is_social_login",
    "movie",
    "livetv",
    "tvshow",
    "video",
    "mini_logo",
    "dark_logo",
    "favicon",
    "loader_gif",
    "default_date_format",
    "default_time_format",
    "default_time_zone",
    "force_update",
    "mobile_app",
    "tv_app",
    "demo_login",
    "forward_seconds",
    "backward_seconds",
    "maintenance_mode",
    "maintenance_message",
];
const RUNTIME_SETTING_KEYS: [&str; 15] = [
    "maintenance_mode",
    "maintenance_message",
    "branding_logo_url",
    "branding_favicon_url",
    "branding_primary_color",
    "default_currency",
    "support_email",
    "seo_title",
    "seo_description",
    "mobile_min_version",
    "tv_min_version",
    "mobile_app_store_url",
    "tv_app_store_url",
    "site_description",
    "app_name",
];

fn non_empty_env(name: &str) -> Option<String> {
    std::env::var(name)
        .ok()
        .map(|value| value.trim().to_owned())
        .filter(|value| !value.is_empty())
}

fn default_brand_name() -> String {
    non_empty_env("APP_BRAND_NAME")
        .or_else(|| non_empty_env("APP_NAME"))
        .unwrap_or_default()
}

fn default_canonical_url() -> String {
    non_empty_env("APP_CANONICAL_URL")
        .or_else(|| non_empty_env("FRONTEND_URL"))
        .map(|url| url.trim_end_matches('/').to_owned())
        .unwrap_or_default()
}

fn default_seo_description() -> String {
    if let Some(description) = non_empty_env("APP_SEO_DESCRIPTION") {
        return description;
    }
    let brand = default_brand_name();
    if brand.is_empty() {
        String::new()
    } else {
        format!(
            "Stream exclusive Islamic series, documentaries, live sacred broadcasts from Makkah and Madinah, and spiritual lectures on {brand}."
        )
    }
}

const DEFAULT_SEO_TITLE: &str = "NOOR - Islamic Video Streaming & Live TV";
const DEFAULT_SEO_KEYWORDS: &str =
    "Islamic movie,Halal cinema,Makkah live TV,Madinah live TV,Islamic streaming,NOOR Cinema";

#[derive(db::FromRow)]
struct SettingRow {
    name: String,
    val: Option<String>,
}

#[derive(db::FromRow)]
struct SeoRecord {
    meta_title: Option<String>,
    short_description: Option<String>,
    meta_keywords: Option<String>,
    seo_image: Option<String>,
    canonical_url: Option<String>,
    google_site_verification: Option<String>,
}

#[derive(db::FromRow)]
struct CurrencyRecord {
    currency_name: Option<String>,
    currency_symbol: Option<String>,
    currency_code: Option<String>,
    currency_position: Option<String>,
    no_of_decimal: Option<i64>,
    thousand_separator: Option<String>,
    decimal_separator: Option<String>,
}

#[derive(db::FromRow, Serialize)]
struct TaxItem {
    id: i64,
    title: Option<String>,
    #[serde(rename = "type")]
    tax_type: Option<String>,
    value: Option<f64>,
    status: Option<i64>,
}

#[derive(db::FromRow)]
struct MobileSettingRow {
    slug: String,
    value: Option<String>,
}

#[derive(db::FromRow)]
struct PlanFeatureRow {
    slug: String,
    status: Option<i64>,
}

#[derive(db::FromRow)]
struct FeatureFlagRow {
    flag_key: String,
    is_enabled: i64,
}

#[derive(db::FromRow)]
struct TranslationRow {
    translation_key: String,
    translation_value: String,
}

#[derive(Serialize)]
struct BrandingData {
    platform_name: String,
    business_name: String,
    description: Option<String>,
    support_email: Option<String>,
    support_phone: Option<String>,
    copyright_text: Option<String>,
}

#[derive(Serialize)]
struct SeoData {
    meta_title: Option<String>,
    meta_description: Option<String>,
    meta_keywords: Vec<String>,
    seo_image: Option<String>,
    canonical_url: Option<String>,
    google_site_verification: Option<String>,
}

pub async fn branding() -> laravel::Result<Json<serde_json::Value>> {
    let rows: Vec<SettingRow> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(BRANDING_SETTING_KEYS))
        .get()
        .await?;

    let settings: HashMap<String, Option<String>> = rows.into_iter().map(|row| (row.name, row.val)).collect();

    Ok(Json(serde_json::json!({
        "success": true,
        "data": build_branding(&settings),
        "meta": { "request_id": serde_json::Value::Null },
    })))
}

pub async fn seo_settings() -> laravel::Result<Json<serde_json::Value>> {
    let seo: Option<SeoRecord> = db::table("seo")
        .select([
            "meta_title",
            "short_description",
            "meta_keywords",
            "seo_image",
            "canonical_url",
            "google_site_verification",
        ])
        .order_by(col("id").asc())
        .first()
        .await?;

    let data = if let Some(record) = seo {
        build_seo_data(record)
    } else {
        let rows: Vec<SettingRow> = db::table("settings")
            .select(["name", "val"])
            .filter(col("name").is_in(["app_name", "site_description"]))
            .get()
            .await?;
        let settings: HashMap<String, Option<String>> = rows.into_iter().map(|row| (row.name, row.val)).collect();

        build_default_seo_data(&settings)
    };

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "SEO settings retrieved successfully",
        "data": data,
    })))
}

pub async fn app_configuration(request: Request) -> laravel::Result<Json<serde_json::Value>> {
    let settings: Vec<SettingRow> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(APP_CONFIG_SETTING_KEYS))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    let settings: HashMap<String, Option<String>> = settings.into_iter().map(|row| (row.name, row.val)).collect();

    let currency: Option<CurrencyRecord> = db::table("currencies")
        .select([
            "currency_name",
            "currency_symbol",
            "currency_code",
            "currency_position",
            "no_of_decimal",
            "thousand_separator",
            "decimal_separator",
        ])
        .filter(col("is_primary").eq(1))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;

    let taxes: Vec<TaxItem> = db::table("taxes")
        .select(["id", "title", "type", "value", "status"])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .limit(50)
        .get()
        .await?;

    let mobile_settings: Vec<MobileSettingRow> = db::table("mobile_settings")
        .select(["slug", "value"])
        .filter(col("slug").is_in(["banner", "rate-our-app", "continue-watching"]))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    let mobile_settings: HashMap<String, Option<String>> =
        mobile_settings.into_iter().map(|row| (row.slug, row.value)).collect();

    let features: Vec<PlanFeatureRow> = db::table("planlimitation")
        .select(["slug", "status"])
        .filter(col("slug").is_in(["video-cast", "download-status"]))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    let features: HashMap<String, Option<i64>> = features.into_iter().map(|row| (row.slug, row.status)).collect();

    let locale = request
        .header("app-locale")
        .or_else(|| request.header("accept-language"))
        .unwrap_or("en")
        .split(',')
        .next()
        .unwrap_or("en")
        .trim()
        .split(['-', '_'])
        .next()
        .unwrap_or("en");

    let currency = currency.map(|row| {
        serde_json::json!({
            "currency_name": row.currency_name,
            "currency_symbol": row.currency_symbol,
            "currency_code": row.currency_code,
            "currency_position": row.currency_position,
            "no_of_decimal": row.no_of_decimal,
            "thousand_separator": row.thousand_separator,
            "decimal_separator": row.decimal_separator,
        })
    });
    let value = |name: &str| settings.get(name).and_then(|value| value.clone());
    let integer = |name: &str| value(name).and_then(|value| value.parse::<i64>().ok()).unwrap_or(0);
    let mobile_app = if settings.contains_key("mobile_app") {
        Some(serde_json::json!({
            "android": {
                "minimum_required_version": value("android_minimum_required_version"),
                "latest_version": value("android_latest_version"),
            },
            "ios": {
                "minimum_required_version": value("ios_minimum_required_version"),
                "latest_version": value("ios_latest_version"),
            }
        }))
    } else {
        None
    };
    let tv_app = if settings.contains_key("tv_app") {
        Some(serde_json::json!({
            "android_tv": {
                "minimum_required_version": value("android_tv_minimum_required_version"),
                "latest_version": value("android_tv_latest_version"),
            }
        }))
    } else {
        None
    };
    let feature_flag_rows: Vec<FeatureFlagRow> = db::table("platform_feature_flags")
        .select(["flag_key", "is_enabled"])
        .order_by(col("flag_key").asc())
        .limit(250)
        .get()
        .await?;
    let feature_flags: HashMap<String, i64> = feature_flag_rows
        .into_iter()
        .map(|row| (row.flag_key, row.is_enabled))
        .collect();
    let translation_rows: Vec<TranslationRow> = db::table("platform_translation_overrides")
        .select(["translation_key", "translation_value"])
        .filter(col("locale").eq(if locale == "bn" { "bn" } else { "en" }))
        .order_by(col("translation_key").asc())
        .limit(1000)
        .get()
        .await?;
    let translations: HashMap<String, String> = translation_rows
        .into_iter()
        .map(|row| (row.translation_key, row.translation_value))
        .collect();

    let mut response = serde_json::json!({
        "status": true,
        "tax": taxes,
        "currency": currency,
        "google_login_status": integer("is_google_login"),
        "apple_login_status": integer("is_apple_login"),
        "otp_login_status": integer("is_otp_login"),
        "site_description": value("site_description"),
        "enable_social_login": if integer("is_social_login") == 1 { 1 } else { 0 },
        "application_language": locale,
        "enable_movie": integer("movie"),
        "enable_livetv": integer("livetv"),
        "enable_tvshow": integer("tvshow"),
        "enable_video": integer("video"),
        "enable_ads": mobile_settings.get("banner").and_then(|v| v.as_deref()).and_then(|v| v.parse::<i64>().ok()).unwrap_or(0),
        "continue_watch": mobile_settings.get("continue-watching").and_then(|v| v.as_deref()).and_then(|v| v.parse::<i64>().ok()).unwrap_or(0),
        "enable_rate_us": mobile_settings.get("rate-our-app").and_then(|v| v.as_deref()).and_then(|v| v.parse::<i64>().ok()).unwrap_or(0),
        "is_login": 0,
        "is_casting_available": features.get("video-cast").copied().flatten().unwrap_or(0),
        "is_download_available": features.get("download-status").copied().flatten().unwrap_or(0),
        "application_url": {
            "mobile_app": { "playstore_url": value("android_url").unwrap_or_default(), "appStore_url": value("ios_url").unwrap_or_default() },
            "tv_app": { "playstore_url": value("android_tv_url").unwrap_or_default() }
        },
        "banner_ads": { "ios_banner_ad_id": value("ios_banner_id"), "android_banner_ad_id": value("banner_ad_id") },
        "app_mini_logo": value("mini_logo").unwrap_or_else(|| "/img/logo/mini_logo.png".into()),
        "app_logo": value("dark_logo").unwrap_or_else(|| "/img/logo/dark_logo.png".into()),
        "app_favicon": value("favicon").unwrap_or_else(|| "/img/logo/favicon.png".into()),
        "app_loader": value("loader_gif").unwrap_or_else(|| "/img/logo/loader.gif".into()),
        "date_format": value("default_date_format").unwrap_or_else(|| "Y-m-d".into()),
        "time_format": value("default_time_format").unwrap_or_else(|| "h:i A".into()),
        "default_timezone": value("default_time_zone").unwrap_or_else(|| "Asia/Dhaka".into()),
        "force_update": integer("force_update"),
        "mobile_app": mobile_app,
        "tv_app": tv_app,
        "enable_demo_login": integer("demo_login"),
        "video_forward_seek_seconds": integer("forward_seconds"),
        "video_backward_seek_seconds": integer("backward_seconds"),
        "platform_runtime": {
            "maintenance_mode": value("maintenance_mode").as_deref() == Some("1"),
            "maintenance_message": value("maintenance_message").unwrap_or_default(),
            "feature_flags": feature_flags,
            "translations": translations,
        },
    });
    append_legacy_app_settings(&mut response, &settings);
    Ok(Json(response))
}

fn append_legacy_app_settings(response: &mut serde_json::Value, settings: &HashMap<String, Option<String>>) {
    let Some(object) = response.as_object_mut() else {
        return;
    };
    for key in [
        "app_name",
        "footer_text",
        "primary",
        "onesignal_app_id",
        "onesignal_channel_id",
        "helpline_number",
        "copyright",
        "inquriy_email",
        "customer_app_play_store",
        "customer_app_app_store",
        "isForceUpdate",
        "version_code",
    ] {
        if let Some(value) = settings.get(key) {
            object.insert(
                key.to_owned(),
                value
                    .as_ref()
                    .map(|value| serde_json::Value::String(value.clone()))
                    .unwrap_or(serde_json::Value::Null),
            );
        }
    }
}

#[laravel::query]
pub struct RuntimeConfigFilters {
    pub locale: Option<String>,
}

pub async fn runtime_config(Query(filters): Query<RuntimeConfigFilters>) -> laravel::Result<Json<serde_json::Value>> {
    let settings: Vec<SettingRow> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(RUNTIME_SETTING_KEYS))
        .filter(col("deleted_at").is_null())
        .get()
        .await?;
    let settings: HashMap<String, Option<String>> = settings.into_iter().map(|row| (row.name, row.val)).collect();
    let locale = filters
        .locale
        .as_deref()
        .filter(|locale| matches!(*locale, "en" | "bn"))
        .unwrap_or("en");
    let feature_rows: Vec<FeatureFlagRow> = db::table("platform_feature_flags")
        .select(["flag_key", "is_enabled"])
        .order_by(col("flag_key").asc())
        .limit(250)
        .get()
        .await?;
    let feature_flags: HashMap<String, i64> = feature_rows
        .into_iter()
        .map(|row| (row.flag_key, row.is_enabled))
        .collect();
    let translation_rows: Vec<TranslationRow> = db::table("platform_translation_overrides")
        .select(["translation_key", "translation_value"])
        .filter(col("locale").eq(locale))
        .order_by(col("translation_key").asc())
        .limit(1000)
        .get()
        .await?;
    let translations: HashMap<String, String> = translation_rows
        .into_iter()
        .map(|row| (row.translation_key, row.translation_value))
        .collect();

    Ok(Json(serde_json::json!({
        "data": build_runtime_config(&settings, feature_flags, translations, locale),
    })))
}

fn build_runtime_config(
    settings: &HashMap<String, Option<String>>,
    feature_flags: HashMap<String, i64>,
    translations: HashMap<String, String>,
    locale: &str,
) -> serde_json::Value {
    let value = |key: &str| settings.get(key).and_then(|setting| setting.as_deref()).unwrap_or("");
    let maintenance_mode = value("maintenance_mode") == "1";

    serde_json::json!({
        "locale": locale,
        "maintenance_mode": maintenance_mode,
        "maintenance_message": if maintenance_mode { value("maintenance_message") } else { "" },
        "feature_flags": feature_flags,
        "translations": translations,
        "branding": {
            "logo_url": value("branding_logo_url"),
            "favicon_url": value("branding_favicon_url"),
            "primary_color": value("branding_primary_color"),
            "default_currency": settings.get("default_currency").and_then(Option::as_deref).unwrap_or("BDT"),
            "support_email": value("support_email"),
            "seo_title": value("seo_title"),
            "seo_description": value("seo_description"),
        },
        "app_config": {
            "mobile_min_version": value("mobile_min_version"),
            "tv_min_version": value("tv_min_version"),
            "mobile_app_store_url": value("mobile_app_store_url"),
            "tv_app_store_url": value("tv_app_store_url"),
        },
    })
}

fn strip_all_tags(raw: &str) -> Option<String> {
    let cleaned = ammonia::Builder::new().tags(HashSet::new()).clean(raw).to_string();
    let trimmed = cleaned.trim();
    if trimmed.is_empty() {
        None
    } else {
        Some(trimmed.to_owned())
    }
}

fn valid_email(value: Option<String>) -> Option<String> {
    let email = value?;
    let mut parts = email.split('@');
    let local = parts.next()?;
    let domain = parts.next()?;
    if parts.next().is_some()
        || local.is_empty()
        || domain.is_empty()
        || !domain.contains('.')
        || email.chars().any(char::is_whitespace)
    {
        return None;
    }
    Some(email)
}

fn build_branding(settings: &HashMap<String, Option<String>>) -> BrandingData {
    let text = |key: &str| {
        settings
            .get(key)
            .and_then(|value| value.as_deref())
            .and_then(strip_all_tags)
    };

    let default_brand = default_brand_name();
    BrandingData {
        platform_name: text("user_app_name").unwrap_or_else(|| default_brand.clone()),
        business_name: text("app_name").unwrap_or(default_brand),
        description: text("short_description"),
        support_email: valid_email(text("inquriy_email")),
        support_phone: text("helpline_number"),
        copyright_text: text("copyright_text"),
    }
}

fn parse_keywords(raw: Option<&str>) -> Vec<String> {
    raw.map(|value| {
        value
            .split(',')
            .map(str::trim)
            .filter(|part| !part.is_empty())
            .map(str::to_owned)
            .collect()
    })
    .unwrap_or_default()
}

fn build_seo_data(record: SeoRecord) -> SeoData {
    let seo_image = public_asset_url(record.seo_image, "settings", "image");

    SeoData {
        meta_title: record.meta_title,
        meta_description: record.short_description,
        meta_keywords: parse_keywords(record.meta_keywords.as_deref()),
        seo_image,
        canonical_url: record.canonical_url,
        google_site_verification: record.google_site_verification,
    }
}

fn build_default_seo_data(settings: &HashMap<String, Option<String>>) -> SeoData {
    let meta_title = settings
        .get("app_name")
        .and_then(|value| value.as_deref())
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .map(str::to_owned)
        .unwrap_or_else(|| DEFAULT_SEO_TITLE.into());

    let meta_description = settings
        .get("site_description")
        .and_then(|value| value.as_deref())
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .map(str::to_owned)
        .unwrap_or_else(default_seo_description);

    SeoData {
        meta_title: Some(meta_title),
        meta_description: Some(meta_description),
        meta_keywords: parse_keywords(Some(DEFAULT_SEO_KEYWORDS)),
        seo_image: None,
        canonical_url: Some(default_canonical_url()),
        google_site_verification: None,
    }
}

#[cfg(test)]
mod tests {
    use std::collections::HashMap;

    use super::{
        SeoRecord, append_legacy_app_settings, build_branding, build_default_seo_data, build_runtime_config,
        build_seo_data, default_brand_name, default_canonical_url,
    };

    #[test]
    fn branding_strips_html_validates_email_and_falls_back_to_default_name() {
        let mut settings = HashMap::new();
        settings.insert("user_app_name".into(), Some("<b>NOOR</b>".into()));
        settings.insert("inquriy_email".into(), Some("not-an-email".into()));
        settings.insert("helpline_number".into(), Some("+8801700000000".into()));

        let branding = build_branding(&settings);
        let json = serde_json::to_value(branding).unwrap();
        let expected_default = default_brand_name();
        assert_eq!(json["platform_name"], "NOOR");
        assert_eq!(json["business_name"].as_str(), Some(expected_default.as_str()));
        assert!(json["support_email"].is_null());
        assert_eq!(json["support_phone"], "+8801700000000");
    }

    #[test]
    fn seo_splits_keywords_and_falls_back_when_table_is_empty() {
        let seo = build_seo_data(SeoRecord {
            meta_title: Some("NOOR".into()),
            short_description: Some("Islamic Cinema".into()),
            meta_keywords: Some("Islamic, Cinema, , Makkah ".into()),
            seo_image: Some("seo/banner.png".into()),
            canonical_url: Some("https://app.test".into()),
            google_site_verification: None,
        });
        assert_eq!(seo.meta_keywords, vec!["Islamic", "Cinema", "Makkah"]);
        assert!(seo.seo_image.is_none());

        let fallback = build_default_seo_data(&HashMap::new());
        let expected_canonical = default_canonical_url();
        assert_eq!(
            fallback.meta_title.as_deref(),
            Some("NOOR - Islamic Video Streaming & Live TV")
        );
        assert_eq!(fallback.meta_keywords.len(), 6);
        assert_eq!(
            fallback.canonical_url.as_deref(),
            Some(expected_canonical.as_str())
        );
    }

    #[test]
    fn runtime_configuration_limits_locale_and_hides_maintenance_message_when_disabled() {
        let settings = HashMap::from([
            ("maintenance_mode".into(), Some("0".into())),
            ("maintenance_message".into(), Some("Scheduled work".into())),
        ]);
        let config = build_runtime_config(&settings, HashMap::new(), HashMap::new(), "en");

        assert_eq!(config["maintenance_mode"], false);
        assert_eq!(config["maintenance_message"], "");
        assert_eq!(config["branding"]["default_currency"], "BDT");
        assert_eq!(config["app_config"]["mobile_min_version"], "");
    }

    #[test]
    fn legacy_app_configuration_includes_configured_keys_and_preserves_null_values() {
        let settings = HashMap::from([
            ("app_name".into(), Some("NOOR".into())),
            ("onesignal_app_id".into(), None),
        ]);
        let mut response = serde_json::json!({ "status": true });

        append_legacy_app_settings(&mut response, &settings);

        assert_eq!(response["app_name"], "NOOR");
        assert!(response["onesignal_app_id"].is_null());
        assert!(response.get("footer_text").is_none());
    }
}
