use sqlx::MySqlPool;

use crate::ApiError;

use super::models::SettingRow;

pub async fn fetch_branding_settings(pool: &MySqlPool) -> Result<Vec<SettingRow>, ApiError> {
    let rows = sqlx::query_as::<_, SettingRow>(
        "SELECT name, val FROM settings WHERE deleted_at IS NULL AND name IN \
         ('app_name', 'user_app_name', 'short_description', 'inquriy_email', \
          'helpline_number', 'copyright_text')",
    )
    .fetch_all(pool)
    .await?;

    Ok(rows)
}
