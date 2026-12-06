use std::collections::HashMap;

use axum::{
    extract::{Path, Query, State},
    http::{HeaderMap, StatusCode},
    routing::{get, patch, post},
    Json, Router,
};
use serde::Deserialize;
use serde_json::{json, Map, Value};
use sqlx::{types::chrono::NaiveDateTime, FromRow, MySqlPool};
use uuid::Uuid;

use crate::{
    shared::{
        authenticate, authenticate_optional, ok_response, pagination_bounds,
        require_admin_permission, revoke_sanctum_token, storage_url, AuthUser, USER_MORPH,
    },
    ApiError, AppState,
};

pub fn router() -> Router<AppState> {
    Router::new()
        .route("/api/app-configuration", get(app_configuration))
        .route("/api/v3/app-configuration", get(app_configuration_v3))
        .route("/api/store-access-token", post(store_access_token))
        .route("/api/token-revoke", post(token_revoke))
        .route("/api/optimize", get(optimize_tables))
        .route("/api/setting", get(setting_index).post(setting_store))
        .route(
            "/api/setting/{id}",
            get(setting_show)
                .put(setting_update)
                .patch(setting_update)
                .delete(setting_destroy),
        )
        .route(
            "/api/notification",
            get(notification_index).post(notification_store),
        )
        .route(
            "/api/notification/{id}",
            get(notification_show)
                .put(notification_update)
                .patch(notification_update)
                .delete(notification_destroy),
        )
        .route("/api/notification-list", get(notification_list))
        .route("/api/notification-count", get(notification_count))
        .route("/api/notification-mark-all-read", post(mark_all_as_read))
        .route("/api/notification/{id}/mark-read", post(mark_as_read))
        .route("/api/v3/delete-notification", post(delete_notification))
        .route(
            "/api/admin/notifications/counts",
            get(admin_notification_counts),
        )
        .route("/api/admin/notifications", get(admin_notifications_index))
        .route(
            "/api/admin/notifications/mark-all-read",
            post(admin_notifications_mark_all_read),
        )
        .route(
            "/api/admin/notifications/{notification}/read",
            patch(admin_notification_mark_read),
        )
        .route(
            "/api/admin/notifications/{notification}/archive",
            post(admin_notification_archive),
        )
        .route(
            "/api/admin/notifications/{notification}/restore",
            post(admin_notification_restore),
        )
}

// ---------------------------------------------------------------------------
// App Configuration (v1 & v3)
// ---------------------------------------------------------------------------

#[derive(Default, Deserialize)]
struct AppConfigQuery {
    device_id: Option<String>,
}

#[derive(FromRow)]
struct SettingPair {
    name: Option<String>,
    val: Option<String>,
}

#[derive(FromRow)]
struct CurrencyRow {
    currency_name: String,
    currency_symbol: Option<String>,
    currency_code: String,
    currency_position: String,
    no_of_decimal: u32,
    thousand_separator: Option<String>,
    decimal_separator: Option<String>,
}

#[derive(FromRow)]
struct TaxRow {
    id: u64,
    title: String,
    r#type: Option<String>,
    value: Option<f64>,
    status: Option<i8>,
}

#[derive(FromRow)]
struct MobileSettingRow {
    slug: Option<String>,
    value: Option<String>,
}

#[derive(FromRow)]
struct PlanLimitationRow {
    slug: Option<String>,
    status: Option<i8>,
}

async fn load_all_settings(pool: &MySqlPool) -> Result<HashMap<String, String>, ApiError> {
    let rows: Vec<SettingPair> =
        sqlx::query_as("SELECT name, val FROM settings WHERE deleted_at IS NULL")
            .fetch_all(pool)
            .await?;
    let mut map = HashMap::new();
    for row in rows {
        if let (Some(name), Some(val)) = (row.name, row.val) {
            map.insert(name, val);
        }
    }
    Ok(map)
}

fn setting_int(settings: &HashMap<String, String>, key: &str, default: i64) -> i64 {
    settings
        .get(key)
        .and_then(|v| v.trim().parse::<i64>().ok())
        .unwrap_or(default)
}

fn asset_fallback(path: &str) -> String {
    let base = std::env::var("ASSET_URL")
        .ok()
        .filter(|v| !v.is_empty())
        .or_else(|| std::env::var("APP_URL").ok())
        .unwrap_or_else(|| "http://localhost:8000".to_owned());
    format!(
        "{}/{}",
        base.trim_end_matches('/'),
        path.trim_start_matches('/')
    )
}

async fn load_currency(pool: &MySqlPool) -> Result<Option<Value>, ApiError> {
    let row: Option<CurrencyRow> = sqlx::query_as(
        "SELECT currency_name, currency_symbol, currency_code, currency_position, \
                no_of_decimal, thousand_separator, decimal_separator \
         FROM currencies WHERE is_primary = 1 AND deleted_at IS NULL LIMIT 1",
    )
    .fetch_optional(pool)
    .await?;
    Ok(row.map(|c| {
        json!({
            "currency_name": c.currency_name,
            "currency_symbol": c.currency_symbol,
            "currency_code": c.currency_code,
            "currency_position": c.currency_position,
            "no_of_decimal": c.no_of_decimal,
            "thousand_separator": c.thousand_separator,
            "decimal_separator": c.decimal_separator,
        })
    }))
}

async fn load_taxes(pool: &MySqlPool) -> Result<Vec<Value>, ApiError> {
    let rows: Vec<TaxRow> = sqlx::query_as(
        "SELECT id, title, type, value, status FROM taxes WHERE status = 1 AND deleted_at IS NULL ORDER BY id",
    )
    .fetch_all(pool)
    .await?;
    Ok(rows
        .into_iter()
        .map(|t| {
            json!({
                "id": t.id,
                "title": t.title,
                "type": t.r#type,
                "value": t.value,
                "status": t.status,
            })
        })
        .collect())
}

async fn load_mobile_and_plan_flags(
    pool: &MySqlPool,
) -> Result<(i64, i64, i64, i64, i64), ApiError> {
    let mobile_rows: Vec<MobileSettingRow> = sqlx::query_as(
        "SELECT slug, value FROM mobile_settings \
         WHERE deleted_at IS NULL AND slug IN ('banner', 'rate-our-app', 'continue-watching')",
    )
    .fetch_all(pool)
    .await?;
    let mut mobile_map = HashMap::new();
    for r in mobile_rows {
        if let Some(slug) = r.slug {
            let val = r
                .value
                .as_deref()
                .and_then(|v| v.trim().parse::<i64>().ok())
                .unwrap_or(0);
            mobile_map.insert(slug, val);
        }
    }

    let limit_rows: Vec<PlanLimitationRow> = sqlx::query_as(
        "SELECT slug, status FROM planlimitation \
         WHERE deleted_at IS NULL AND slug IN ('video-cast', 'download-status')",
    )
    .fetch_all(pool)
    .await?;
    let mut limit_map = HashMap::new();
    for r in limit_rows {
        if let Some(slug) = r.slug {
            limit_map.insert(slug, i64::from(r.status.unwrap_or(0)));
        }
    }

    Ok((
        *mobile_map.get("banner").unwrap_or(&0),
        *mobile_map.get("continue-watching").unwrap_or(&0),
        *mobile_map.get("rate-our-app").unwrap_or(&0),
        *limit_map.get("video-cast").unwrap_or(&0),
        *limit_map.get("download-status").unwrap_or(&0),
    ))
}

