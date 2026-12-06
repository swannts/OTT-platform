use std::collections::HashMap;

use serde_json::{json, Map, Value};
use sqlx::MySqlPool;
use uuid::Uuid;

use crate::{
    shared::{pagination_bounds, revoke_sanctum_token, storage_url, USER_MORPH},
    ApiError,
};

use super::{
    models::{
        AdminNotificationQuery, DeleteNotificationBody, NotificationCreateBody,
        NotificationListQuery, NotificationRow, NotificationUpdateBody, SettingRow,
        SettingUpdateBody,
    },
    repository,
};

async fn load_all_settings(pool: &MySqlPool) -> Result<HashMap<String, String>, ApiError> {
    let rows = repository::fetch_all_setting_pairs(pool).await?;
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
    let row = repository::fetch_primary_currency(pool).await?;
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
    let rows = repository::fetch_active_taxes(pool).await?;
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
    let mobile_rows = repository::fetch_mobile_settings(pool).await?;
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

    let limit_rows = repository::fetch_plan_limitations(pool).await?;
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
        let count = repository::count_user_device(pool, user_id, dev_id).await?;
        i64::from(count > 0)
    } else {
        0
    };

    let plan_type = repository::fetch_active_subscription_plan_type(pool, user_id).await?;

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

pub async fn get_app_configuration(
    pool: &MySqlPool,
    user_id: Option<u64>,
    device_id: Option<&str>,
    device_type: Option<&str>,
    user_agent: Option<&str>,
) -> Result<Value, ApiError> {
    let settings = load_all_settings(pool).await?;
    let currency = load_currency(pool).await?;
    let taxes = load_taxes(pool).await?;
    let (enable_ads, continue_watch, enable_rate_us, is_casting, is_download) =
        load_mobile_and_plan_flags(pool).await?;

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

    if let Some(uid) = user_id {
        let (is_login, supported) =
            check_device_login_and_support(pool, uid, device_id, device_type, user_agent).await?;
        response.insert("is_login".to_owned(), json!(is_login));
        response.insert("is_device_supported".to_owned(), json!(supported));
    }

    Ok(Value::Object(response))
}

pub async fn get_app_configuration_v3(
    pool: &MySqlPool,
    user_id: Option<u64>,
    device_id: Option<&str>,
    device_type: Option<&str>,
    user_agent: Option<&str>,
) -> Result<Value, ApiError> {
    let settings = load_all_settings(pool).await?;
    let currency = load_currency(pool).await?;
    let taxes = load_taxes(pool).await?;
    let (enable_ads, continue_watch, enable_rate_us, is_casting, is_download) =
        load_mobile_and_plan_flags(pool).await?;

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

    if let Some(uid) = user_id {
        let (is_login, supported) =
            check_device_login_and_support(pool, uid, device_id, device_type, user_agent).await?;
        response.insert("is_login".to_owned(), json!(is_login));
        response.insert(
            "is_device_supported".to_owned(),
            json!(i64::from(supported)),
        );
    }

    Ok(Value::Object(response))
}

pub async fn store_access_token(pool: &MySqlPool, user_id: u64, body: Value) {
    if let Some(device_token) = body
        .get("device_token")
        .or_else(|| body.get("fcm_token"))
        .and_then(Value::as_str)
    {
        repository::update_user_fcm_token(pool, user_id, device_token).await;
    }
}

pub async fn token_revoke(pool: &MySqlPool, token_id: u64) -> Result<(), ApiError> {
    revoke_sanctum_token(pool, token_id).await
}

