use sqlx::{MySql, MySqlPool, QueryBuilder};

use super::models::{CastCrewQuery, CastCrewRow};

pub async fn fetch_castcrew(
    pool: &MySqlPool,
    query: &CastCrewQuery,
    limit: i64,
    offset: i64,
) -> Result<Vec<CastCrewRow>, sqlx::Error> {
    // Laravel resets search and type when entertainment_id is literally "all".
    let reset_filters = query.entertainment_id.as_deref() == Some("all");
    let mut builder = QueryBuilder::<MySql>::new(
        "SELECT CAST(c.id AS CHAR) AS id, c.name, c.type, c.bio, c.place_of_birth, \
         DATE_FORMAT(c.dob, '%Y-%m-%d') AS dob, c.designation, c.file_url \
         FROM cast_crew c WHERE c.deleted_at IS NULL",
    );
    if !reset_filters {
        if let Some(search) = query.search.as_ref() {
            builder
                .push(" AND c.name LIKE ")
                .push_bind(format!("%{search}%"));
        }
        if let Some(kind) = query.r#type.as_ref() {
            builder.push(" AND c.type = ").push_bind(kind);
        }
        if let Some(entertainment_id) = query
            .entertainment_id
            .as_deref()
            .filter(|id| !id.is_empty())
        {
            builder.push(
                " AND EXISTS (SELECT 1 FROM entertainment_talent_mapping m \
                 WHERE m.talent_id = c.id AND m.deleted_at IS NULL AND m.entertainment_id = ",
            );
            builder.push_bind(entertainment_id).push(")");
        }
    }
    builder
        .push(" ORDER BY c.updated_at DESC LIMIT ")
        .push_bind(limit)
        .push(" OFFSET ")
        .push_bind(offset);

    builder.build_query_as().fetch_all(pool).await
}

pub async fn fetch_date_format(pool: &MySqlPool) -> Result<Option<String>, sqlx::Error> {
    Ok(sqlx::query_scalar(
        "SELECT val FROM settings WHERE name = 'default_date_format' \
         AND datatype = 'misc' AND deleted_at IS NULL LIMIT 1",
    )
    .fetch_optional(pool)
    .await?
    .flatten())
}
