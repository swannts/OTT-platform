use sqlx::MySqlPool;

use crate::ApiError;

use super::models::SettingRow;

pub async fn fetch_short_drama_settings(pool: &MySqlPool) -> Result<Vec<SettingRow>, ApiError> {
    let rows: Vec<SettingRow> = sqlx::query_as(
        "SELECT name, val FROM settings WHERE deleted_at IS NULL AND name IN ('short_drama_feature_name', 'short_drama_feature_icon', 'short_drama_is_active') ORDER BY id",
    )
    .fetch_all(pool)
    .await?;

    Ok(rows)
}