async fn check_device_login_and_support(
    pool: &MySqlPool,
    user_id: u64,
    device_id: Option<&str>,
    device_type: Option<&str>,
    user_agent: Option<&str>,
) -> Result<(i64, bool), ApiError> {
    let is_login = if let Some(dev_id) = device_id.filter(|d| !d.trim().is_empty()) {
        let count: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM devices WHERE user_id = ? AND device_id = ? AND deleted_at IS NULL",
        )
        .bind(user_id)
        .bind(dev_id)
        .fetch_one(pool)
        .await?;
        i64::from(count > 0)
    } else {
        0
    };

    let plan_type: Option<Option<String>> = sqlx::query_scalar(
        "SELECT plan_type FROM subscriptions WHERE user_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1",
    )
    .bind(user_id)
    .fetch_optional(pool)
    .await?;

    let Some(Some(plan_json)) = plan_type else {
        return Ok((is_login, true));
    };

    let Ok(limitations) = serde_json::from_str::<Vec<Value>>(&plan_json) else {
        return Ok((is_login, true));
    };

    let ua = user_agent.unwrap_or("").to_ascii_lowercase();
    let detected = if ua.contains("ipad") || ua.contains("tablet") {
        "tablet"
    } else if ua.contains("mobile") || ua.contains("android") || ua.contains("iphone") {
        "mobile"
    } else if !ua.is_empty() {
        "desktop"
    } else {
        "unknown"
    };

    for lim in limitations {
        if lim.get("slug").and_then(Value::as_str) != Some("supported-device-type") {
            continue;
        }
        let lim_val = lim
            .get("limitation_value")
            .and_then(|v| {
                v.as_i64()
                    .or_else(|| v.as_str().and_then(|s| s.parse().ok()))
            })
            .unwrap_or(0);
        if lim_val != 1 {
            return Ok((is_login, true));
        }
        let limits_obj = match lim.get("limit") {
            Some(Value::Object(map)) => map.clone(),
            Some(Value::String(s)) => {
                serde_json::from_str::<Map<String, Value>>(s).unwrap_or_default()
            }
            _ => Map::new(),
        };
        let is_one = |k: &str| -> bool {
            limits_obj
                .get(k)
                .map(|v| v == &Value::from(1) || v == &Value::from("1") || v == &Value::from(true))
                .unwrap_or(false)
        };
        if device_type == Some("AndroidTV") {
            return Ok((is_login, is_one("tv")));
        }
        if is_one(detected) || (detected == "desktop" && is_one("laptop")) {
            return Ok((is_login, true));
        }
        return Ok((is_login, false));
    }

    Ok((is_login, true))
}

async fn app_configuration(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AppConfigQuery>,
) -> Result<Json<Value>, ApiError> {
    let settings = load_all_settings(&state.pool).await?;
    let currency = load_currency(&state.pool).await?;
    let taxes = load_taxes(&state.pool).await?;
    let (enable_ads, continue_watch, enable_rate_us, is_casting, is_download) =
        load_mobile_and_plan_flags(&state.pool).await?;

    let mut response = Map::new();

    let specific_names = [
        "app_name",
        "footer_text",
        "primary",
        "razorpay_publickey",
        "stripe_publickey",
        "paystack_publickey",
        "paypal_clientid",
        "flutterwave_publickey",
        "onesignal_app_id",
        "onesignal_channel_id",
        "helpline_number",
        "copyright",
        "inquriy_email",
        "site_description",
        "customer_app_play_store",
        "customer_app_app_store",
        "isForceUpdate",
        "version_code",
        "iap_entitlement_id",
    ];

    let payment_prefixes: [(&str, &str, &str); 10] = [
        ("razorpay_", "razor_payment_method", "razor_pay"),
        ("stripe_", "str_payment_method", "stripe_pay"),
        ("paystack_", "paystack_payment_method", "paystack_pay"),
        ("paypal_", "paypal_payment_method", "paypal_pay"),
        (
            "flutterwave_",
            "flutterwave_payment_method",
            "flutterwave_pay",
        ),
        ("cinet_", "cinet_payment_method", "cinet_pay"),
        ("sadad_", "sadad_payment_method", "sadad_pay"),
        ("airtel_", "airtel_payment_method", "airtel_pay"),
        ("phonepe_", "phonepe_payment_method", "phonepe_pay"),
        ("midtrans_", "midtrans_payment_method", "midtrans_pay"),
    ];

    for (name, value) in &settings {
        if !specific_names.contains(&name.as_str()) {
            continue;
        }
        for (prefix, flag, nested_key) in payment_prefixes {
            if name.starts_with(prefix) && setting_int(&settings, flag, 0) == 1 {
                let entry = response
                    .entry(nested_key)
                    .or_insert_with(|| Value::Object(Map::new()));
                if let Value::Object(map) = entry {
                    map.insert(name.clone(), Value::String(value.clone()));
                }
            }
        }
        response.insert(name.clone(), Value::String(value.clone()));
    }

    let mobile_app = if setting_int(&settings, "mobile_app", 0) == 1 {
        Some(json!({
            "android": {
                "minimum_required_version": settings.get("android_minimum_required_version").cloned(),
                "latest_version": settings.get("android_latest_version").cloned(),
            },
            "ios": {
                "minimum_required_version": settings.get("ios_minimum_required_version").cloned(),
                "latest_version": settings.get("ios_latest_version").cloned(),
            },
        }))
    } else {
        None
    };

    let tv_app = if setting_int(&settings, "tv_app", 0) == 1 {
        let tv = json!({
            "android_tv": {
                "minimum_required_version": settings.get("android_tv_minimum_required_version").cloned(),
                "latest_version": settings.get("android_tv_latest_version").cloned(),
            }
        });
        response.insert("tv_app_versions".to_owned(), tv.clone());
        Some(tv)
    } else {
        None
    };

    response.insert("tax".to_owned(), Value::Array(taxes));
    response.insert("currency".to_owned(), currency.unwrap_or(Value::Null));
    response.insert(
        "google_login_status".to_owned(),
        json!(setting_int(&settings, "is_google_login", 0)),
    );
    response.insert(
        "apple_login_status".to_owned(),
        json!(setting_int(&settings, "is_apple_login", 0)),
    );
    response.insert(
        "otp_login_status".to_owned(),
        json!(setting_int(&settings, "is_otp_login", 0)),
    );
    response.insert(
        "site_description".to_owned(),
        settings
            .get("site_description")
            .cloned()
            .map(Value::String)
            .unwrap_or(Value::Null),
    );
    response.insert(
        "enable_social_login".to_owned(),
        json!(settings
            .get("is_social_login")
            .map(|v| v == "1")
            .unwrap_or(false)),
    );
    response.insert("application_language".to_owned(), json!("en"));
    response.insert("status".to_owned(), json!(true));
    response.insert(
        "enable_movie".to_owned(),
        json!(setting_int(&settings, "movie", 0)),
    );
    response.insert(
        "enable_livetv".to_owned(),
        json!(setting_int(&settings, "livetv", 0)),
    );
    response.insert(
        "enable_tvshow".to_owned(),
        json!(setting_int(&settings, "tvshow", 0)),
    );
    response.insert(
        "enable_video".to_owned(),
        json!(setting_int(&settings, "video", 0)),
    );
    response.insert("enable_ads".to_owned(), json!(enable_ads));
    response.insert("continue_watch".to_owned(), json!(continue_watch));
    response.insert("enable_rate_us".to_owned(), json!(enable_rate_us));
    response.insert("is_login".to_owned(), json!(0));
    response.insert("is_casting_available".to_owned(), json!(is_casting));
    response.insert("is_download_available".to_owned(), json!(is_download));
    response.insert(
        "enable_in_app".to_owned(),
        json!(setting_int(&settings, "iap_payment_method", 0)),
    );
    response.insert(
        "entitlement_id".to_owned(),
        settings
            .get("iap_entitlement_id")
            .cloned()
            .map(Value::String)
            .unwrap_or(Value::Null),
    );
    response.insert(
        "banner_ad_id".to_owned(),
        settings
            .get("banner_ad_id")
            .cloned()
            .map(Value::String)
            .unwrap_or(Value::Null),
    );
    response.insert(
        "ios_banner_id".to_owned(),
        settings
            .get("ios_banner_id")
            .cloned()
            .map(Value::String)
            .unwrap_or(Value::Null),
    );
    response.insert(
        "date_format".to_owned(),
        json!(settings
            .get("default_date_format")
            .cloned()
            .unwrap_or_else(|| "Y-m-d".to_owned())),
    );
    response.insert(
        "time_format".to_owned(),
        json!(settings
            .get("default_time_format")
            .cloned()
            .unwrap_or_else(|| "h:i A".to_owned())),
    );
    response.insert(
        "default_timezone".to_owned(),
        json!(settings
            .get("default_time_zone")
            .cloned()
            .unwrap_or_else(|| "Asia/Dhaka".to_owned())),
    );
    response.insert(
        "force_update".to_owned(),
        json!(setting_int(&settings, "force_update", 0)),
    );
    response.insert("mobile_app".to_owned(), mobile_app.unwrap_or(Value::Null));
    response.insert("tv_app".to_owned(), tv_app.unwrap_or(Value::Null));

    if let Some(user) = authenticate_optional(&state, &headers).await {
        let device_type = headers.get("device-type").and_then(|v| v.to_str().ok());
        let user_agent = headers.get("user-agent").and_then(|v| v.to_str().ok());
        let (is_login, supported) = check_device_login_and_support(
            &state.pool,
            user.id,
            query.device_id.as_deref(),
            device_type,
            user_agent,
        )
        .await?;
        response.insert("is_login".to_owned(), json!(is_login));
        response.insert("is_device_supported".to_owned(), json!(supported));
    }

    Ok(Json(Value::Object(response)))
}

