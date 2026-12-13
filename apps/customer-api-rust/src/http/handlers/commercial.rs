use std::collections::{HashMap, HashSet};

use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;

const SSLCOMMERZ_SETTING_KEYS: [&str; 4] = [
    "sslcommerz_enabled",
    "sslcommerz_sandbox",
    "sslcommerz_store_id",
    "sslcommerz_store_password",
];

#[derive(db::FromRow)]
struct PlanRecord {
    id: i64,
    public_id: Option<String>,
    name: String,
    name_translations: Option<String>,
    identifier: Option<String>,
    price: Option<f64>,
    discount: Option<i64>,
    discount_percentage: Option<f64>,
    total_price: Option<f64>,
    level: Option<i64>,
    duration: Option<String>,
    duration_value: Option<i64>,
    trial_days: Option<i64>,
    description: Option<String>,
    android_identifier: Option<String>,
    apple_identifier: Option<String>,
}

#[derive(db::FromRow)]
struct PlanLimitationRecord {
    plan_id: i64,
    limitation_slug: Option<String>,
    limit: Option<String>,
    limitation_value: Option<i64>,
}

#[derive(db::FromRow)]
struct SettingRow {
    name: String,
    val: Option<String>,
}

#[derive(Serialize)]
struct PlanLimitationItem {
    slug: Option<String>,
    limit: Option<String>,
    limitation_value: Option<i64>,
}

#[derive(Serialize)]
struct PlanItem {
    plan_id: i64,
    public_id: Option<String>,
    name: String,
    name_translations: serde_json::Value,
    localized_name: String,
    identifier: Option<String>,
    price: f64,
    currency: &'static str,
    pricing_country: &'static str,
    discount: Option<i64>,
    discount_percentage: f64,
    total_price: f64,
    level: Option<i64>,
    duration: Option<String>,
    duration_value: Option<i64>,
    trial_days: i64,
    description: String,
    plan_type: Vec<PlanLimitationItem>,
    android_identifier: Option<String>,
    apple_identifier: Option<String>,
}

#[derive(Serialize)]
struct SslcommerzPublicStatus {
    enabled: bool,
    sandbox: bool,
    currency: &'static str,
}

#[derive(Serialize)]
struct PaymentMethodsPayload {
    sslcommerz: SslcommerzPublicStatus,
    default_gateway: &'static str,
    currency: &'static str,
    country: &'static str,
    timezone: &'static str,
}

pub async fn plans(request: Request) -> laravel::Result<Json<serde_json::Value>> {
    let locale = resolve_locale(&request);

    let records: Vec<PlanRecord> = db::table("plan")
        .select([
            "id",
            "public_id",
            "name",
            "name_translations",
            "identifier",
            "CAST(price AS DOUBLE) as price",
            "discount",
            "CAST(discount_percentage AS DOUBLE) as discount_percentage",
            "CAST(total_price AS DOUBLE) as total_price",
            "level",
            "duration",
            "duration_value",
            "trial_days",
            "description",
            "android_identifier",
            "apple_identifier",
        ])
        .filter(col("status").eq(1))
        .filter(col("deleted_at").is_null())
        .order_by(col("level").asc())
        .order_by(col("id").asc())
        .limit(50)
        .get()
        .await?;

    let plan_ids: Vec<i64> = records.iter().map(|plan| plan.id).collect();
    let mut limitations_by_plan: HashMap<i64, Vec<PlanLimitationItem>> = HashMap::new();
    if !plan_ids.is_empty() {
        let rows: Vec<PlanLimitationRecord> = db::table("planlimitation_mapping")
            .select(["plan_id", "limitation_slug", "`limit`", "limitation_value"])
            .filter(col("plan_id").is_in(plan_ids))
            .filter(col("deleted_at").is_null())
            .order_by(col("id").asc())
            .get()
            .await?;

        for row in rows {
            limitations_by_plan
                .entry(row.plan_id)
                .or_default()
                .push(PlanLimitationItem {
                    slug: row.limitation_slug,
                    limit: row.limit,
                    limitation_value: row.limitation_value,
                });
        }
    }

    let items: Vec<PlanItem> = records
        .into_iter()
        .map(|plan| {
            let limitations = limitations_by_plan.remove(&plan.id).unwrap_or_default();
            map_plan(plan, limitations, &locale)
        })
        .collect();

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Plans retrieved successfully",
        "data": items,
    })))
}

pub async fn payment_methods() -> laravel::Result<Json<serde_json::Value>> {
    let rows: Vec<SettingRow> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(SSLCOMMERZ_SETTING_KEYS))
        .get()
        .await?;

    let settings: HashMap<String, Option<String>> = rows.into_iter().map(|row| (row.name, row.val)).collect();
    let payload = build_payment_methods(&settings);

    Ok(Json(serde_json::json!({
        "status": true,
        "message": "Payment methods retrieved successfully",
        "data": payload,
    })))
}

fn resolve_locale(request: &Request) -> String {
    let raw = request
        .header("app-locale")
        .or_else(|| request.header("global-localization"))
        .or_else(|| request.header("x-locale"))
        .or_else(|| request.header("accept-language"))
        .unwrap_or("en")
        .to_ascii_lowercase();

    if raw.starts_with("bn") {
        "bn".into()
    } else {
        "en".into()
    }
}

fn strip_tags(raw: &str) -> String {
    ammonia::Builder::new()
        .tags(HashSet::new())
        .clean(raw)
        .to_string()
        .trim()
        .to_owned()
}

