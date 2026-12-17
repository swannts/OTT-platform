use super::events::AnalyticsEvent;
use laravel::db::{self, col};
use std::collections::{HashMap, HashSet};

#[derive(db::FromRow)]
struct DurationRecord {
    id: String,
    duration: Option<String>,
}

#[derive(db::FromRow)]
pub(super) struct IdRecord {
    pub(super) id: String,
}

pub(super) async fn load_content_durations(events: &[AnalyticsEvent]) -> laravel::Result<HashMap<String, Option<i64>>> {
    let mut ids_by_type: HashMap<&str, HashSet<String>> = HashMap::new();
    for event in events {
        if let (Some(kind), Some(id)) = (event.content_type.as_deref(), event.content_id.as_deref()) {
            ids_by_type.entry(kind).or_default().insert(id.to_owned());
        }
    }
    let mut durations = HashMap::new();
    let entertainment_ids: Vec<String> = ["movie", "tvshow", "trailer", "clip"]
        .iter()
        .flat_map(|kind| ids_by_type.get(kind).into_iter().flatten().cloned())
        .collect::<HashSet<_>>()
        .into_iter()
        .collect();
    if !entertainment_ids.is_empty() {
        let records: Vec<DurationRecord> = db::table("entertainments")
            .select(["id", "duration"])
            .filter(col("id").is_in(&entertainment_ids))
            .filter(col("deleted_at").is_null())
            .get()
            .await?;
        for record in records {
            for kind in ["movie", "tvshow", "trailer", "clip"] {
                durations.insert(
                    format!("{kind}:{}", record.id),
                    parse_duration(record.duration.as_deref()),
                );
            }
        }
    }
    for (kind, table) in [("episode", "episodes"), ("video", "videos")] {
        let ids: Vec<String> = ids_by_type.get(kind).into_iter().flatten().cloned().collect();
        if !ids.is_empty() {
            let records: Vec<DurationRecord> = db::table(table)
                .select(["id", "duration"])
                .filter(col("id").is_in(&ids))
                .filter(col("deleted_at").is_null())
                .get()
                .await?;
            for record in records {
                durations.insert(
                    format!("{kind}:{}", record.id),
                    parse_duration(record.duration.as_deref()),
                );
            }
        }
    }
    for (kind, table) in [("livetv", "live_tv_channel"), ("season", "seasons")] {
        let ids: Vec<String> = ids_by_type.get(kind).into_iter().flatten().cloned().collect();
        if !ids.is_empty() {
            let records: Vec<IdRecord> = db::table(table)
                .select(["id"])
                .filter(col("id").is_in(&ids))
                .filter(col("deleted_at").is_null())
                .get()
                .await?;
            for record in records {
                durations.insert(format!("{kind}:{}", record.id), None);
            }
        }
    }
    Ok(durations)
}

pub(super) fn parse_duration(value: Option<&str>) -> Option<i64> {
    let value = value?.trim();
    if value.is_empty() {
        return None;
    }
    if let Ok(seconds) = value.parse::<i64>() {
        return (seconds > 0).then_some(if seconds > 600 { seconds } else { seconds * 60 });
    }
    let parts: Vec<i64> = value.split(':').map(str::parse).collect::<Result<_, _>>().ok()?;
    match parts.as_slice() {
        [hours, minutes, seconds] => Some(hours * 3600 + minutes * 60 + seconds),
        [minutes, seconds] => Some(minutes * 60 + seconds),
        _ => None,
    }
}