async fn app_configuration_v3(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AppConfigQuery>,
) -> Result<Json<Value>, ApiError> {
    let settings = load_all_settings(&state.pool).await?;
    let currency = load_currency(&state.pool).await?;
    let taxes = load_taxes(&state.pool).await?;
    let (enable_ads, continue_watch, enable_rate_us, is_casting, is_download) =
        load_mobile_and_plan_flags(&state.pool).await?;

    let mut response = Map::new();

    let mobile_app = if setting_int(&settings, "mobile_app", 0) == 1 {
        Some(json!({
            "android": {
                "minimum_required_version": settings.get("android_minimum_required_version").cloned(),
                "latest_version": settings.get("android_latest_version").cloned(),
            },
            "ios": {
                "minimum_required_version": settings.get("ios_minimum_required_version").cloned(),
                "latest_version": settings.get("ios_latest_version").cloned(),
            },
        }))
    } else {
        None
    };

    let tv_app = if setting_int(&settings, "tv_app", 0) == 1 {
        let tv = json!({
            "android_tv": {
                "minimum_required_version": settings.get("android_tv_minimum_required_version").cloned(),
                "latest_version": settings.get("android_tv_latest_version").cloned(),
            }
        });
        response.insert("tv_app_versions".to_owned(), tv.clone());
        Some(tv)
    } else {
        None
    };

    response.insert("tax".to_owned(), Value::Array(taxes));
    response.insert("currency".to_owned(), currency.unwrap_or(Value::Null));
    response.insert(
        "google_login_status".to_owned(),
        json!(setting_int(&settings, "is_google_login", 0)),
    );
    response.insert(
        "apple_login_status".to_owned(),
        json!(setting_int(&settings, "is_apple_login", 0)),
    );
    response.insert(
        "otp_login_status".to_owned(),
        json!(setting_int(&settings, "is_otp_login", 0)),
    );
    response.insert(
        "site_description".to_owned(),
        settings
            .get("site_description")
            .cloned()
            .map(Value::String)
            .unwrap_or(Value::Null),
    );
    response.insert(
        "enable_social_login".to_owned(),
        json!(i64::from(
            settings
                .get("is_social_login")
                .map(|v| v == "1")
                .unwrap_or(false)
        )),
    );
    response.insert("application_language".to_owned(), json!("en"));
    response.insert("status".to_owned(), json!(true));
    response.insert(
        "enable_movie".to_owned(),
        json!(setting_int(&settings, "movie", 0)),
    );
    response.insert(
        "enable_livetv".to_owned(),
        json!(setting_int(&settings, "livetv", 0)),
    );
    response.insert(
        "enable_tvshow".to_owned(),
        json!(setting_int(&settings, "tvshow", 0)),
    );
    response.insert(
        "enable_video".to_owned(),
        json!(setting_int(&settings, "video", 0)),
    );
    response.insert("enable_ads".to_owned(), json!(enable_ads));
    response.insert("continue_watch".to_owned(), json!(continue_watch));
    response.insert("enable_rate_us".to_owned(), json!(enable_rate_us));
    response.insert("is_login".to_owned(), json!(0));
    response.insert("is_casting_available".to_owned(), json!(is_casting));
    response.insert("is_download_available".to_owned(), json!(is_download));
    response.insert(
        "application_url".to_owned(),
        json!({
            "mobile_app": {
                "playstore_url": settings.get("android_url").cloned().unwrap_or_default(),
                "appStore_url": settings.get("ios_url").cloned().unwrap_or_default(),
            },
            "tv_app": {
                "playstore_url": settings.get("android_tv_url").cloned().unwrap_or_default(),
            }
        }),
    );
    response.insert(
        "banner_ads".to_owned(),
        json!({
            "ios_banner_ad_id": settings.get("ios_banner_id").cloned(),
            "android_banner_ad_id": settings.get("banner_ad_id").cloned(),
        }),
    );
    response.insert(
        "app_mini_logo".to_owned(),
        json!(settings
            .get("mini_logo")
            .cloned()
            .unwrap_or_else(|| asset_fallback("img/logo/mini_logo.png"))),
    );
    response.insert(
        "app_logo".to_owned(),
        json!(settings
            .get("dark_logo")
            .cloned()
            .unwrap_or_else(|| asset_fallback("img/logo/dark_logo.png"))),
    );
    response.insert(
        "app_favicon".to_owned(),
        json!(settings
            .get("favicon")
            .cloned()
            .unwrap_or_else(|| asset_fallback("img/logo/favicon.png"))),
    );
    response.insert(
        "app_loader".to_owned(),
        json!(settings
            .get("loader_gif")
            .cloned()
            .unwrap_or_else(|| asset_fallback("img/logo/loader.gif"))),
    );
    response.insert(
        "date_format".to_owned(),
        json!(settings
            .get("default_date_format")
            .cloned()
            .unwrap_or_else(|| "Y-m-d".to_owned())),
    );
    response.insert(
        "time_format".to_owned(),
        json!(settings
            .get("default_time_format")
            .cloned()
            .unwrap_or_else(|| "h:i A".to_owned())),
    );
    response.insert(
        "default_timezone".to_owned(),
        json!(settings
            .get("default_time_zone")
            .cloned()
            .unwrap_or_else(|| "Asia/Dhaka".to_owned())),
    );
    response.insert(
        "force_update".to_owned(),
        json!(setting_int(&settings, "force_update", 0)),
    );
    response.insert("mobile_app".to_owned(), mobile_app.unwrap_or(Value::Null));
    response.insert("tv_app".to_owned(), tv_app.unwrap_or(Value::Null));
    response.insert(
        "enable_demo_login".to_owned(),
        json!(setting_int(&settings, "demo_login", 0)),
    );
    response.insert(
        "video_forward_seek_seconds".to_owned(),
        json!(setting_int(&settings, "forward_seconds", 0)),
    );
    response.insert(
        "video_backward_seek_seconds".to_owned(),
        json!(setting_int(&settings, "backward_seconds", 0)),
    );

    if let Some(user) = authenticate_optional(&state, &headers).await {
        let device_type = headers.get("device-type").and_then(|v| v.to_str().ok());
        let user_agent = headers.get("user-agent").and_then(|v| v.to_str().ok());
        let (is_login, supported) = check_device_login_and_support(
            &state.pool,
            user.id,
            query.device_id.as_deref(),
            device_type,
            user_agent,
        )
        .await?;
        response.insert("is_login".to_owned(), json!(is_login));
        response.insert(
            "is_device_supported".to_owned(),
            json!(i64::from(supported)),
        );
    }

    Ok(Json(Value::Object(response)))
}

