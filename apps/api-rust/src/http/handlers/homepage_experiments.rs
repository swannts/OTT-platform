use laravel::db::{self, col};
use laravel::prelude::*;
use serde_json::{Value, json};

#[laravel::query]
pub struct ExperimentFilters {
    pub region: Option<String>,
    pub device: Option<String>,
}

#[derive(db::FromRow)]
struct ExperimentRecord {
    id: String,
    name: String,
    traffic_split_pct: i64,
    variant_a: Option<String>,
    variant_b: Option<String>,
}

pub async fn show(Query(filters): Query<ExperimentFilters>, request: Request) -> laravel::Result<Json<Value>> {
    let region = normalized_filter(filters.region.as_deref(), "BD").to_uppercase();
    let device = normalized_filter(filters.device.as_deref(), "web").to_lowercase();
    let experiment = db::table("homepage_experiments")
        .select(["id", "name", "traffic_split_pct", "variant_a", "variant_b"])
        .filter(col("status").eq("active"))
        .filter(col("target_region").eq(region))
        .filter(col("target_device").is_in(["all", device.as_str()]))
        .order_by(col("created_at").desc())
        .first::<ExperimentRecord>()
        .await?;

    let data = experiment.map(|record| {
        let viewer_ip = request.ip().to_string();
        let variant = assigned_variant(&record.id, &viewer_ip, record.traffic_split_pct);
        let config = if variant == "variant_a" {
            record.variant_a
        } else {
            record.variant_b
        };
        json!({
            "experiment_id": record.id,
            "name": record.name,
            "assigned_variant": variant,
            "config": config.as_deref().and_then(|raw| serde_json::from_str::<Value>(raw).ok()),
        })
    });

    Ok(Json(json!({ "data": data })))
}

fn normalized_filter<'a>(input: Option<&'a str>, default: &'a str) -> &'a str {
    match input.map(str::trim) {
        Some(value) if !value.is_empty() => value,
        _ => default,
    }
}

fn assigned_variant<'a>(experiment_id: &str, viewer_key: &str, traffic_split_pct: i64) -> &'a str {
    let bucket = crc32fast::hash(format!("{experiment_id}|{viewer_key}").as_bytes()) % 100;
    if i64::from(bucket) < traffic_split_pct {
        "variant_a"
    } else {
        "variant_b"
    }
}

#[cfg(test)]
mod tests {
    use super::{assigned_variant, normalized_filter};

    #[test]
    fn matches_php_anonymous_bucket_assignment() {
        let id = "00000000-0000-0000-0000-000000000001";
        assert_eq!(assigned_variant(id, "203.0.113.7", 49), "variant_b");
        assert_eq!(assigned_variant(id, "203.0.113.7", 50), "variant_a");
        assert_eq!(assigned_variant(id, "guest", 1), "variant_b");
        assert_eq!(assigned_variant(id, "guest", 2), "variant_a");
    }

    #[test]
    fn defaults_empty_region_and_device_like_php() {
        assert_eq!(normalized_filter(None, "BD"), "BD");
        assert_eq!(normalized_filter(Some("  "), "web"), "web");
        assert_eq!(normalized_filter(Some(" android "), "web"), "android");
    }
}