pub async fn optimize_tables(pool: &MySqlPool) -> Result<Value, ApiError> {
    let tables = repository::show_tables(pool).await?;

    let mut analyze_map = Map::new();
    let mut optimize_map = Map::new();

    for table in tables {
        if !table.chars().all(|c| c.is_ascii_alphanumeric() || c == '_') {
            continue;
        }
        let a_ok = repository::analyze_table(pool, &table).await;
        let o_ok = repository::optimize_table(pool, &table).await;
        analyze_map.insert(table.clone(), json!([{ "Table": table, "Op": "analyze", "Msg_type": "status", "Msg_text": if a_ok { "OK" } else { "Failed" } }]));
        optimize_map.insert(table, json!([{ "Op": "optimize", "Msg_type": "status", "Msg_text": if o_ok { "OK" } else { "Failed" } }]));
    }

    Ok(json!({
        "ANALYZE": analyze_map,
        "OPTIMIZE": optimize_map,
    }))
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

pub async fn setting_index(pool: &MySqlPool) -> Result<Value, ApiError> {
    let rows = repository::fetch_all_settings(pool).await?;
    let data: Vec<Value> = rows.into_iter().map(present_setting).collect();
    Ok(json!({ "data": data, "status": true }))
}

pub async fn setting_store(
    pool: &MySqlPool,
    user_id: u64,
    body: Map<String, Value>,
) -> Result<Value, ApiError> {
    if body.is_empty() {
        return Err(ApiError::BadRequest("no settings provided"));
    }

    let mut tx = pool.begin().await?;
    if let (Some(Value::String(name)), Some(val)) = (body.get("name"), body.get("val")) {
        let val_str = match val {
            Value::String(s) => s.clone(),
            Value::Null => String::new(),
            other => other.to_string(),
        };
        let setting_type = body.get("type").and_then(Value::as_str).unwrap_or("string");
        let datatype = body.get("datatype").and_then(Value::as_str);
        repository::upsert_setting_tx(&mut tx, name, &val_str, setting_type, datatype, user_id)
            .await?;
    } else {
        for (key, val) in &body {
            let val_str = match val {
                Value::String(s) => s.clone(),
                Value::Null => String::new(),
                other => other.to_string(),
            };
            repository::upsert_setting_tx(&mut tx, key, &val_str, "string", None, user_id).await?;
        }
    }
    tx.commit().await?;

    Ok(json!({ "message": "Settings saved successfully.", "status": true }))
}

pub async fn setting_show(pool: &MySqlPool, id: u64) -> Result<Value, ApiError> {
    let row = repository::find_setting_by_id(pool, id)
        .await?
        .ok_or(ApiError::NotFound)?;
    Ok(json!({ "data": present_setting(row), "status": true }))
}

pub async fn setting_update(
    pool: &MySqlPool,
    user_id: u64,
    id: u64,
    body: SettingUpdateBody,
) -> Result<Value, ApiError> {
    let existing = repository::find_setting_by_id(pool, id)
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

    let updated =
        repository::update_setting(pool, id, new_name.as_deref(), new_val.as_deref(), user_id)
            .await?;

    Ok(json!({ "data": present_setting(updated), "status": true }))
}

pub async fn setting_destroy(pool: &MySqlPool, user_id: u64, id: u64) -> Result<Value, ApiError> {
    let affected = repository::soft_delete_setting(pool, id, user_id).await?;
    if affected == 0 {
        return Err(ApiError::NotFound);
    }
    Ok(json!({ "status": true, "message": "Setting deleted." }))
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

pub async fn notification_index(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let rows = repository::fetch_user_notifications(pool, user_id).await?;
    let data: Vec<Value> = rows.iter().map(present_notification_resource).collect();
    Ok(json!({ "data": data, "status": true }))
}

pub async fn notification_store(
    pool: &MySqlPool,
    user_id: u64,
    body: NotificationCreateBody,
) -> Result<Value, ApiError> {
    let id = Uuid::new_v4().to_string();
    let notif_type = body
        .r#type
        .unwrap_or_else(|| "App\\Notifications\\GeneralNotification".to_owned());
    let data_str = serde_json::to_string(&body.data.unwrap_or_else(|| json!({})))
        .map_err(|_| ApiError::BadRequest("invalid notification payload"))?;

    let row = repository::insert_notification(pool, &id, &notif_type, user_id, &data_str).await?;
    Ok(json!({ "data": present_notification_resource(&row), "status": true }))
}

pub async fn notification_show(
    pool: &MySqlPool,
    user_id: u64,
    id: &str,
) -> Result<Value, ApiError> {
    let row = repository::find_user_notification(pool, id, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    Ok(json!({ "data": present_notification_resource(&row), "status": true }))
}

pub async fn notification_update(
    pool: &MySqlPool,
    user_id: u64,
    id: &str,
    body: NotificationUpdateBody,
) -> Result<Value, ApiError> {
    let existing = repository::find_user_notification(pool, id, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;

    let data_str = match body.data {
        Some(v) => serde_json::to_string(&v)
            .map_err(|_| ApiError::BadRequest("invalid notification payload"))?,
        None => existing.data,
    };

    let updated =
        repository::update_notification_data_and_read(pool, id, &data_str, body.read).await?;
    Ok(json!({ "data": present_notification_resource(&updated), "status": true }))
}

pub async fn notification_destroy(
    pool: &MySqlPool,
    user_id: u64,
    id: &str,
) -> Result<Value, ApiError> {
    let affected = repository::delete_user_notification(pool, id, user_id).await?;
    if affected == 0 {
        return Err(ApiError::NotFound);
    }
    Ok(json!({ "status": true, "message": "Notification deleted successfully." }))
}

async fn lookup_thumbnail(pool: &MySqlPool, name: Option<&str>, content_type: &str) -> String {
    let Some(name) = name.filter(|n| !n.trim().is_empty()) else {
        return asset_fallback("default-image/Default-Image.jpg");
    };
    if !matches!(
        content_type,
        "movie" | "tv_show" | "episode" | "season" | "video"
    ) {
        return asset_fallback("default-image/Default-Image.jpg");
    }
    let poster = repository::fetch_poster_url_by_name(pool, content_type, name).await;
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
            let loader_gif = repository::fetch_loader_gif_setting(pool).await;
            let loader_url = loader_gif
                .flatten()
                .and_then(|v| storage_url(Some(&v), "image", "logos"))
                .unwrap_or_else(|| asset_fallback("img/logo/loader.gif"));
            map.insert("thumbnail_image".to_owned(), Value::String(loader_url));
        }
    }
    map
}

pub async fn notification_list(
    pool: &MySqlPool,
    user_id: u64,
    query: NotificationListQuery,
) -> Result<Value, ApiError> {
    repository::touch_last_notification_seen(pool, user_id).await;

    if query.r#type.as_deref() == Some("mark_as_read") {
        repository::mark_all_user_notifications_read(pool, user_id).await?;
    }

    let rows = repository::fetch_user_notifications(pool, user_id).await?;
    let unread_count = repository::count_unread_notifications(pool, user_id).await?;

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
        let thumb_data = build_thumb_data(pool, notif_type, &data, &inner).await;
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

    Ok(json!({
        "notification_data": final_data,
        "unread_notification_count": unread_count,
        "message": "Mark read",
        "status": true,
    }))
}

pub async fn notification_count(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let count = repository::count_unread_notifications(pool, user_id).await?;
    Ok(json!({ "status": true, "data": count }))
}

pub async fn mark_all_as_read(pool: &MySqlPool, user_id: u64) -> Result<(), ApiError> {
    repository::mark_all_user_notifications_read(pool, user_id).await
}

pub async fn mark_as_read(pool: &MySqlPool, user_id: u64, id: &str) -> Result<(), ApiError> {
    if !repository::notification_exists_for_user(pool, id, user_id).await? {
        return Err(ApiError::NotFound);
    }
    repository::mark_notification_read(pool, id, user_id).await
}

pub async fn delete_notification(
    pool: &MySqlPool,
    user_id: u64,
    body: DeleteNotificationBody,
) -> Result<&'static str, ApiError> {
    if body.r#type.as_deref() == Some("all") {
        repository::delete_all_user_notifications(pool, user_id).await?;
        return Ok("All notifications deleted successfully.");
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

    let mut tx = pool.begin().await?;
    for id in ids {
        let affected = repository::delete_user_notification_tx(&mut tx, id, user_id).await?;
        if affected == 0 {
            return Err(ApiError::NotFound);
        }
    }
    tx.commit().await?;

    Ok("Notification deleted successfully.")
}