// ---------------------------------------------------------------------------
// Token store / revoke & Query Optimize
// ---------------------------------------------------------------------------

async fn store_access_token(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<Value>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    if let Some(device_token) = body
        .get("device_token")
        .or_else(|| body.get("fcm_token"))
        .and_then(Value::as_str)
    {
        let _ = sqlx::query(
            "UPDATE users SET fcm_token = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(device_token)
        .bind(user.id)
        .execute(&state.pool)
        .await;
    }
    Ok(ok_response("Access token stored", json!(null)))
}

async fn token_revoke(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    revoke_sanctum_token(&state.pool, user.token_id).await?;
    Ok(ok_response("Token revoked", json!(null)))
}

async fn optimize_tables(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    require_admin_permission(&state, &headers, Some("settings.security.manage")).await?;

    let tables: Vec<String> = sqlx::query_scalar("SHOW TABLES")
        .fetch_all(&state.pool)
        .await?;

    let mut analyze_map = Map::new();
    let mut optimize_map = Map::new();

    for table in tables {
        if !table.chars().all(|c| c.is_ascii_alphanumeric() || c == '_') {
            continue;
        }
        let analyze_sql = format!("ANALYZE TABLE `{table}`");
        let optimize_sql = format!("OPTIMIZE TABLE `{table}`");
        let a_ok = sqlx::query(&analyze_sql).execute(&state.pool).await.is_ok();
        let o_ok = sqlx::query(&optimize_sql)
            .execute(&state.pool)
            .await
            .is_ok();
        analyze_map.insert(table.clone(), json!([{ "Table": table, "Op": "analyze", "Msg_type": "status", "Msg_text": if a_ok { "OK" } else { "Failed" } }]));
        optimize_map.insert(table, json!([{ "Op": "optimize", "Msg_type": "status", "Msg_text": if o_ok { "OK" } else { "Failed" } }]));
    }

    Ok(Json(json!({
        "ANALYZE": analyze_map,
        "OPTIMIZE": optimize_map,
    })))
}

// ---------------------------------------------------------------------------
// Settings Resource (GET/POST /api/setting, GET/PUT/PATCH/DELETE /api/setting/{id})
// ---------------------------------------------------------------------------

#[derive(FromRow)]
struct SettingRow {
    id: u64,
    name: Option<String>,
    val: Option<String>,
    r#type: String,
    datatype: Option<String>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

fn present_setting(row: SettingRow) -> Value {
    json!({
        "id": row.id,
        "name": row.name,
        "val": row.val,
        "type": row.r#type,
        "datatype": row.datatype,
        "created_at": row.created_at.map(|d| d.and_utc().to_rfc3339()),
        "updated_at": row.updated_at.map(|d| d.and_utc().to_rfc3339()),
    })
}

async fn setting_index(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    authenticate(&state, &headers).await?;
    let rows: Vec<SettingRow> = sqlx::query_as(
        "SELECT id, name, val, type, datatype, created_at, updated_at \
         FROM settings WHERE deleted_at IS NULL ORDER BY id",
    )
    .fetch_all(&state.pool)
    .await?;
    let data: Vec<Value> = rows.into_iter().map(present_setting).collect();
    Ok(Json(json!({ "data": data, "status": true })))
}

async fn setting_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<Map<String, Value>>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = require_admin_permission(&state, &headers, Some("settings.general.manage")).await?;
    if body.is_empty() {
        return Err(ApiError::BadRequest("no settings provided"));
    }

    let mut tx = state.pool.begin().await?;
    if let (Some(Value::String(name)), Some(val)) = (body.get("name"), body.get("val")) {
        let val_str = match val {
            Value::String(s) => s.clone(),
            Value::Null => String::new(),
            other => other.to_string(),
        };
        let setting_type = body.get("type").and_then(Value::as_str).unwrap_or("string");
        let datatype = body.get("datatype").and_then(Value::as_str);
        upsert_setting(&mut tx, name, &val_str, setting_type, datatype, user.id).await?;
    } else {
        for (key, val) in &body {
            let val_str = match val {
                Value::String(s) => s.clone(),
                Value::Null => String::new(),
                other => other.to_string(),
            };
            upsert_setting(&mut tx, key, &val_str, "string", None, user.id).await?;
        }
    }
    tx.commit().await?;

    Ok((
        StatusCode::OK,
        Json(json!({ "message": "Settings saved successfully.", "status": true })),
    ))
}

async fn upsert_setting(
    tx: &mut sqlx::Transaction<'_, sqlx::MySql>,
    name: &str,
    val: &str,
    setting_type: &str,
    datatype: Option<&str>,
    user_id: u64,
) -> Result<(), ApiError> {
    let existing: Option<u64> =
        sqlx::query_scalar("SELECT id FROM settings WHERE name = ? AND deleted_at IS NULL LIMIT 1")
            .bind(name)
            .fetch_optional(&mut **tx)
            .await?;
    if let Some(id) = existing {
        sqlx::query(
            "UPDATE settings SET val = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(val)
        .bind(user_id)
        .bind(id)
        .execute(&mut **tx)
        .await?;
    } else {
        sqlx::query(
            "INSERT INTO settings (name, val, type, datatype, created_by, updated_by, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )
        .bind(name)
        .bind(val)
        .bind(setting_type)
        .bind(datatype)
        .bind(user_id)
        .bind(user_id)
        .execute(&mut **tx)
        .await?;
    }
    Ok(())
}

async fn setting_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    authenticate(&state, &headers).await?;
    let row: SettingRow = sqlx::query_as(
        "SELECT id, name, val, type, datatype, created_at, updated_at \
         FROM settings WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;
    Ok(Json(
        json!({ "data": present_setting(row), "status": true }),
    ))
}

#[derive(Deserialize)]
struct SettingUpdateBody {
    val: Option<Value>,
    name: Option<String>,
}

async fn setting_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
    Json(body): Json<SettingUpdateBody>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("settings.general.manage")).await?;
    let existing: SettingRow = sqlx::query_as(
        "SELECT id, name, val, type, datatype, created_at, updated_at \
         FROM settings WHERE id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(id)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    let new_name = body.name.or(existing.name);
    let new_val = body
        .val
        .map(|v| match v {
            Value::String(s) => s,
            Value::Null => String::new(),
            other => other.to_string(),
        })
        .or(existing.val);

    sqlx::query(
        "UPDATE settings SET name = ?, val = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(&new_name)
    .bind(&new_val)
    .bind(user.id)
    .bind(id)
    .execute(&state.pool)
    .await?;

    let updated: SettingRow = sqlx::query_as(
        "SELECT id, name, val, type, datatype, created_at, updated_at FROM settings WHERE id = ? LIMIT 1",
    )
    .bind(id)
    .fetch_one(&state.pool)
    .await?;

    Ok(Json(
        json!({ "data": present_setting(updated), "status": true }),
    ))
}

async fn setting_destroy(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<u64>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, Some("settings.general.manage")).await?;
    let res = sqlx::query(
        "UPDATE settings SET deleted_at = UTC_TIMESTAMP(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL",
    )
    .bind(user.id)
    .bind(id)
    .execute(&state.pool)
    .await?;
    if res.rows_affected() == 0 {
        return Err(ApiError::NotFound);
    }
    Ok(Json(
        json!({ "status": true, "message": "Setting deleted." }),
    ))
}

// ---------------------------------------------------------------------------
// Notifications (Resource + User Endpoints + Admin Endpoints)
// ---------------------------------------------------------------------------

#[derive(FromRow)]
struct NotificationRow {
    id: String,
    r#type: String,
    notifiable_id: u64,
    data: String,
    read_at: Option<NaiveDateTime>,
    archived_at: Option<NaiveDateTime>,
    created_at: Option<NaiveDateTime>,
    updated_at: Option<NaiveDateTime>,
}

fn parse_notification_json(raw: &str) -> Value {
    serde_json::from_str::<Value>(raw).unwrap_or_else(|_| json!({}))
}

fn present_notification_resource(row: &NotificationRow) -> Value {
    json!({
        "id": row.id,
        "type": row.r#type,
        "notifiable_type": USER_MORPH,
        "notifiable_id": row.notifiable_id,
        "data": parse_notification_json(&row.data),
        "read_at": row.read_at.map(|d| d.and_utc().to_rfc3339()),
        "archived_at": row.archived_at.map(|d| d.and_utc().to_rfc3339()),
        "created_at": row.created_at.map(|d| d.and_utc().to_rfc3339()),
        "updated_at": row.updated_at.map(|d| d.and_utc().to_rfc3339()),
    })
}

async fn notification_index(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let rows: Vec<NotificationRow> = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? \
         ORDER BY created_at DESC LIMIT 100",
    )
    .bind(USER_MORPH)
    .bind(user.id)
    .fetch_all(&state.pool)
    .await?;
    let data: Vec<Value> = rows.iter().map(present_notification_resource).collect();
    Ok(Json(json!({ "data": data, "status": true })))
}

#[derive(Deserialize)]
struct NotificationCreateBody {
    r#type: Option<String>,
    data: Option<Value>,
}

async fn notification_store(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<NotificationCreateBody>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let id = Uuid::new_v4().to_string();
    let notif_type = body
        .r#type
        .unwrap_or_else(|| "App\\Notifications\\GeneralNotification".to_owned());
    let data_str = serde_json::to_string(&body.data.unwrap_or_else(|| json!({})))
        .map_err(|_| ApiError::BadRequest("invalid notification payload"))?;

    sqlx::query(
        "INSERT INTO notifications (id, type, notifiable_type, notifiable_id, data, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&id)
    .bind(&notif_type)
    .bind(USER_MORPH)
    .bind(user.id)
    .bind(&data_str)
    .execute(&state.pool)
    .await?;

    let row: NotificationRow = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE id = ? LIMIT 1",
    )
    .bind(&id)
    .fetch_one(&state.pool)
    .await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": present_notification_resource(&row), "status": true })),
    ))
}