fn map_plan(record: PlanRecord, limitations: Vec<PlanLimitationItem>, locale: &str) -> PlanItem {
    let translations = record
        .name_translations
        .as_deref()
        .and_then(|raw| serde_json::from_str::<serde_json::Value>(raw).ok())
        .unwrap_or_else(|| serde_json::json!({}));

    let localized_name = translations
        .get(locale)
        .and_then(|value| value.as_str())
        .filter(|value| !value.trim().is_empty())
        .map(str::to_owned)
        .unwrap_or_else(|| record.name.clone());

    let price = record.price.unwrap_or(0.0);
    let total_price = record.total_price.unwrap_or(price);

    PlanItem {
        plan_id: record.id,
        public_id: record.public_id,
        name: record.name,
        name_translations: translations,
        localized_name,
        identifier: record.identifier,
        price,
        currency: "BDT",
        pricing_country: "BD",
        discount: record.discount,
        discount_percentage: record.discount_percentage.unwrap_or(0.0),
        total_price,
        level: record.level,
        duration: record.duration,
        duration_value: record.duration_value,
        trial_days: record.trial_days.unwrap_or(0),
        description: strip_tags(record.description.as_deref().unwrap_or("")),
        plan_type: limitations,
        android_identifier: record.android_identifier,
        apple_identifier: record.apple_identifier,
    }
}

fn is_truthy(raw: Option<&str>) -> bool {
    matches!(
        raw.map(str::trim).unwrap_or("").to_ascii_lowercase().as_str(),
        "1" | "true" | "yes" | "on"
    )
}

fn has_non_empty(raw: Option<&str>) -> bool {
    raw.map(str::trim).is_some_and(|value| !value.is_empty())
}

fn build_payment_methods(settings: &HashMap<String, Option<String>>) -> PaymentMethodsPayload {
    let enabled_flag = is_truthy(settings.get("sslcommerz_enabled").and_then(|v| v.as_deref()));
    let configured = has_non_empty(settings.get("sslcommerz_store_id").and_then(|v| v.as_deref()))
        && has_non_empty(settings.get("sslcommerz_store_password").and_then(|v| v.as_deref()));
    let sandbox = settings
        .get("sslcommerz_sandbox")
        .and_then(|v| v.as_deref())
        .map(|val| is_truthy(Some(val)))
        .unwrap_or(true);

    PaymentMethodsPayload {
        sslcommerz: SslcommerzPublicStatus {
            enabled: enabled_flag && configured,
            sandbox,
            currency: "BDT",
        },
        default_gateway: "sslcommerz",
        currency: "BDT",
        country: "BD",
        timezone: "Asia/Dhaka",
    }
}

#[cfg(test)]
mod tests {
    use std::collections::HashMap;

    use super::{PlanRecord, build_payment_methods, map_plan};

    #[test]
    fn payment_methods_only_exposes_sslcommerz_booleans_and_no_secrets() {
        let mut settings = HashMap::new();
        settings.insert("sslcommerz_enabled".into(), Some("1".into()));
        settings.insert("sslcommerz_sandbox".into(), Some("1".into()));
        settings.insert("sslcommerz_store_id".into(), Some("secret_store_id".into()));
        settings.insert("sslcommerz_store_password".into(), Some("secret_password".into()));

        let payload = build_payment_methods(&settings);
        let serialized = serde_json::to_string(&payload).unwrap();
        assert!(!serialized.contains("secret_store_id"));
        assert!(!serialized.contains("secret_password"));

        let json = serde_json::to_value(payload).unwrap();
        assert_eq!(json["sslcommerz"]["enabled"], true);
        assert_eq!(json["sslcommerz"]["sandbox"], true);
        assert_eq!(json["default_gateway"], "sslcommerz");
        assert_eq!(json["currency"], "BDT");
        assert_eq!(json["timezone"], "Asia/Dhaka");
    }

    #[test]
    fn payment_methods_reports_disabled_when_credentials_are_missing() {
        let mut settings = HashMap::new();
        settings.insert("sslcommerz_enabled".into(), Some("1".into()));
        let payload = build_payment_methods(&settings);
        assert!(!payload.sslcommerz.enabled);
    }

    #[test]
    fn plan_mapping_strips_html_and_resolves_bangla_name() {
        let item = map_plan(
            PlanRecord {
                id: 3,
                public_id: Some("01a25c18-d790-7424-afbc-df0d16e7f515".into()),
                name: "Standard Monthly".into(),
                name_translations: Some("{\"en\":\"Standard Monthly\",\"bn\":\"স্ট্যান্ডার্ড মাসিক\"}".into()),
                identifier: Some("standard_monthly".into()),
                price: Some(299.0),
                discount: Some(0),
                discount_percentage: Some(0.0),
                total_price: Some(299.0),
                level: Some(2),
                duration: Some("month".into()),
                duration_value: Some(1),
                trial_days: Some(7),
                description: Some("<p>HD streaming</p>".into()),
                android_identifier: None,
                apple_identifier: None,
            },
            Vec::new(),
            "bn",
        );

        let json = serde_json::to_value(item).unwrap();
        assert_eq!(json["localized_name"], "স্ট্যান্ডার্ড মাসিক");
        assert_eq!(json["description"], "HD streaming");
        assert_eq!(json["currency"], "BDT");
        assert_eq!(json["trial_days"], 7);
    }
}