async fn admin_counts_for_user(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let (all, unread, archived) =
        repository::fetch_admin_notification_counts(pool, user_id).await?;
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

pub async fn admin_notification_counts(pool: &MySqlPool, user_id: u64) -> Result<Value, ApiError> {
    let counts = admin_counts_for_user(pool, user_id).await?;
    Ok(json!({ "data": counts }))
}

pub async fn admin_notifications_index(
    pool: &MySqlPool,
    user_id: u64,
    query: AdminNotificationQuery,
) -> Result<Value, ApiError> {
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

    let (total, rows) = repository::list_admin_notifications_paginated(
        pool,
        user_id,
        where_clause,
        per_page,
        offset,
    )
    .await?;

    let data: Vec<Value> = rows.iter().map(present_admin_notification).collect();
    let counts = admin_counts_for_user(pool, user_id).await?;
    let last_page = ((total as u64).max(1)).div_ceil(per_page);

    Ok(json!({
        "data": data,
        "counts": counts,
        "meta": {
            "current_page": page,
            "last_page": last_page,
            "per_page": per_page,
            "total": total,
        }
    }))
}

pub async fn admin_notifications_mark_all_read(
    pool: &MySqlPool,
    user_id: u64,
) -> Result<Value, ApiError> {
    repository::mark_all_admin_notifications_read(pool, user_id).await?;
    Ok(json!({ "message": "Unread notifications marked as read." }))
}

pub async fn admin_notification_mark_read(
    pool: &MySqlPool,
    user_id: u64,
    notification: &str,
) -> Result<Value, ApiError> {
    let _ = repository::find_user_notification(pool, notification, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    repository::mark_notification_read(pool, notification, user_id).await?;
    let updated = repository::find_user_notification(pool, notification, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    Ok(json!({ "data": present_admin_notification(&updated) }))
}

pub async fn admin_notification_archive(
    pool: &MySqlPool,
    user_id: u64,
    notification: &str,
) -> Result<Value, ApiError> {
    let _ = repository::find_user_notification(pool, notification, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    repository::archive_admin_notification(pool, notification, user_id).await?;
    let updated = repository::find_user_notification(pool, notification, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    Ok(json!({ "data": present_admin_notification(&updated) }))
}

pub async fn admin_notification_restore(
    pool: &MySqlPool,
    user_id: u64,
    notification: &str,
) -> Result<Value, ApiError> {
    let _ = repository::find_user_notification(pool, notification, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    repository::restore_admin_notification(pool, notification, user_id).await?;
    let updated = repository::find_user_notification(pool, notification, user_id)
        .await?
        .ok_or(ApiError::NotFound)?;
    Ok(json!({ "data": present_admin_notification(&updated) }))
}