async fn notification_show(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let row: NotificationRow = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ? LIMIT 1",
    )
    .bind(&id)
    .bind(USER_MORPH)
    .bind(user.id)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;
    Ok(Json(
        json!({ "data": present_notification_resource(&row), "status": true }),
    ))
}

#[derive(Deserialize)]
struct NotificationUpdateBody {
    read: Option<bool>,
    data: Option<Value>,
}

async fn notification_update(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<String>,
    Json(body): Json<NotificationUpdateBody>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let existing: NotificationRow = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ? LIMIT 1",
    )
    .bind(&id)
    .bind(USER_MORPH)
    .bind(user.id)
    .fetch_optional(&state.pool)
    .await?
    .ok_or(ApiError::NotFound)?;

    let data_str = match body.data {
        Some(v) => serde_json::to_string(&v)
            .map_err(|_| ApiError::BadRequest("invalid notification payload"))?,
        None => existing.data,
    };

    if let Some(read) = body.read {
        if read {
            sqlx::query(
                "UPDATE notifications SET data = ?, read_at = COALESCE(read_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = ?",
            )
            .bind(&data_str)
            .bind(&id)
            .execute(&state.pool)
            .await?;
        } else {
            sqlx::query(
                "UPDATE notifications SET data = ?, read_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
            )
            .bind(&data_str)
            .bind(&id)
            .execute(&state.pool)
            .await?;
        }
    } else {
        sqlx::query("UPDATE notifications SET data = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            .bind(&data_str)
            .bind(&id)
            .execute(&state.pool)
            .await?;
    }

    let updated: NotificationRow = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE id = ? LIMIT 1",
    )
    .bind(&id)
    .fetch_one(&state.pool)
    .await?;

    Ok(Json(
        json!({ "data": present_notification_resource(&updated), "status": true }),
    ))
}

