use serde_json::Value;

pub(super) fn stream_limit(plan_type: Option<String>) -> Option<i64> {
    fn find(value: &Value) -> Option<i64> {
        match value {
            Value::Object(object) => {
                if object
                    .get("slug")
                    .and_then(Value::as_str)
                    .is_some_and(|slug| matches!(slug, "simultaneous-streams" | "concurrent-streams"))
                {
                    let enabled = object
                        .get("limitation_value")
                        .is_some_and(|v| v == true || v.as_i64() == Some(1) || v.as_str() == Some("1"));
                    if enabled {
                        let raw = object.get("limit")?;
                        let raw = raw.get("value").unwrap_or(raw);
                        return raw.as_i64().or_else(|| raw.as_str()?.parse().ok());
                    }
                }
                object.values().find_map(find)
            }
            Value::Array(items) => items.iter().find_map(find),
            _ => None,
        }
    }
    find(&serde_json::from_str(&plan_type?).ok()?)
}

#[cfg(test)]
mod tests {
    use super::stream_limit;

    #[test]
    fn reads_enabled_nested_limits_only() {
        let plan = r#"[{"slug":"concurrent-streams","limitation_value":1,"limit":{"value":"3"}}]"#;
        assert_eq!(stream_limit(Some(plan.to_owned())), Some(3));
        assert_eq!(stream_limit(Some(plan.replace(":1,", ":0,"))), None);
        assert_eq!(stream_limit(Some("bad json".into())), None);
    }
}
