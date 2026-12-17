use laravel::db::{self, col};
use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Value, json};

#[derive(db::FromRow, Serialize)]
struct PlanLevel {
    level: Option<i64>,
}

/// Return the subscription level assigned to a TV show, matching the legacy
/// customer endpoint's null response for a missing show or plan.
pub async fn show(Params(tvshow_id): Params<String>) -> laravel::Result<Json<Value>> {
    let row: Option<PlanLevel> = db::table("entertainments as e")
        .left_join("plan as p", col("p.id").eq(col("e.plan_id")))
        .select(["p.level as level"])
        .filter(col("e.id").eq(tvshow_id))
        .filter(col("e.deleted_at").is_null())
        .first()
        .await?;

    Ok(Json(json!({ "level": row.and_then(|record| record.level) })))
}

#[cfg(test)]
mod tests {
    use super::PlanLevel;

    #[test]
    fn absent_plan_serializes_as_null_like_the_php_endpoint() {
        let json = serde_json::to_value(PlanLevel { level: None }).unwrap();
        assert!(json["level"].is_null());
    }

    #[test]
    fn configured_plan_level_remains_an_integer() {
        let json = serde_json::to_value(PlanLevel { level: Some(3) }).unwrap();
        assert_eq!(json["level"], 3);
    }
}