async fn notification_destroy(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let res = sqlx::query(
        "DELETE FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(&id)
    .bind(USER_MORPH)
    .bind(user.id)
    .execute(&state.pool)
    .await?;
    if res.rows_affected() == 0 {
        return Err(ApiError::NotFound);
    }
    Ok(Json(
        json!({ "status": true, "message": "Notification deleted successfully." }),
    ))
}

// ---------------------------------------------------------------------------
// Customer Notification List / Count / Mark Read / Delete
// ---------------------------------------------------------------------------

#[derive(Default, Deserialize)]
struct NotificationListQuery {
    r#type: Option<String>,
}

async fn lookup_thumbnail(pool: &MySqlPool, name: Option<&str>, content_type: &str) -> String {
    let Some(name) = name.filter(|n| !n.trim().is_empty()) else {
        return asset_fallback("default-image/Default-Image.jpg");
    };
    let poster: Option<Option<String>> = match content_type {
        "movie" | "tv_show" => sqlx::query_scalar(
            "SELECT poster_url FROM entertainments WHERE name = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(name)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten(),
        "episode" => sqlx::query_scalar(
            "SELECT poster_url FROM episodes WHERE name = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(name)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten(),
        "season" => sqlx::query_scalar(
            "SELECT poster_url FROM seasons WHERE name = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(name)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten(),
        "video" => sqlx::query_scalar(
            "SELECT poster_url FROM videos WHERE name = ? AND deleted_at IS NULL LIMIT 1",
        )
        .bind(name)
        .fetch_optional(pool)
        .await
        .ok()
        .flatten(),
        _ => return asset_fallback("default-image/Default-Image.jpg"),
    };

    let folder = if content_type == "tv_show" {
        "tvshow"
    } else {
        content_type
    };
    storage_url(poster.flatten().as_deref(), "image", folder)
        .unwrap_or_else(|| asset_fallback("default-image/Default-Image.jpg"))
}

async fn build_thumb_data(
    pool: &MySqlPool,
    notif_type: Option<&str>,
    data: &Value,
    inner: &Value,
) -> Map<String, Value> {
    let mut map = Map::new();
    let tv_show_id = inner.get("tv_show_id").cloned().unwrap_or(Value::Null);
    let content_id = inner
        .get("content_id")
        .and_then(|v| {
            v.as_i64()
                .or_else(|| v.as_str().and_then(|s| s.parse().ok()))
        })
        .unwrap_or(0);
    let ppv_content_type = inner.get("content_type").cloned().unwrap_or(Value::Null);
    let id = inner.get("id").cloned().unwrap_or(Value::Null);
    let content_type = inner
        .get("content_type")
        .and_then(Value::as_str)
        .or_else(|| data.get("content_type").and_then(Value::as_str))
        .unwrap_or("movie");

    match notif_type {
        Some("movie_add") => {
            let thumb = lookup_thumbnail(
                pool,
                inner.get("movie_name").and_then(Value::as_str),
                "movie",
            )
            .await;
            map.insert("thumbnail_image".to_owned(), Value::String(thumb));
            map.insert("movie_data".to_owned(), json!({ "movie_id": id }));
        }
        Some("episode_add") => {
            let thumb = lookup_thumbnail(
                pool,
                inner.get("episode_name").and_then(Value::as_str),
                "episode",
            )
            .await;
            map.insert("thumbnail_image".to_owned(), Value::String(thumb));
            map.insert(
                "episode_data".to_owned(),
                json!({ "episode_id": id, "tv_show_id": tv_show_id }),
            );
        }
        Some("season_add") => {
            let thumb = lookup_thumbnail(
                pool,
                inner.get("season_name").and_then(Value::as_str),
                "season",
            )
            .await;
            map.insert("thumbnail_image".to_owned(), Value::String(thumb));
            map.insert(
                "season_data".to_owned(),
                json!({ "season_id": id, "tv_show_id": tv_show_id }),
            );
        }
        Some("tv_show_add") => {
            let thumb = lookup_thumbnail(
                pool,
                inner.get("tvshow_name").and_then(Value::as_str),
                "tv_show",
            )
            .await;
            map.insert("thumbnail_image".to_owned(), Value::String(thumb));
            map.insert("tv_show_data".to_owned(), Value::Null);
        }
        Some(
            t @ ("purchase_video" | "rent_video" | "one_time_purchase_content" | "rental_content"),
        ) => {
            let thumb = lookup_thumbnail(
                pool,
                inner.get("name").and_then(Value::as_str),
                content_type,
            )
            .await;
            map.insert("thumbnail_image".to_owned(), Value::String(thumb));
            map.insert(
                t.to_owned(),
                json!({ "content_id": content_id, "content_type": ppv_content_type }),
            );
        }
        Some("rent_expiry_reminder") => {
            map.insert("rent_expiry_reminder".to_owned(), id);
        }
        Some("new_subscription" | "expiry_plan" | "subscription_expiry_reminder") => {
            map.insert(
                "thumbnail_image".to_owned(),
                Value::String(asset_fallback(
                    "default-image/Default-Subscription-Image.png",
                )),
            );
            map.insert(
                "new_subscription".to_owned(),
                json!({ "subscription_id": id }),
            );
        }
        Some("upcoming") => {
            let thumb = lookup_thumbnail(
                pool,
                inner.get("name").and_then(Value::as_str),
                content_type,
            )
            .await;
            map.insert("thumbnail_image".to_owned(), Value::String(thumb));
            map.insert(
                "upcoming_data".to_owned(),
                json!({
                    "entertainment_id": id,
                    "content_type": content_type,
                    "release_date": inner.get("release_date").cloned().unwrap_or(Value::Null),
                }),
            );
        }
        Some("continue_watch") => {
            let thumb = lookup_thumbnail(
                pool,
                inner.get("name").and_then(Value::as_str),
                content_type,
            )
            .await;
            map.insert("thumbnail_image".to_owned(), Value::String(thumb));
            map.insert(
                "continue_watch_data".to_owned(),
                json!({ "entertainment_id": id, "content_type": content_type }),
            );
        }
        _ => {
            let loader_gif: Option<Option<String>> = sqlx::query_scalar(
                "SELECT val FROM settings WHERE name = 'loader_gif' AND deleted_at IS NULL LIMIT 1",
            )
            .fetch_optional(pool)
            .await
            .ok();
            let loader_url = loader_gif
                .flatten()
                .and_then(|v| storage_url(Some(&v), "image", "logos"))
                .unwrap_or_else(|| asset_fallback("img/logo/loader.gif"));
            map.insert("thumbnail_image".to_owned(), Value::String(loader_url));
        }
    }
    map
}

async fn notification_list(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<NotificationListQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let _ = sqlx::query("UPDATE users SET last_notification_seen = UTC_TIMESTAMP() WHERE id = ?")
        .bind(user.id)
        .execute(&state.pool)
        .await;

    if query.r#type.as_deref() == Some("mark_as_read") {
        sqlx::query(
            "UPDATE notifications SET read_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
             WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL",
        )
        .bind(USER_MORPH)
        .bind(user.id)
        .execute(&state.pool)
        .await?;
    }

    let rows: Vec<NotificationRow> = sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? \
         ORDER BY created_at DESC LIMIT 100",
    )
    .bind(USER_MORPH)
    .bind(user.id)
    .fetch_all(&state.pool)
    .await?;

    let unread_count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications \
         WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user.id)
    .fetch_one(&state.pool)
    .await?;

    let mut final_data = Vec::with_capacity(rows.len());
    for row in rows {
        let data = parse_notification_json(&row.data);
        let inner = data.get("data").cloned().unwrap_or_else(|| json!({}));
        let notif_type = inner.get("notification_type").and_then(Value::as_str);
        let content_id = match notif_type {
            Some("season_add" | "episode_add") => {
                inner.get("tv_show_id").cloned().unwrap_or(Value::Null)
            }
            _ => inner.get("id").cloned().unwrap_or(Value::Null),
        };
        let mut inner_merged = Map::new();
        inner_merged.insert("id".to_owned(), content_id.clone());
        inner_merged.insert(
            "notification_type".to_owned(),
            inner
                .get("notification_type")
                .cloned()
                .unwrap_or(Value::Null),
        );
        inner_merged.insert(
            "subject".to_owned(),
            data.get("subject").cloned().unwrap_or(Value::Null),
        );
        inner_merged.insert(
            "description".to_owned(),
            inner.get("message").cloned().unwrap_or(Value::Null),
        );
        let thumb_data = build_thumb_data(&state.pool, notif_type, &data, &inner).await;
        for (k, v) in thumb_data {
            inner_merged.insert(k, v);
        }

        final_data.push(json!({
            "notification_id": row.id,
            "id": row.notifiable_id,
            "content_id": content_id,
            "tv_show_id": inner.get("tv_show_id").cloned().unwrap_or(Value::Null),
            "title": data.get("subject").cloned().unwrap_or(Value::Null),
            "message": data.get("message").cloned().or_else(|| inner.get("message").cloned()).unwrap_or(Value::Null),
            "notification_type": notif_type,
            "is_already_read": if row.read_at.is_some() { 1 } else { 0 },
            "data": Value::Object(inner_merged),
            "date_time": row.created_at.map(|d| d.and_utc().to_rfc3339()),
        }));
    }

    Ok(Json(json!({
        "notification_data": final_data,
        "unread_notification_count": unread_count,
        "message": "Mark read",
        "status": true,
    })))
}

async fn notification_count(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = authenticate(&state, &headers).await?;
    let count: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications \
         WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user.id)
    .fetch_one(&state.pool)
    .await?;

    Ok(Json(json!({ "status": true, "data": count })))
}

