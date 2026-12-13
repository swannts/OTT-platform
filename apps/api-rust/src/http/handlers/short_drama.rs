use std::collections::HashMap;
use std::path::Path;

use laravel::db::{self, col};
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::http::assets::public_asset_url;

const SETTING_KEYS: [&str; 3] = [
    "short_drama_feature_name",
    "short_drama_feature_icon",
    "short_drama_is_active",
];

#[derive(db::FromRow)]
struct SettingRow {
    name: String,
    val: Option<String>,
}

pub async fn show() -> laravel::Result<Json<Value>> {
    let data = if addon_present() {
        let rows: Vec<SettingRow> = db::table("settings")
            .select(["name", "val"])
            .filter(col("name").is_in(SETTING_KEYS))
            .filter(col("deleted_at").is_null())
            .order_by(col("id").asc())
            .get()
            .await?;
        let mut settings = HashMap::new();
        for row in rows {
            if let Some(value) = row.val {
                settings.entry(row.name).or_insert(value);
            }
        }
        enabled_config(&settings)
    } else {
        json!({ "feature_name": "Shorts", "feature_icon": null, "is_active": false })
    };

    Ok(Json(json!({
        "status": true,
        "message": "Short Drama config loaded",
        "data": data,
    })))
}

fn addon_present() -> bool {
    let status_file =
        std::env::var("PHP_MODULES_STATUS_FILE").unwrap_or_else(|_| "/var/www/html/modules_statuses.json".to_owned());
    let module_file = std::env::var("PHP_SHORT_DRAMA_MODULE_FILE")
        .unwrap_or_else(|_| "/var/www/html/Modules/ShortDrama/module.json".to_owned());
    let Ok(statuses) = std::fs::read_to_string(status_file) else {
        return false;
    };
    let Ok(statuses) = serde_json::from_str::<Value>(&statuses) else {
        return false;
    };
    addon_enabled(&statuses, Path::new(&module_file).is_file())
}

fn addon_enabled(statuses: &Value, module_file_present: bool) -> bool {
    module_file_present && statuses.get("ShortDrama").is_some_and(php_truthy)
}

fn php_truthy(value: &Value) -> bool {
    match value {
        Value::Null => false,
        Value::Bool(value) => *value,
        Value::Number(value) => value.as_f64().is_some_and(|number| number != 0.0),
        Value::String(value) => !value.is_empty() && value != "0",
        Value::Array(value) => !value.is_empty(),
        Value::Object(value) => !value.is_empty(),
    }
}

fn enabled_config(settings: &HashMap<String, String>) -> Value {
    let feature_name = settings
        .get("short_drama_feature_name")
        .map(String::as_str)
        .unwrap_or("Short Drama");
    let feature_icon = settings
        .get("short_drama_feature_icon")
        .filter(|value| !value.is_empty() && value.as_str() != "0")
        .and_then(|value| public_asset_url(Some(value.clone()), "short-drama", "image"));
    let is_active = settings
        .get("short_drama_is_active")
        .is_none_or(|value| !value.is_empty() && value != "0");
    json!({ "feature_name": feature_name, "feature_icon": feature_icon, "is_active": is_active })
}

#[cfg(test)]
mod tests {
    use std::collections::HashMap;

    use serde_json::json;

    use super::{addon_enabled, enabled_config};

    #[test]
    fn addon_requires_php_registration_and_module_files() {
        assert!(!addon_enabled(&json!({ "ShortDrama": true }), false));
        assert!(!addon_enabled(&json!({ "ShortDrama": false }), true));
        assert!(addon_enabled(&json!({ "ShortDrama": true }), true));
        assert!(addon_enabled(&json!({ "ShortDrama": 1 }), true));
    }

    #[test]
    fn active_setting_uses_php_boolean_casting() {
        let mut settings = HashMap::new();
        assert_eq!(enabled_config(&settings)["is_active"], true);
        settings.insert("short_drama_is_active".to_owned(), "0".to_owned());
        assert_eq!(enabled_config(&settings)["is_active"], false);
        settings.insert("short_drama_is_active".to_owned(), "false".to_owned());
        assert_eq!(enabled_config(&settings)["is_active"], true);
    }
}