async fn mark_all_as_read(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    sqlx::query(
        "UPDATE notifications SET read_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user.id)
    .execute(&state.pool)
    .await?;

    Ok(ok_response(
        "Mark read",
        json!({ "unread_notification_count": 0 }),
    ))
}

async fn mark_as_read(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(id): Path<String>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    let exists: Option<String> = sqlx::query_scalar(
        "SELECT id FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ? LIMIT 1",
    )
    .bind(&id)
    .bind(USER_MORPH)
    .bind(user.id)
    .fetch_optional(&state.pool)
    .await?;
    if exists.is_none() {
        return Err(ApiError::NotFound);
    }

    sqlx::query(
        "UPDATE notifications SET read_at = COALESCE(read_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(&id)
    .bind(USER_MORPH)
    .bind(user.id)
    .execute(&state.pool)
    .await?;

    Ok(ok_response("Mark read", Value::Null))
}

#[derive(Deserialize)]
struct DeleteNotificationBody {
    r#type: Option<String>,
    id: Option<String>,
}

async fn delete_notification(
    State(state): State<AppState>,
    headers: HeaderMap,
    Json(body): Json<DeleteNotificationBody>,
) -> Result<(StatusCode, Json<Value>), ApiError> {
    let user = authenticate(&state, &headers).await?;
    if body.r#type.as_deref() == Some("all") {
        sqlx::query("DELETE FROM notifications WHERE notifiable_type = ? AND notifiable_id = ?")
            .bind(USER_MORPH)
            .bind(user.id)
            .execute(&state.pool)
            .await?;
        return Ok(ok_response(
            "All notifications deleted successfully.",
            Value::Null,
        ));
    }

    let Some(ids_raw) = body.id.as_deref().filter(|s| !s.trim().is_empty()) else {
        return Err(ApiError::BadRequest("invalid request"));
    };

    let ids: Vec<&str> = ids_raw
        .split(',')
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .collect();
    if ids.is_empty() {
        return Err(ApiError::BadRequest("invalid request"));
    }

    let mut tx = state.pool.begin().await?;
    for id in ids {
        let res = sqlx::query(
            "DELETE FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
        )
        .bind(id)
        .bind(USER_MORPH)
        .bind(user.id)
        .execute(&mut *tx)
        .await?;
        if res.rows_affected() == 0 {
            return Err(ApiError::NotFound);
        }
    }
    tx.commit().await?;

    Ok(ok_response(
        "Notification deleted successfully.",
        Value::Null,
    ))
}

// ---------------------------------------------------------------------------
// Admin Notifications
// ---------------------------------------------------------------------------

#[derive(Default, Deserialize)]
struct AdminNotificationQuery {
    status: Option<String>,
    page: Option<u64>,
    per_page: Option<u64>,
}

async fn admin_counts_for_user(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let all: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND archived_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    let unread: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND archived_at IS NULL AND read_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    let archived: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND archived_at IS NOT NULL",
    )
    .bind(USER_MORPH)
    .bind(user_id)
    .fetch_one(pool)
    .await?;
    Ok(json!({ "all": all, "unread": unread, "archived": archived }))
}

fn humanize_notification(value: &str) -> String {
    let replaced = value.replace(['_', '-'], " ");
    let mut chars = replaced.chars();
    match chars.next() {
        None => String::new(),
        Some(first) => first.to_uppercase().collect::<String>() + chars.as_str(),
    }
}

fn strip_tags_simple(input: &str) -> String {
    let mut out = String::with_capacity(input.len());
    let mut in_tag = false;
    for ch in input.chars() {
        match ch {
            '<' => in_tag = true,
            '>' => in_tag = false,
            _ if !in_tag => out.push(ch),
            _ => {}
        }
    }
    out.trim().to_owned()
}

fn present_admin_notification(row: &NotificationRow) -> Value {
    let data = parse_notification_json(&row.data);
    let nested = data.get("data").cloned().unwrap_or_else(|| json!({}));
    let class_base = row.r#type.rsplit('\\').next().unwrap_or(&row.r#type);
    let notif_type = nested
        .get("notification_type")
        .and_then(Value::as_str)
        .or_else(|| data.get("notification_type").and_then(Value::as_str))
        .unwrap_or(class_base);
    let subject = data
        .get("subject")
        .and_then(Value::as_str)
        .or_else(|| nested.get("subject").and_then(Value::as_str))
        .filter(|s| !s.is_empty());
    let title = subject
        .map(strip_tags_simple)
        .unwrap_or_else(|| strip_tags_simple(&humanize_notification(notif_type)));
    let message = nested
        .get("message")
        .and_then(Value::as_str)
        .or_else(|| data.get("message").and_then(Value::as_str))
        .or_else(|| data.get("description").and_then(Value::as_str))
        .map(strip_tags_simple)
        .unwrap_or_default();

    json!({
        "id": row.id,
        "title": title,
        "message": message,
        "category": humanize_notification(notif_type),
        "created_at": row.created_at.map(|d| d.and_utc().to_rfc3339()),
        "read_at": row.read_at.map(|d| d.and_utc().to_rfc3339()),
        "archived_at": row.archived_at.map(|d| d.and_utc().to_rfc3339()),
    })
}

async fn admin_notification_counts(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    let counts = admin_counts_for_user(&state.pool, user.id).await?;
    Ok(Json(json!({ "data": counts })))
}

async fn admin_notifications_index(
    State(state): State<AppState>,
    headers: HeaderMap,
    Query(query): Query<AdminNotificationQuery>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    let status = query.status.as_deref().unwrap_or("all");
    if !matches!(status, "all" | "unread" | "archived") {
        return Err(ApiError::BadRequest("invalid status filter"));
    }
    let per_page_req = query.per_page.map(|p| p.min(50));
    let (page, per_page, offset) = pagination_bounds(query.page, per_page_req, 20);

    let where_clause = match status {
        "archived" => "archived_at IS NOT NULL",
        "unread" => "archived_at IS NULL AND read_at IS NULL",
        _ => "archived_at IS NULL",
    };

    let count_sql = format!(
        "SELECT COUNT(*) FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND {where_clause}"
    );
    let total: i64 = sqlx::query_scalar(&count_sql)
        .bind(USER_MORPH)
        .bind(user.id)
        .fetch_one(&state.pool)
        .await?;

    let list_sql = format!(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND {where_clause} \
         ORDER BY created_at DESC LIMIT ? OFFSET ?"
    );
    let rows: Vec<NotificationRow> = sqlx::query_as(&list_sql)
        .bind(USER_MORPH)
        .bind(user.id)
        .bind(per_page)
        .bind(offset)
        .fetch_all(&state.pool)
        .await?;

    let data: Vec<Value> = rows.iter().map(present_admin_notification).collect();
    let counts = admin_counts_for_user(&state.pool, user.id).await?;
    let last_page = ((total as u64).max(1)).div_ceil(per_page);

    Ok(Json(json!({
        "data": data,
        "counts": counts,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    })))
}

async fn admin_notifications_mark_all_read(
    State(state): State<AppState>,
    headers: HeaderMap,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    sqlx::query(
        "UPDATE notifications SET read_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE notifiable_type = ? AND notifiable_id = ? AND read_at IS NULL AND archived_at IS NULL",
    )
    .bind(USER_MORPH)
    .bind(user.id)
    .execute(&state.pool)
    .await?;
    Ok(Json(
        json!({ "message": "Unread notifications marked as read." }),
    ))
}

async fn fetch_own_admin_notification(
    pool: &MySqlPool,
    user: &AuthUser,
    id: &str,
) -> Result<NotificationRow, ApiError> {
    sqlx::query_as(
        "SELECT id, type, notifiable_id, data, read_at, archived_at, created_at, updated_at \
         FROM notifications WHERE id = ? AND notifiable_type = ? AND notifiable_id = ? LIMIT 1",
    )
    .bind(id)
    .bind(USER_MORPH)
    .bind(user.id)
    .fetch_optional(pool)
    .await?
    .ok_or(ApiError::NotFound)
}

async fn admin_notification_mark_read(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(notification): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    let _ = fetch_own_admin_notification(&state.pool, &user, &notification).await?;
    sqlx::query(
        "UPDATE notifications SET read_at = COALESCE(read_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(&notification)
    .bind(USER_MORPH)
    .bind(user.id)
    .execute(&state.pool)
    .await?;
    let updated = fetch_own_admin_notification(&state.pool, &user, &notification).await?;
    Ok(Json(
        json!({ "data": present_admin_notification(&updated) }),
    ))
}

async fn admin_notification_archive(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(notification): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    let _ = fetch_own_admin_notification(&state.pool, &user, &notification).await?;
    sqlx::query(
        "UPDATE notifications \
         SET read_at = COALESCE(read_at, UTC_TIMESTAMP()), \
             archived_at = COALESCE(archived_at, UTC_TIMESTAMP()), \
             updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(&notification)
    .bind(USER_MORPH)
    .bind(user.id)
    .execute(&state.pool)
    .await?;
    let updated = fetch_own_admin_notification(&state.pool, &user, &notification).await?;
    Ok(Json(
        json!({ "data": present_admin_notification(&updated) }),
    ))
}

async fn admin_notification_restore(
    State(state): State<AppState>,
    headers: HeaderMap,
    Path(notification): Path<String>,
) -> Result<Json<Value>, ApiError> {
    let user = require_admin_permission(&state, &headers, None).await?;
    let _ = fetch_own_admin_notification(&state.pool, &user, &notification).await?;
    sqlx::query(
        "UPDATE notifications SET archived_at = NULL, updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND notifiable_type = ? AND notifiable_id = ?",
    )
    .bind(&notification)
    .bind(USER_MORPH)
    .bind(user.id)
    .execute(&state.pool)
    .await?;
    let updated = fetch_own_admin_notification(&state.pool, &user, &notification).await?;
    Ok(Json(
        json!({ "data": present_admin_notification(&updated) }),
    ))
}
