use chrono::NaiveDateTime;
use serde_json::Value;
use sqlx::{MySql, MySqlConnection, MySqlPool, QueryBuilder, Transaction};

use super::models::{
    ArchivedQuery, ContractInput, ContractRow, ContractsQuery, LargestAssetRow, LiveChannelRow,
    MediaAssetRow, MediaAssetsQuery, ProcessingJobJoinRow, ProcessingJobsQuery, RecentFailureRow,
    RecentUploadRow, ScheduleInput, ScheduleRow, SchedulesQuery, StorageGroupRow, SubmissionRow,
    UploadSessionRow, VersionRow, VideoInput, VideoRow, VideosIndexQuery,
};

const ASSET_SELECT_COLS: &str = "id, replaces_asset_id, version, is_active_version, category, display_name, description, \
    original_name, disk, source_path, rendition_path, mime_type, extension, size_bytes, sha256, status, upload_status, \
    processing_provider, delivery_provider, provider_video_id, provider_library_id, provider_status, provider_error_code, \
    provider_metadata, provider_synced_at, metadata, tracks, quality_status, quality_notes, quality_reviewed_at, \
    failure_code, ready_at, uploaded_by, archived_at, archive_reason, created_at, updated_at";

const VIDEO_SELECT_COLS: &str = "v.id, v.name, v.name_bn, v.slug, v.description, v.description_bn, v.short_desc, \
    v.poster_url, v.poster_tv_url, v.thumbnail_url, v.duration, v.release_date, v.access, v.plan_id, \
    p.name AS plan_name, p.level AS plan_level, v.IMDb_rating AS imdb_rating, v.content_rating, \
    v.is_restricted, v.price, v.purchase_type, v.access_duration, v.discount, v.available_for, \
    v.status, v.media_asset_id, v.updated_at";

#[allow(clippy::too_many_arguments)]
pub async fn record_audit(
    executor: &mut MySqlConnection,
    actor_id: u64,
    action: &str,
    resource_type: Option<&str>,
    resource_id: Option<&str>,
    request_id: &str,
    before: Option<Value>,
    after: Option<Value>,
    outcome: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO admin_audit_logs \
         (actor_id, action, resource_type, resource_id, request_id, before_values, after_values, outcome, created_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())",
    )
    .bind(actor_id)
    .bind(action)
    .bind(resource_type)
    .bind(resource_id)
    .bind(request_id)
    .bind(before.map(|v| v.to_string()))
    .bind(after.map(|v| v.to_string()))
    .bind(outcome)
    .execute(executor)
    .await?;
    Ok(())
}

pub async fn table_exists(pool: &MySqlPool, table: &str) -> bool {
    sqlx::query_scalar::<_, i64>(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?",
    )
    .bind(table)
    .fetch_one(pool)
    .await
    .unwrap_or(0)
        > 0
}

// ---------------------------------------------------------------------------
// Bunny Sync & Webhook
// ---------------------------------------------------------------------------

pub async fn mark_bunny_sync_attempted(pool: &MySqlPool, asset_id: u64) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_assets SET provider_sync_attempted_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(asset_id)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn mark_bunny_asset_missing(pool: &MySqlPool, asset_id: u64) -> Result<(), sqlx::Error> {
    let mut tx = pool.begin().await?;
    sqlx::query(
        "UPDATE media_assets SET provider_status = 'missing', provider_error_code = 'provider_video_missing', \
         provider_synced_at = UTC_TIMESTAMP(), status = 'failed', failure_code = 'provider_video_missing', \
         ready_at = NULL, rendition_path = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(asset_id)
    .execute(&mut *tx)
    .await?;
    sqlx::query(
        "UPDATE media_processing_jobs SET status = 'failed', failure_code = 'provider_video_missing', \
         completed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE media_asset_id = ? AND type = 'transcode' ORDER BY id DESC LIMIT 1",
    )
    .bind(asset_id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;
    Ok(())
}

#[allow(clippy::too_many_arguments)]
pub async fn update_bunny_asset_sync(
    pool: &MySqlPool,
    asset_id: u64,
    mapped_status: &str,
    metadata_json: &str,
    new_status: &str,
    ready: bool,
    failure: bool,
    rendition_path: Option<&str>,
    job_status: &str,
    progress: i64,
) -> Result<(), sqlx::Error> {
    let mut tx = pool.begin().await?;
    if ready {
        sqlx::query(
            "UPDATE media_assets SET provider_status = ?, provider_metadata = ?, provider_synced_at = UTC_TIMESTAMP(), \
             provider_error_code = NULL, status = ?, quality_status = 'awaiting_manual_review', \
             ready_at = COALESCE(ready_at, UTC_TIMESTAMP()), failure_code = NULL, rendition_path = ?, \
             upload_status = 'uploaded', updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(mapped_status)
        .bind(metadata_json)
        .bind(new_status)
        .bind(rendition_path)
        .bind(asset_id)
        .execute(&mut *tx)
        .await?;
    } else {
        let err_code = if failure {
            Some("provider_encoding_failed")
        } else {
            None
        };
        sqlx::query(
            "UPDATE media_assets SET provider_status = ?, provider_metadata = ?, provider_synced_at = UTC_TIMESTAMP(), \
             provider_error_code = ?, status = ?, ready_at = NULL, failure_code = ?, rendition_path = NULL, \
             upload_status = 'uploaded', updated_at = UTC_TIMESTAMP() WHERE id = ?",
        )
        .bind(mapped_status)
        .bind(metadata_json)
        .bind(err_code)
        .bind(new_status)
        .bind(err_code)
        .bind(asset_id)
        .execute(&mut *tx)
        .await?;
    }
    sqlx::query(
        "UPDATE media_processing_jobs SET status = ?, progress = ?, updated_at = UTC_TIMESTAMP() \
         WHERE media_asset_id = ? AND type = 'transcode' ORDER BY id DESC LIMIT 1",
    )
    .bind(job_status)
    .bind(progress)
    .bind(asset_id)
    .execute(&mut *tx)
    .await?;
    tx.commit().await?;
    Ok(())
}

pub async fn insert_bunny_webhook_event(
    pool: &MySqlPool,
    event_id: &str,
    video_guid: &str,
    provider_ts: Option<&str>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO media_provider_webhook_events \
         (provider, event_id, provider_video_id, provider_timestamp, outcome, created_at, updated_at) \
         VALUES ('bunny', ?, ?, ?, 'received', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(event_id)
    .bind(video_guid)
    .bind(provider_ts)
    .execute(pool)
    .await?;
    Ok(())
}

pub async fn find_bunny_asset_id(
    pool: &MySqlPool,
    lib_id: &str,
    video_guid: &str,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM media_assets WHERE processing_provider = 'bunny' \
         AND provider_library_id = ? AND provider_video_id = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(lib_id)
    .bind(video_guid)
    .fetch_optional(pool)
    .await
}

pub async fn update_bunny_webhook_outcome(
    pool: &MySqlPool,
    event_id: &str,
    outcome: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_provider_webhook_events SET outcome = ?, updated_at = UTC_TIMESTAMP() \
         WHERE provider = 'bunny' AND event_id = ?",
    )
    .bind(outcome)
    .bind(event_id)
    .execute(pool)
    .await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// Media Overview & Storage
// ---------------------------------------------------------------------------

pub async fn count_assets_by_status(pool: &MySqlPool) -> Result<Vec<(String, i64)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT status, COUNT(*) FROM media_assets WHERE deleted_at IS NULL GROUP BY status",
    )
    .fetch_all(pool)
    .await
}

pub async fn count_total_assets(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar("SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NULL")
        .fetch_one(pool)
        .await
}

pub async fn count_awaiting_quality_review(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NULL AND quality_status IN ('pending_inspection', 'awaiting_manual_review')",
    )
    .fetch_one(pool)
    .await
}

pub async fn count_archived_assets(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar("SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NOT NULL")
        .fetch_one(pool)
        .await
}

pub async fn sum_active_asset_bytes(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COALESCE(CAST(SUM(size_bytes) AS SIGNED), 0) FROM media_assets WHERE deleted_at IS NULL",
    )
    .fetch_one(pool)
    .await
}

pub async fn sum_asset_bytes_by_category(
    pool: &MySqlPool,
) -> Result<Vec<(Option<String>, i64)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT category, COALESCE(CAST(SUM(size_bytes) AS SIGNED), 0) FROM media_assets WHERE deleted_at IS NULL GROUP BY category",
    )
    .fetch_all(pool)
    .await
}

pub async fn find_recent_uploads(pool: &MySqlPool) -> Result<Vec<RecentUploadRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, original_name, display_name, status, size_bytes, created_at \
         FROM media_assets WHERE deleted_at IS NULL ORDER BY created_at DESC LIMIT 8",
    )
    .fetch_all(pool)
    .await
}

pub async fn count_jobs_by_status(pool: &MySqlPool) -> Result<Vec<(String, i64)>, sqlx::Error> {
    sqlx::query_as("SELECT status, COUNT(*) FROM media_processing_jobs GROUP BY status")
        .fetch_all(pool)
        .await
}

pub async fn find_recent_failures(pool: &MySqlPool) -> Result<Vec<RecentFailureRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT jobs.id, jobs.media_asset_id, jobs.failure_code, jobs.updated_at, assets.original_name, assets.display_name \
         FROM media_processing_jobs jobs \
         JOIN media_assets assets ON assets.id = jobs.media_asset_id \
         WHERE jobs.status = 'failed' AND assets.deleted_at IS NULL \
         ORDER BY jobs.updated_at DESC LIMIT 8",
    )
    .fetch_all(pool)
    .await
}

pub async fn count_published_videos(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar("SELECT COUNT(*) FROM videos WHERE status = 1 AND deleted_at IS NULL")
        .fetch_one(pool)
        .await
}

pub async fn count_published_entertainments(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM entertainments WHERE status = 1 AND deleted_at IS NULL",
    )
    .fetch_one(pool)
    .await
}

pub async fn count_pending_reviews(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM admin_content_review_submissions WHERE status = 'in_review'",
    )
    .fetch_one(pool)
    .await
}

pub async fn find_storage_groups(pool: &MySqlPool) -> Result<Vec<StorageGroupRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT category, disk, COALESCE(CAST(SUM(size_bytes) AS SIGNED), 0) AS bytes, COUNT(*) AS asset_count \
         FROM media_assets WHERE deleted_at IS NULL GROUP BY category, disk",
    )
    .fetch_all(pool)
    .await
}

pub async fn find_largest_assets(pool: &MySqlPool) -> Result<Vec<LargestAssetRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, display_name, original_name, category, disk, size_bytes, status \
         FROM media_assets WHERE deleted_at IS NULL ORDER BY size_bytes DESC LIMIT 10",
    )
    .fetch_all(pool)
    .await
}

pub async fn count_unattached_assets(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_assets a WHERE a.deleted_at IS NULL \
         AND NOT EXISTS (SELECT 1 FROM entertainments e WHERE e.media_asset_id = a.id AND e.deleted_at IS NULL) \
         AND NOT EXISTS (SELECT 1 FROM episodes ep WHERE ep.media_asset_id = a.id AND ep.deleted_at IS NULL) \
         AND NOT EXISTS (SELECT 1 FROM videos v WHERE v.media_asset_id = a.id AND v.deleted_at IS NULL)",
    )
    .fetch_one(pool)
    .await
}

pub async fn count_incomplete_uploads(pool: &MySqlPool) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_upload_sessions WHERE status = 'uploading' AND expires_at > UTC_TIMESTAMP()",
    )
    .fetch_one(pool)
    .await
}

// ---------------------------------------------------------------------------
// Media Assets
// ---------------------------------------------------------------------------

pub async fn list_media_assets(
    pool: &MySqlPool,
    query: &MediaAssetsQuery,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<MediaAssetRow>), sqlx::Error> {
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NULL");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE deleted_at IS NULL"
    ));

    if let Some(ref st) = query.status {
        count_qb.push(" AND status = ").push_bind(st);
        data_qb.push(" AND status = ").push_bind(st);
    }
    if let Some(ref p) = query.provider {
        count_qb.push(" AND processing_provider = ").push_bind(p);
        data_qb.push(" AND processing_provider = ").push_bind(p);
    }
    if let Some(ref c) = query.category {
        count_qb.push(" AND category = ").push_bind(c);
        data_qb.push(" AND category = ").push_bind(c);
    }
    if let Some(ref q) = query.quality_status {
        count_qb.push(" AND quality_status = ").push_bind(q);
        data_qb.push(" AND quality_status = ").push_bind(q);
    }
    if let Some(ref s) = query.search {
        if !s.trim().is_empty() {
            let like = format!("%{}%", s.trim());
            count_qb
                .push(" AND (original_name LIKE ")
                .push_bind(like.clone())
                .push(" OR display_name LIKE ")
                .push_bind(like.clone())
                .push(")");
            data_qb
                .push(" AND (original_name LIKE ")
                .push_bind(like.clone())
                .push(" OR display_name LIKE ")
                .push_bind(like)
                .push(")");
        }
    }

    let sort_col = match query.sort.as_deref() {
        Some("original_name") => "original_name",
        Some("size_bytes") => "size_bytes",
        Some("status") => "status",
        _ => "created_at",
    };
    let sort_dir = match query.sort_dir.as_deref() {
        Some("asc") => "ASC",
        _ => "DESC",
    };
    data_qb
        .push(format!(" ORDER BY {sort_col} {sort_dir} LIMIT "))
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<MediaAssetRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn list_archived_assets(
    pool: &MySqlPool,
    query: &ArchivedQuery,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<MediaAssetRow>), sqlx::Error> {
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM media_assets WHERE deleted_at IS NOT NULL");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE deleted_at IS NOT NULL"
    ));

    if let Some(ref s) = query.search {
        if !s.trim().is_empty() {
            let like = format!("%{}%", s.trim());
            count_qb
                .push(" AND (original_name LIKE ")
                .push_bind(like.clone())
                .push(" OR display_name LIKE ")
                .push_bind(like.clone())
                .push(")");
            data_qb
                .push(" AND (original_name LIKE ")
                .push_bind(like.clone())
                .push(" OR display_name LIKE ")
                .push_bind(like)
                .push(")");
        }
    }
    data_qb
        .push(" ORDER BY archived_at DESC, deleted_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<MediaAssetRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn search_content_options(
    pool: &MySqlPool,
    content_type: &str,
    like: &str,
) -> Result<Vec<(String, String, i8)>, sqlx::Error> {
    match content_type {
        "entertainment" => {
            sqlx::query_as("SELECT CAST(id AS CHAR), name, status FROM entertainments WHERE deleted_at IS NULL AND (name LIKE ? OR name_bn LIKE ?) ORDER BY name ASC LIMIT 20")
                .bind(like)
                .bind(like)
                .fetch_all(pool)
                .await
        }
        "episode" => {
            sqlx::query_as("SELECT CAST(id AS CHAR), name, status FROM episodes WHERE deleted_at IS NULL AND name LIKE ? ORDER BY name ASC LIMIT 20")
                .bind(like)
                .fetch_all(pool)
                .await
        }
        _ => {
            sqlx::query_as("SELECT CAST(id AS CHAR), name, status FROM videos WHERE deleted_at IS NULL AND (name LIKE ? OR name_bn LIKE ?) ORDER BY name ASC LIMIT 20")
                .bind(like)
                .bind(like)
                .fetch_all(pool)
                .await
        }
    }
}

pub async fn find_last_bunny_sync(pool: &MySqlPool) -> Result<Option<NaiveDateTime>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT MAX(provider_synced_at) FROM media_assets WHERE processing_provider = 'bunny' AND deleted_at IS NULL",
    )
    .fetch_one(pool)
    .await
}

pub async fn find_last_bunny_webhook(
    pool: &MySqlPool,
) -> Result<Option<NaiveDateTime>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT MAX(created_at) FROM media_provider_webhook_events WHERE provider = 'bunny'",
    )
    .fetch_one(pool)
    .await
}

pub async fn list_processing_jobs(
    pool: &MySqlPool,
    query: &ProcessingJobsQuery,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<ProcessingJobJoinRow>), sqlx::Error> {
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM media_processing_jobs j WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT j.id, j.media_asset_id, a.display_name AS asset_name, a.original_name, \
                a.processing_provider, a.provider_status, a.provider_metadata, \
                j.type AS job_type, j.status, j.stage, j.progress, j.priority, j.worker_name, \
                j.attempts, j.max_attempts, j.failure_code, j.failure_message, \
                j.created_at, j.started_at, j.completed_at \
         FROM media_processing_jobs j \
         LEFT JOIN media_assets a ON a.id = j.media_asset_id \
         WHERE 1=1",
    );

    if let Some(ref st) = query.status {
        count_qb.push(" AND j.status = ").push_bind(st);
        data_qb.push(" AND j.status = ").push_bind(st);
    }
    if let Some(ref t) = query.job_type {
        count_qb.push(" AND j.type = ").push_bind(t);
        data_qb.push(" AND j.type = ").push_bind(t);
    }
    if let Some(aid) = query.asset_id {
        count_qb.push(" AND j.media_asset_id = ").push_bind(aid);
        data_qb.push(" AND j.media_asset_id = ").push_bind(aid);
    }
    data_qb
        .push(" ORDER BY j.created_at DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<ProcessingJobJoinRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn find_active_asset(
    pool: &MySqlPool,
    asset_id: u64,
) -> Result<Option<MediaAssetRow>, sqlx::Error> {
    sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? AND deleted_at IS NULL LIMIT 1"
    ))
    .bind(asset_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_any_asset(
    pool: &MySqlPool,
    asset_id: u64,
) -> Result<Option<MediaAssetRow>, sqlx::Error> {
    sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? LIMIT 1"
    ))
    .bind(asset_id)
    .fetch_optional(pool)
    .await
}

pub async fn lock_active_asset(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<Option<MediaAssetRow>, sqlx::Error> {
    sqlx::query_as::<_, MediaAssetRow>(&format!(
        "SELECT {ASSET_SELECT_COLS} FROM media_assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
    ))
    .bind(asset_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_asset_metadata(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    display_name: &Option<String>,
    description: &Option<String>,
    category: &Option<String>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_assets SET display_name = ?, description = ?, category = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(display_name)
    .bind(description)
    .bind(category)
    .bind(asset_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn count_published_content_using_asset(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT ( \
            (SELECT COUNT(*) FROM entertainments WHERE media_asset_id = ? AND status = 1 AND deleted_at IS NULL) + \
            (SELECT COUNT(*) FROM episodes WHERE media_asset_id = ? AND status = 1 AND deleted_at IS NULL) + \
            (SELECT COUNT(*) FROM videos WHERE media_asset_id = ? AND status = 1 AND deleted_at IS NULL) \
        )",
    )
    .bind(asset_id)
    .bind(asset_id)
    .bind(asset_id)
    .fetch_one(&mut **tx)
    .await
}

pub async fn archive_asset(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    admin_id: u64,
    reason: &Option<String>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_assets SET archived_at = UTC_TIMESTAMP(), archived_by = ?, archive_reason = ?, deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(admin_id)
    .bind(reason)
    .bind(asset_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn find_replaces_asset_id(
    pool: &MySqlPool,
    asset_id: u64,
) -> Result<Option<Option<u64>>, sqlx::Error> {
    sqlx::query_scalar("SELECT replaces_asset_id FROM media_assets WHERE id = ? LIMIT 1")
        .bind(asset_id)
        .fetch_optional(pool)
        .await
}

pub async fn find_child_asset_ids(
    pool: &MySqlPool,
    parent_ids: &[u64],
) -> Result<Vec<u64>, sqlx::Error> {
    let mut qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT id FROM media_assets WHERE replaces_asset_id IN (");
    let mut sep = qb.separated(", ");
    for id in parent_ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    qb.build_query_scalar().fetch_all(pool).await
}

pub async fn asset_id_exists(pool: &MySqlPool, asset_id: u64) -> Result<bool, sqlx::Error> {
    let row: Option<u64> = sqlx::query_scalar("SELECT id FROM media_assets WHERE id = ? LIMIT 1")
        .bind(asset_id)
        .fetch_optional(pool)
        .await?;
    Ok(row.is_some())
}

pub async fn list_asset_versions(
    pool: &MySqlPool,
    ids: &[u64],
) -> Result<Vec<VersionRow>, sqlx::Error> {
    let mut qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, version, status, quality_status, is_active_version, deleted_at, original_name, size_bytes, created_at \
         FROM media_assets WHERE id IN (",
    );
    let mut sep = qb.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(") ORDER BY version ASC, id ASC");
    qb.build_query_as().fetch_all(pool).await
}

pub async fn find_track_paths(pool: &MySqlPool, asset_id: u64) -> Result<Vec<String>, sqlx::Error> {
    sqlx::query_scalar("SELECT path FROM media_asset_tracks WHERE media_asset_id = ?")
        .bind(asset_id)
        .fetch_all(pool)
        .await
}

pub async fn lock_content_for_asset_ids(
    tx: &mut Transaction<'_, MySql>,
    table: &str,
    ids: &[u64],
) -> Result<Vec<(u64, i8, Option<u64>)>, sqlx::Error> {
    let mut qb: QueryBuilder<MySql> = QueryBuilder::new(format!(
        "SELECT id, status, media_asset_id FROM {table} WHERE media_asset_id IN ("
    ));
    let mut sep = qb.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(") AND deleted_at IS NULL FOR UPDATE");
    qb.build_query_as().fetch_all(&mut **tx).await
}

pub async fn update_content_media_asset(
    tx: &mut Transaction<'_, MySql>,
    table: &str,
    content_id: u64,
    asset_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(&format!(
        "UPDATE {table} SET media_asset_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?"
    ))
    .bind(asset_id)
    .bind(content_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn set_active_version_in_chain(
    tx: &mut Transaction<'_, MySql>,
    ids: &[u64],
    target_id: u64,
) -> Result<(), sqlx::Error> {
    let mut clear_qb: QueryBuilder<MySql> =
        QueryBuilder::new("UPDATE media_assets SET is_active_version = 0 WHERE id IN (");
    let mut sep = clear_qb.separated(", ");
    for id in ids {
        sep.push_bind(*id);
    }
    sep.push_unseparated(")");
    clear_qb.build().execute(&mut **tx).await?;

    sqlx::query("UPDATE media_assets SET is_active_version = 1 WHERE id = ?")
        .bind(target_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn update_asset_quality_review(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    decision: &str,
    notes: &str,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_assets SET quality_status = ?, quality_notes = ?, quality_reviewed_by = ?, \
         quality_reviewed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(decision)
    .bind(notes)
    .bind(admin_id)
    .bind(asset_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn restore_archived_asset(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_assets SET archived_at = NULL, archived_by = NULL, archive_reason = NULL, \
         deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(asset_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_latest_transcode_job(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<Option<(u64, String, i32)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, status, max_attempts FROM media_processing_jobs \
         WHERE media_asset_id = ? AND type = 'transcode' ORDER BY id DESC LIMIT 1 FOR UPDATE",
    )
    .bind(asset_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn sum_transcode_attempts(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COALESCE(SUM(attempts), 0) FROM media_processing_jobs WHERE media_asset_id = ? AND type = 'transcode'",
    )
    .bind(asset_id)
    .fetch_one(&mut **tx)
    .await
}

pub async fn count_transcode_jobs(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_processing_jobs WHERE media_asset_id = ? AND type = 'transcode'",
    )
    .bind(asset_id)
    .fetch_one(&mut **tx)
    .await
}

pub async fn insert_queued_transcode_job(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    max_attempts: i32,
    idem_key: &str,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "INSERT INTO media_processing_jobs \
         (media_asset_id, type, status, attempts, max_attempts, idempotency_key, created_at, updated_at) \
         VALUES (?, 'transcode', 'queued', 0, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(asset_id)
    .bind(max_attempts)
    .bind(idem_key)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn requeue_asset(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_assets SET status = 'queued', failure_code = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(asset_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// Tracks & Content Attachment & Processing Job Cancel
// ---------------------------------------------------------------------------

pub async fn count_duplicate_track(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    kind: &str,
    language: &str,
    role: &str,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_asset_tracks WHERE media_asset_id = ? AND kind = ? AND language = ? AND role = ?",
    )
    .bind(asset_id)
    .bind(kind)
    .bind(language)
    .bind(role)
    .fetch_one(&mut **tx)
    .await
}

pub async fn count_tracks_by_kind(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    kind: &str,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM media_asset_tracks WHERE media_asset_id = ? AND kind = ?",
    )
    .bind(asset_id)
    .bind(kind)
    .fetch_one(&mut **tx)
    .await
}

pub async fn clear_default_tracks(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    kind: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_asset_tracks SET is_default = 0 WHERE media_asset_id = ? AND kind = ?",
    )
    .bind(asset_id)
    .bind(kind)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

#[allow(clippy::too_many_arguments)]
pub async fn insert_media_track(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    admin_id: u64,
    kind: &str,
    language: &str,
    display_name: &str,
    role: &str,
    is_default: bool,
    is_forced: bool,
    is_accessibility: bool,
    is_original: bool,
    is_dubbed: bool,
    sort_order: i32,
    safe_name: &str,
    rel_path: &str,
    mime_type: &str,
    size_bytes: i64,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "INSERT INTO media_asset_tracks \
         (media_asset_id, uploaded_by, kind, language, display_name, role, is_default, is_forced, is_accessibility, is_original, is_dubbed, sort_order, original_name, disk, path, mime_type, size_bytes, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'private', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(asset_id)
    .bind(admin_id)
    .bind(kind)
    .bind(language)
    .bind(display_name)
    .bind(role)
    .bind(is_default as i8)
    .bind(is_forced as i8)
    .bind(is_accessibility as i8)
    .bind(is_original as i8)
    .bind(is_dubbed as i8)
    .bind(sort_order)
    .bind(safe_name)
    .bind(rel_path)
    .bind(mime_type)
    .bind(size_bytes)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn find_track_for_delete(
    pool: &MySqlPool,
    track_id: u64,
    asset_id: u64,
) -> Result<Option<(String, String, String)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT kind, language, role FROM media_asset_tracks WHERE id = ? AND media_asset_id = ? LIMIT 1",
    )
    .bind(track_id)
    .bind(asset_id)
    .fetch_optional(pool)
    .await
}

pub async fn delete_track(
    tx: &mut Transaction<'_, MySql>,
    track_id: u64,
    asset_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query("DELETE FROM media_asset_tracks WHERE id = ? AND media_asset_id = ?")
        .bind(track_id)
        .bind(asset_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn lock_asset_status(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<Option<String>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT status FROM media_assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(asset_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn lock_content_status_and_asset(
    tx: &mut Transaction<'_, MySql>,
    table: &str,
    content_id: &str,
) -> Result<Option<(i8, Option<u64>)>, sqlx::Error> {
    sqlx::query_as(&format!(
        "SELECT status, media_asset_id FROM {table} WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
    ))
    .bind(content_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn attach_asset_to_content(
    tx: &mut Transaction<'_, MySql>,
    table: &str,
    asset_id: u64,
    content_id: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(&format!(
        "UPDATE {table} SET media_asset_id = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?"
    ))
    .bind(asset_id)
    .bind(content_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_processing_job_for_cancel(
    tx: &mut Transaction<'_, MySql>,
    job_id: u64,
) -> Result<Option<(u64, String, Option<String>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT j.media_asset_id, j.status, a.processing_provider \
         FROM media_processing_jobs j \
         LEFT JOIN media_assets a ON a.id = j.media_asset_id \
         WHERE j.id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(job_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn cancel_processing_job_row(
    tx: &mut Transaction<'_, MySql>,
    job_id: u64,
    asset_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_processing_jobs SET status = 'cancelled', failure_code = 'processing_cancelled', \
         failure_message = 'Cancelled by an authorized administrator.', completed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(job_id)
    .execute(&mut **tx)
    .await?;

    sqlx::query(
        "UPDATE media_assets SET status = 'failed', failure_code = 'processing_cancelled', updated_at = UTC_TIMESTAMP() \
         WHERE id = ? AND status != 'ready' AND (rendition_path IS NULL OR rendition_path = '')",
    )
    .bind(asset_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// Chunked Uploads
// ---------------------------------------------------------------------------

pub async fn find_upload_session(
    pool: &MySqlPool,
    session_id: &str,
    user_id: u64,
) -> Result<Option<UploadSessionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, user_id, media_asset_id, provider, provider_video_id, original_name, display_name, category, \
                total_size, chunk_size, chunk_count, chunk_checksums, expected_sha256, replaces_asset_id, status, expires_at \
         FROM media_upload_sessions WHERE id = ? AND user_id = ? LIMIT 1",
    )
    .bind(session_id)
    .bind(user_id)
    .fetch_optional(pool)
    .await
}

#[allow(clippy::too_many_arguments)]
pub async fn create_upload_session(
    pool: &MySqlPool,
    sid: &str,
    user_id: u64,
    clean_name: &str,
    display_name: &str,
    category: &str,
    total_size: i64,
    chunk_size: i64,
    chunk_count: i64,
    expected_sha: &Option<String>,
    replaces_asset_id: Option<u64>,
) -> Result<NaiveDateTime, sqlx::Error> {
    let mut tx = pool.begin().await?;
    sqlx::query(
        "INSERT INTO media_upload_sessions \
         (id, user_id, provider, original_name, display_name, category, total_size, chunk_size, chunk_count, expected_sha256, replaces_asset_id, status, expires_at, created_at, updated_at) \
         VALUES (?, ?, 'local', ?, ?, ?, ?, ?, ?, ?, ?, 'uploading', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(sid)
    .bind(user_id)
    .bind(clean_name)
    .bind(display_name)
    .bind(category)
    .bind(total_size)
    .bind(chunk_size)
    .bind(chunk_count)
    .bind(expected_sha)
    .bind(replaces_asset_id)
    .execute(&mut *tx)
    .await?;

    let expires_at: NaiveDateTime =
        sqlx::query_scalar("SELECT expires_at FROM media_upload_sessions WHERE id = ?")
            .bind(sid)
            .fetch_one(&mut *tx)
            .await?;
    tx.commit().await?;
    Ok(expires_at)
}

pub async fn lock_upload_session_for_cancel(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
    user_id: u64,
) -> Result<Option<(String, Option<String>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT status, provider FROM media_upload_sessions WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE",
    )
    .bind(session_id)
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn mark_upload_session_cancelled(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_upload_sessions SET status = 'cancelled', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(session_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_active_upload_session(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
    user_id: u64,
) -> Result<Option<UploadSessionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, user_id, media_asset_id, provider, provider_video_id, original_name, display_name, category, \
                total_size, chunk_size, chunk_count, chunk_checksums, expected_sha256, replaces_asset_id, status, expires_at \
         FROM media_upload_sessions \
         WHERE id = ? AND user_id = ? AND status = 'uploading' AND expires_at > UTC_TIMESTAMP() FOR UPDATE",
    )
    .bind(session_id)
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_upload_chunk_checksums(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
    checksums_json: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_upload_sessions SET chunk_checksums = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(checksums_json)
    .bind(session_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_upload_session_for_complete(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
    user_id: u64,
) -> Result<Option<UploadSessionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, user_id, media_asset_id, provider, provider_video_id, original_name, display_name, category, \
                total_size, chunk_size, chunk_count, chunk_checksums, expected_sha256, replaces_asset_id, status, expires_at \
         FROM media_upload_sessions WHERE id = ? AND user_id = ? FOR UPDATE",
    )
    .bind(session_id)
    .bind(user_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn set_upload_session_status_tx(
    tx: &mut Transaction<'_, MySql>,
    session_id: &str,
    status: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE media_upload_sessions SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(status)
    .bind(session_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn set_upload_session_status(
    pool: &MySqlPool,
    session_id: &str,
    status: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query("UPDATE media_upload_sessions SET status = ? WHERE id = ?")
        .bind(status)
        .bind(session_id)
        .execute(pool)
        .await?;
    Ok(())
}

pub async fn find_duplicate_asset_by_sha256(
    pool: &MySqlPool,
    sha256: &str,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM media_assets WHERE sha256 = ? AND deleted_at IS NULL LIMIT 1",
    )
    .bind(sha256)
    .fetch_optional(pool)
    .await
}

pub async fn lock_asset_version_for_replace(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
) -> Result<Option<i64>, sqlx::Error> {
    sqlx::query_scalar("SELECT version FROM media_assets WHERE id = ? FOR UPDATE")
        .bind(asset_id)
        .fetch_optional(&mut **tx)
        .await
}

#[allow(clippy::too_many_arguments)]
pub async fn insert_uploaded_media_asset(
    tx: &mut Transaction<'_, MySql>,
    replaces_asset_id: Option<u64>,
    version: i64,
    is_active: i8,
    category: &str,
    display_name: &str,
    admin_id: u64,
    original_name: &str,
    source_rel: &str,
    ext: &str,
    size_bytes: i64,
    sha256: &str,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "INSERT INTO media_assets \
         (replaces_asset_id, version, is_active_version, category, display_name, quality_status, uploaded_by, original_name, disk, source_path, mime_type, extension, size_bytes, sha256, status, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, 'pending_inspection', ?, ?, 'private', ?, 'video/mp4', ?, ?, ?, 'queued', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(replaces_asset_id)
    .bind(version)
    .bind(is_active)
    .bind(category)
    .bind(display_name)
    .bind(admin_id)
    .bind(original_name)
    .bind(source_rel)
    .bind(ext)
    .bind(size_bytes)
    .bind(sha256)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn insert_initial_transcode_job(
    tx: &mut Transaction<'_, MySql>,
    asset_id: u64,
    idem: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO media_processing_jobs (media_asset_id, type, status, idempotency_key, created_at, updated_at) \
         VALUES (?, 'transcode', 'queued', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(asset_id)
    .bind(idem)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// Video Catalog
// ---------------------------------------------------------------------------

pub async fn list_videos(
    pool: &MySqlPool,
    query: &VideosIndexQuery,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<VideoRow>), sqlx::Error> {
    let mut count_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT COUNT(*) FROM videos v WHERE v.type = 'video' AND v.deleted_at IS NULL",
    );
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
         WHERE v.type = 'video' AND v.deleted_at IS NULL"
    ));

    if let Some(ref s) = query.search {
        if !s.trim().is_empty() {
            let like = format!("%{}%", s.trim());
            count_qb
                .push(" AND (v.name LIKE ")
                .push_bind(like.clone())
                .push(" OR v.name_bn LIKE ")
                .push_bind(like.clone())
                .push(" OR v.slug LIKE ")
                .push_bind(like.clone())
                .push(")");
            data_qb
                .push(" AND (v.name LIKE ")
                .push_bind(like.clone())
                .push(" OR v.name_bn LIKE ")
                .push_bind(like.clone())
                .push(" OR v.slug LIKE ")
                .push_bind(like)
                .push(")");
        }
    }
    if let Some(ref st) = query.status {
        let flag = if st == "published" { 1i8 } else { 0i8 };
        count_qb.push(" AND v.status = ").push_bind(flag);
        data_qb.push(" AND v.status = ").push_bind(flag);
    }
    if let Some(ref acc) = query.access {
        count_qb.push(" AND v.access = ").push_bind(acc);
        data_qb.push(" AND v.access = ").push_bind(acc);
    }
    if let Some(ref ms) = query.media_source {
        if ms == "linked" {
            count_qb.push(" AND v.media_asset_id IS NOT NULL");
            data_qb.push(" AND v.media_asset_id IS NOT NULL");
        } else if ms == "missing" {
            count_qb.push(" AND v.media_asset_id IS NULL");
            data_qb.push(" AND v.media_asset_id IS NULL");
        }
    }
    if let Some(ref art) = query.artwork {
        if art == "missing" {
            count_qb.push(
                " AND v.poster_url IS NULL AND v.poster_tv_url IS NULL AND v.thumbnail_url IS NULL",
            );
            data_qb.push(
                " AND v.poster_url IS NULL AND v.poster_tv_url IS NULL AND v.thumbnail_url IS NULL",
            );
        } else if art == "complete" {
            count_qb.push(" AND (v.poster_url IS NOT NULL OR v.poster_tv_url IS NOT NULL OR v.thumbnail_url IS NOT NULL)");
            data_qb.push(" AND (v.poster_url IS NOT NULL OR v.poster_tv_url IS NOT NULL OR v.thumbnail_url IS NOT NULL)");
        }
    }
    if let Some(ref rs) = query.review_status {
        if rs == "not_submitted" {
            let clause = " AND NOT EXISTS (SELECT 1 FROM admin_content_review_submissions lr WHERE lr.content_type = 'video' AND lr.content_id = CAST(v.id AS CHAR))";
            count_qb.push(clause);
            data_qb.push(clause);
        } else {
            let clause = " AND EXISTS (SELECT 1 FROM admin_content_review_submissions lr WHERE lr.content_type = 'video' AND lr.content_id = CAST(v.id AS CHAR) AND lr.status = ";
            count_qb.push(clause).push_bind(rs).push(")");
            data_qb.push(clause).push_bind(rs).push(")");
        }
    }

    let order_clause = match query.sort_by.as_deref() {
        Some("oldest_updated") => " ORDER BY v.updated_at ASC, v.id ASC",
        Some("title_asc") => " ORDER BY v.name ASC, v.updated_at DESC, v.id ASC",
        Some("title_desc") => " ORDER BY v.name DESC, v.updated_at DESC, v.id ASC",
        Some("release_newest") => " ORDER BY v.release_date DESC, v.updated_at DESC, v.id ASC",
        Some("release_oldest") => " ORDER BY v.release_date ASC, v.updated_at DESC, v.id ASC",
        _ => " ORDER BY v.updated_at DESC, v.id ASC",
    };
    data_qb
        .push(order_clause)
        .push(" LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<VideoRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn list_active_plans(
    pool: &MySqlPool,
) -> Result<Vec<(u64, String, Option<i64>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, name, level FROM plan WHERE status = 1 AND deleted_at IS NULL ORDER BY level ASC",
    )
    .fetch_all(pool)
    .await
}

pub async fn insert_video(
    tx: &mut Transaction<'_, MySql>,
    name: &str,
    access: &str,
    input: &VideoInput,
    admin_id: u64,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "INSERT INTO videos \
         (name, name_bn, description, description_bn, short_desc, poster_url, poster_tv_url, thumbnail_url, \
          duration, release_date, access, plan_id, IMDb_rating, content_rating, is_restricted, price, purchase_type, \
          access_duration, discount, available_for, type, status, created_by, updated_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'video', 0, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(name)
    .bind(&input.name_bn)
    .bind(&input.description)
    .bind(&input.description_bn)
    .bind(&input.short_desc)
    .bind(&input.poster_url)
    .bind(&input.poster_tv_url)
    .bind(&input.thumbnail_url)
    .bind(&input.duration)
    .bind(&input.release_date)
    .bind(access)
    .bind(input.plan_id)
    .bind(input.imdb_rating)
    .bind(&input.content_rating)
    .bind(input.is_restricted.unwrap_or(false) as i8)
    .bind(input.price)
    .bind(&input.purchase_type)
    .bind(input.access_duration)
    .bind(input.discount)
    .bind(input.available_for)
    .bind(admin_id)
    .bind(admin_id)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn find_video_by_id_tx(
    tx: &mut Transaction<'_, MySql>,
    video_id: u64,
) -> Result<VideoRow, sqlx::Error> {
    sqlx::query_as(&format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id WHERE v.id = ?"
    ))
    .bind(video_id)
    .fetch_one(&mut **tx)
    .await
}

pub async fn find_video_by_id(
    pool: &MySqlPool,
    video_id: u64,
) -> Result<Option<VideoRow>, sqlx::Error> {
    sqlx::query_as(&format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
         WHERE v.id = ? AND v.type = 'video' AND v.deleted_at IS NULL LIMIT 1"
    ))
    .bind(video_id)
    .fetch_optional(pool)
    .await
}

pub async fn lock_video_for_update(
    tx: &mut Transaction<'_, MySql>,
    video_id: u64,
) -> Result<Option<VideoRow>, sqlx::Error> {
    sqlx::query_as(&format!(
        "SELECT {VIDEO_SELECT_COLS} FROM videos v LEFT JOIN plan p ON p.id = v.plan_id \
         WHERE v.id = ? AND v.type = 'video' AND v.deleted_at IS NULL FOR UPDATE"
    ))
    .bind(video_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn find_latest_review_status(
    tx: &mut Transaction<'_, MySql>,
    content_type: &str,
    content_id: &str,
) -> Result<Option<String>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT status FROM admin_content_review_submissions WHERE content_type = ? AND content_id = ? ORDER BY revision DESC LIMIT 1",
    )
    .bind(content_type)
    .bind(content_id)
    .fetch_optional(&mut **tx)
    .await
}

#[allow(clippy::too_many_arguments)]
pub async fn update_video_row(
    tx: &mut Transaction<'_, MySql>,
    video_id: u64,
    name: &str,
    name_bn: &Option<String>,
    description: &Option<String>,
    description_bn: &Option<String>,
    short_desc: &Option<String>,
    poster_url: &Option<String>,
    poster_tv_url: &Option<String>,
    thumbnail_url: &Option<String>,
    duration: &Option<String>,
    access: &str,
    plan_id: Option<u64>,
    imdb_rating: Option<f64>,
    content_rating: &Option<String>,
    is_restricted: i8,
    price: Option<f64>,
    purchase_type: &Option<String>,
    access_duration: Option<i64>,
    discount: Option<f64>,
    available_for: Option<i64>,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE videos SET name = ?, name_bn = ?, description = ?, description_bn = ?, short_desc = ?, \
         poster_url = ?, poster_tv_url = ?, thumbnail_url = ?, duration = ?, access = ?, plan_id = ?, \
         IMDb_rating = ?, content_rating = ?, is_restricted = ?, price = ?, purchase_type = ?, \
         access_duration = ?, discount = ?, available_for = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(name)
    .bind(name_bn)
    .bind(description)
    .bind(description_bn)
    .bind(short_desc)
    .bind(poster_url)
    .bind(poster_tv_url)
    .bind(thumbnail_url)
    .bind(duration)
    .bind(access)
    .bind(plan_id)
    .bind(imdb_rating)
    .bind(content_rating)
    .bind(is_restricted)
    .bind(price)
    .bind(purchase_type)
    .bind(access_duration)
    .bind(discount)
    .bind(available_for)
    .bind(admin_id)
    .bind(video_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_video_status_for_delete(
    tx: &mut Transaction<'_, MySql>,
    video_id: u64,
) -> Result<Option<(i8, Option<u64>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT status, media_asset_id FROM videos WHERE id = ? AND type = 'video' AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(video_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn soft_delete_video(
    tx: &mut Transaction<'_, MySql>,
    video_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE videos SET deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(video_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// Content Review Workflow
// ---------------------------------------------------------------------------

pub async fn count_review_submissions(
    pool: &MySqlPool,
    ctype: &str,
    status: &str,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT COUNT(*) FROM admin_content_review_submissions WHERE content_type = ? AND status = ?",
    )
    .bind(ctype)
    .bind(status)
    .fetch_one(pool)
    .await
}

pub async fn list_review_submissions(
    pool: &MySqlPool,
    ctype: &str,
    status: &str,
    per_page: u64,
    offset: u64,
) -> Result<Vec<SubmissionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT s.id, s.content_type, s.content_id, s.revision, s.status, s.submitted_by, s.review_note, \
                s.snapshot_hash, s.submitted_at, s.reviewed_at, \
                u.first_name AS submitter_first, u.last_name AS submitter_last, u.email AS submitter_email \
         FROM admin_content_review_submissions s \
         LEFT JOIN users u ON u.id = s.submitted_by \
         WHERE s.content_type = ? AND s.status = ? \
         ORDER BY s.submitted_at DESC LIMIT ? OFFSET ?",
    )
    .bind(ctype)
    .bind(status)
    .bind(per_page)
    .bind(offset)
    .fetch_all(pool)
    .await
}

#[allow(clippy::type_complexity)]
pub async fn lock_content_for_submit(
    tx: &mut Transaction<'_, MySql>,
    table: &str,
    content_id: &str,
) -> Result<Option<(String, Option<String>, i8, Option<String>, Option<u64>)>, sqlx::Error> {
    sqlx::query_as(&format!(
        "SELECT name, type, status, poster_url, media_asset_id FROM {table} WHERE id = ? AND deleted_at IS NULL FOR UPDATE"
    ))
    .bind(content_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn lock_latest_submission_revision(
    tx: &mut Transaction<'_, MySql>,
    ctype: &str,
    content_id: &str,
) -> Result<Option<(i64, String)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT revision, status FROM admin_content_review_submissions \
         WHERE content_type = ? AND content_id = ? ORDER BY revision DESC LIMIT 1 FOR UPDATE",
    )
    .bind(ctype)
    .bind(content_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn insert_review_submission(
    tx: &mut Transaction<'_, MySql>,
    ctype: &str,
    content_id: &str,
    revision: i64,
    admin_id: u64,
    snap_str: &str,
    snap_hash: &str,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "INSERT INTO admin_content_review_submissions \
         (content_type, content_id, revision, status, submitted_by, snapshot, snapshot_hash, submitted_at, created_at, updated_at) \
         VALUES (?, ?, ?, 'in_review', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(ctype)
    .bind(content_id)
    .bind(revision)
    .bind(admin_id)
    .bind(snap_str)
    .bind(snap_hash)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn lock_submission_for_update(
    tx: &mut Transaction<'_, MySql>,
    submission_id: u64,
) -> Result<Option<SubmissionRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, content_type, content_id, revision, status, submitted_by, review_note, snapshot_hash, submitted_at, reviewed_at, \
                NULL AS submitter_first, NULL AS submitter_last, NULL AS submitter_email \
         FROM admin_content_review_submissions WHERE id = ? FOR UPDATE",
    )
    .bind(submission_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_submission_decision(
    tx: &mut Transaction<'_, MySql>,
    submission_id: u64,
    status: &str,
    admin_id: u64,
    note: Option<&str>,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE admin_content_review_submissions \
         SET status = ?, reviewed_by = ?, review_note = ?, reviewed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(status)
    .bind(admin_id)
    .bind(note)
    .bind(submission_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn publish_content_row(
    tx: &mut Transaction<'_, MySql>,
    table: &str,
    content_id: &str,
    submission_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(&format!(
        "UPDATE {table} SET status = 1, updated_at = UTC_TIMESTAMP() WHERE id = ?"
    ))
    .bind(content_id)
    .execute(&mut **tx)
    .await?;

    sqlx::query(
        "UPDATE admin_content_review_submissions SET status = 'published', updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(submission_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// Content Licensing
// ---------------------------------------------------------------------------

pub async fn count_content_row(
    pool: &MySqlPool,
    table: &str,
    content_id: &str,
) -> Result<i64, sqlx::Error> {
    sqlx::query_scalar(&format!(
        "SELECT COUNT(*) FROM {table} WHERE id = ? AND deleted_at IS NULL"
    ))
    .bind(content_id)
    .fetch_one(pool)
    .await
}

pub async fn find_license_window(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Option<(Option<NaiveDateTime>, Option<NaiveDateTime>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT starts_at, ends_at FROM content_license_windows WHERE content_type = ? AND content_id = ? LIMIT 1",
    )
    .bind(content_type)
    .bind(content_id)
    .fetch_optional(pool)
    .await
}

pub async fn find_license_territories(
    pool: &MySqlPool,
    content_type: &str,
    content_id: &str,
) -> Result<Vec<String>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT country_code FROM content_license_territories WHERE content_type = ? AND content_id = ? ORDER BY country_code ASC",
    )
    .bind(content_type)
    .bind(content_id)
    .fetch_all(pool)
    .await
}

pub async fn lock_license_window(
    tx: &mut Transaction<'_, MySql>,
    content_type: &str,
    content_id: &str,
) -> Result<Option<(u64, Option<NaiveDateTime>, Option<NaiveDateTime>)>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, starts_at, ends_at FROM content_license_windows WHERE content_type = ? AND content_id = ? FOR UPDATE",
    )
    .bind(content_type)
    .bind(content_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn delete_license_window(
    tx: &mut Transaction<'_, MySql>,
    content_type: &str,
    content_id: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query("DELETE FROM content_license_windows WHERE content_type = ? AND content_id = ?")
        .bind(content_type)
        .bind(content_id)
        .execute(&mut **tx)
        .await?;
    Ok(())
}

pub async fn update_license_window_row(
    tx: &mut Transaction<'_, MySql>,
    wid: u64,
    starts_at: Option<NaiveDateTime>,
    ends_at: Option<NaiveDateTime>,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE content_license_windows SET starts_at = ?, ends_at = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(starts_at)
    .bind(ends_at)
    .bind(admin_id)
    .bind(wid)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_license_window_row(
    tx: &mut Transaction<'_, MySql>,
    content_type: &str,
    content_id: &str,
    starts_at: Option<NaiveDateTime>,
    ends_at: Option<NaiveDateTime>,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO content_license_windows (content_type, content_id, starts_at, ends_at, created_by, updated_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(content_type)
    .bind(content_id)
    .bind(starts_at)
    .bind(ends_at)
    .bind(admin_id)
    .bind(admin_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn delete_license_territories(
    tx: &mut Transaction<'_, MySql>,
    content_type: &str,
    content_id: &str,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "DELETE FROM content_license_territories WHERE content_type = ? AND content_id = ?",
    )
    .bind(content_type)
    .bind(content_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn insert_license_territory(
    tx: &mut Transaction<'_, MySql>,
    content_type: &str,
    content_id: &str,
    code: &str,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "INSERT INTO content_license_territories (content_type, content_id, country_code, created_by, updated_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(content_type)
    .bind(content_id)
    .bind(code)
    .bind(admin_id)
    .bind(admin_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// Content Rights Contracts
// ---------------------------------------------------------------------------

pub async fn list_contracts(
    pool: &MySqlPool,
    query: &ContractsQuery,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<ContractRow>), sqlx::Error> {
    let mut count_qb: QueryBuilder<MySql> =
        QueryBuilder::new("SELECT COUNT(*) FROM content_rights_contracts WHERE 1=1");
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT id, content_type, content_id, licensor, contract_reference, rights_start_date, \
                rights_end_date, territory_codes, document_path, status, notes, created_at \
         FROM content_rights_contracts WHERE 1=1",
    );

    if let Some(ref ct) = query.content_type {
        count_qb.push(" AND content_type = ").push_bind(ct);
        data_qb.push(" AND content_type = ").push_bind(ct);
    }
    if let Some(ref cid) = query.content_id {
        count_qb.push(" AND content_id = ").push_bind(cid);
        data_qb.push(" AND content_id = ").push_bind(cid);
    }
    if let Some(days) = query.expiring_days {
        count_qb
            .push(" AND status = 'active' AND rights_end_date IS NOT NULL AND rights_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ")
            .push_bind(days)
            .push(" DAY)");
        data_qb
            .push(" AND status = 'active' AND rights_end_date IS NOT NULL AND rights_end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ")
            .push_bind(days)
            .push(" DAY)");
    }
    data_qb
        .push(" ORDER BY rights_end_date ASC, id DESC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<ContractRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn insert_contract(
    tx: &mut Transaction<'_, MySql>,
    input: &ContractInput,
    terr_json: &str,
    admin_id: u64,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "INSERT INTO content_rights_contracts \
         (content_type, content_id, licensor, contract_reference, rights_start_date, rights_end_date, territory_codes, notes, status, created_by, updated_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&input.content_type)
    .bind(&input.content_id)
    .bind(&input.licensor)
    .bind(&input.contract_reference)
    .bind(&input.rights_start_date)
    .bind(&input.rights_end_date)
    .bind(terr_json)
    .bind(&input.notes)
    .bind(admin_id)
    .bind(admin_id)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn find_contract_by_id_tx(
    tx: &mut Transaction<'_, MySql>,
    contract_id: u64,
) -> Result<ContractRow, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, content_type, content_id, licensor, contract_reference, rights_start_date, \
                rights_end_date, territory_codes, document_path, status, notes, created_at \
         FROM content_rights_contracts WHERE id = ?",
    )
    .bind(contract_id)
    .fetch_one(&mut **tx)
    .await
}

pub async fn lock_contract_for_update(
    tx: &mut Transaction<'_, MySql>,
    contract_id: u64,
) -> Result<Option<ContractRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, content_type, content_id, licensor, contract_reference, rights_start_date, \
                rights_end_date, territory_codes, document_path, status, notes, created_at \
         FROM content_rights_contracts WHERE id = ? FOR UPDATE",
    )
    .bind(contract_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_contract_row(
    tx: &mut Transaction<'_, MySql>,
    contract_id: u64,
    input: &ContractInput,
    terr_json: &str,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE content_rights_contracts \
         SET content_type = ?, content_id = ?, licensor = ?, contract_reference = ?, \
             rights_start_date = ?, rights_end_date = ?, territory_codes = ?, notes = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&input.content_type)
    .bind(&input.content_id)
    .bind(&input.licensor)
    .bind(&input.contract_reference)
    .bind(&input.rights_start_date)
    .bind(&input.rights_end_date)
    .bind(terr_json)
    .bind(&input.notes)
    .bind(admin_id)
    .bind(contract_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn find_contract_document_path(
    pool: &MySqlPool,
    contract_id: u64,
) -> Result<Option<Option<String>>, sqlx::Error> {
    sqlx::query_scalar("SELECT document_path FROM content_rights_contracts WHERE id = ? LIMIT 1")
        .bind(contract_id)
        .fetch_optional(pool)
        .await
}

pub async fn update_contract_document_path(
    tx: &mut Transaction<'_, MySql>,
    contract_id: u64,
    rel_path: &str,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE content_rights_contracts SET document_path = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(rel_path)
    .bind(admin_id)
    .bind(contract_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

// ---------------------------------------------------------------------------
// Live TV Operations
// ---------------------------------------------------------------------------

pub async fn list_livetv_channels(pool: &MySqlPool) -> Result<Vec<LiveChannelRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT c.id, c.name, c.name_bn, c.status, c.category_id, c.poster_url, \
                EXISTS(SELECT 1 FROM tv_channel_stream_content_mappings m WHERE m.tv_channel_id = c.id AND (m.server_url IS NOT NULL OR m.embedded IS NOT NULL)) AS stream_configured, \
                (SELECT COUNT(*) FROM live_tv_program_schedules s WHERE s.channel_id = CAST(c.id AS CHAR) AND s.ends_at >= UTC_TIMESTAMP()) AS schedule_count \
         FROM live_tv_channel c WHERE c.deleted_at IS NULL ORDER BY c.name ASC",
    )
    .fetch_all(pool)
    .await
}

pub async fn list_livetv_schedules(
    pool: &MySqlPool,
    query: &SchedulesQuery,
    per_page: u64,
    offset: u64,
) -> Result<(i64, Vec<ScheduleRow>), sqlx::Error> {
    let mut count_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT COUNT(*) FROM live_tv_program_schedules s \
         JOIN live_tv_channel c ON c.id = s.channel_id WHERE c.deleted_at IS NULL",
    );
    let mut data_qb: QueryBuilder<MySql> = QueryBuilder::new(
        "SELECT s.id, s.channel_id, c.name AS channel_name, s.title, s.title_bn, s.description, \
                s.description_bn, s.program_type, s.status, s.starts_at, s.ends_at, s.created_at, s.updated_at \
         FROM live_tv_program_schedules s \
         JOIN live_tv_channel c ON c.id = s.channel_id WHERE c.deleted_at IS NULL",
    );

    if let Some(ref cid) = query.channel_id {
        count_qb.push(" AND s.channel_id = ").push_bind(cid);
        data_qb.push(" AND s.channel_id = ").push_bind(cid);
    }
    if let Some(ref f) = query.from {
        count_qb.push(" AND s.ends_at >= ").push_bind(f);
        data_qb.push(" AND s.ends_at >= ").push_bind(f);
    }
    if let Some(ref t) = query.to {
        count_qb.push(" AND s.starts_at <= ").push_bind(t);
        data_qb.push(" AND s.starts_at <= ").push_bind(t);
    }
    if let Some(ref st) = query.status {
        count_qb.push(" AND s.status = ").push_bind(st);
        data_qb.push(" AND s.status = ").push_bind(st);
    }

    data_qb
        .push(" ORDER BY s.starts_at ASC LIMIT ")
        .push_bind(per_page)
        .push(" OFFSET ")
        .push_bind(offset);

    let total: i64 = count_qb.build_query_scalar().fetch_one(pool).await?;
    let rows: Vec<ScheduleRow> = data_qb.build_query_as().fetch_all(pool).await?;
    Ok((total, rows))
}

pub async fn lock_livetv_channel_exists(
    tx: &mut Transaction<'_, MySql>,
    channel_id: &str,
) -> Result<Option<u64>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT id FROM live_tv_channel WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(channel_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn count_overlapping_schedules(
    tx: &mut Transaction<'_, MySql>,
    channel_id: &str,
    exclude_schedule_id: Option<u64>,
    starts_at: NaiveDateTime,
    ends_at: NaiveDateTime,
) -> Result<i64, sqlx::Error> {
    if let Some(sid) = exclude_schedule_id {
        sqlx::query_scalar(
            "SELECT COUNT(*) FROM live_tv_program_schedules \
             WHERE channel_id = ? AND status != 'cancelled' AND id != ? AND starts_at < ? AND ends_at > ?",
        )
        .bind(channel_id)
        .bind(sid)
        .bind(ends_at)
        .bind(starts_at)
        .fetch_one(&mut **tx)
        .await
    } else {
        sqlx::query_scalar(
            "SELECT COUNT(*) FROM live_tv_program_schedules \
             WHERE channel_id = ? AND status != 'cancelled' AND starts_at < ? AND ends_at > ?",
        )
        .bind(channel_id)
        .bind(ends_at)
        .bind(starts_at)
        .fetch_one(&mut **tx)
        .await
    }
}

pub async fn insert_livetv_schedule(
    tx: &mut Transaction<'_, MySql>,
    input: &ScheduleInput,
    starts: NaiveDateTime,
    ends: NaiveDateTime,
    admin_id: u64,
) -> Result<u64, sqlx::Error> {
    let res = sqlx::query(
        "INSERT INTO live_tv_program_schedules \
         (channel_id, title, title_bn, description, description_bn, program_type, starts_at, ends_at, status, created_by, updated_by, created_at, updated_at) \
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'scheduled', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )
    .bind(&input.channel_id)
    .bind(&input.title)
    .bind(&input.title_bn)
    .bind(&input.description)
    .bind(&input.description_bn)
    .bind(&input.program_type)
    .bind(starts)
    .bind(ends)
    .bind(admin_id)
    .bind(admin_id)
    .execute(&mut **tx)
    .await?;
    Ok(res.last_insert_id())
}

pub async fn find_livetv_schedule_tx(
    tx: &mut Transaction<'_, MySql>,
    schedule_id: u64,
) -> Result<ScheduleRow, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, channel_id, NULL AS channel_name, title, title_bn, description, description_bn, program_type, status, starts_at, ends_at, created_at, updated_at \
         FROM live_tv_program_schedules WHERE id = ?",
    )
    .bind(schedule_id)
    .fetch_one(&mut **tx)
    .await
}

pub async fn lock_livetv_schedule_for_update(
    tx: &mut Transaction<'_, MySql>,
    schedule_id: u64,
) -> Result<Option<ScheduleRow>, sqlx::Error> {
    sqlx::query_as(
        "SELECT id, channel_id, NULL AS channel_name, title, title_bn, description, description_bn, program_type, status, starts_at, ends_at, created_at, updated_at \
         FROM live_tv_program_schedules WHERE id = ? FOR UPDATE",
    )
    .bind(schedule_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_livetv_schedule_row(
    tx: &mut Transaction<'_, MySql>,
    schedule_id: u64,
    input: &ScheduleInput,
    starts: NaiveDateTime,
    ends: NaiveDateTime,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE live_tv_program_schedules \
         SET channel_id = ?, title = ?, title_bn = ?, description = ?, description_bn = ?, \
             program_type = ?, starts_at = ?, ends_at = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() \
         WHERE id = ?",
    )
    .bind(&input.channel_id)
    .bind(&input.title)
    .bind(&input.title_bn)
    .bind(&input.description)
    .bind(&input.description_bn)
    .bind(&input.program_type)
    .bind(starts)
    .bind(ends)
    .bind(admin_id)
    .bind(schedule_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_livetv_schedule_status(
    tx: &mut Transaction<'_, MySql>,
    schedule_id: u64,
) -> Result<Option<String>, sqlx::Error> {
    sqlx::query_scalar("SELECT status FROM live_tv_program_schedules WHERE id = ? FOR UPDATE")
        .bind(schedule_id)
        .fetch_optional(&mut **tx)
        .await
}

pub async fn update_livetv_schedule_status(
    tx: &mut Transaction<'_, MySql>,
    schedule_id: u64,
    status: &str,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE live_tv_program_schedules SET status = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(status)
    .bind(admin_id)
    .bind(schedule_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}

pub async fn lock_livetv_channel_status(
    tx: &mut Transaction<'_, MySql>,
    channel_id: &str,
) -> Result<Option<i8>, sqlx::Error> {
    sqlx::query_scalar(
        "SELECT status FROM live_tv_channel WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
    )
    .bind(channel_id)
    .fetch_optional(&mut **tx)
    .await
}

pub async fn update_livetv_channel_status_row(
    tx: &mut Transaction<'_, MySql>,
    channel_id: &str,
    status: i8,
    admin_id: u64,
) -> Result<(), sqlx::Error> {
    sqlx::query(
        "UPDATE live_tv_channel SET status = ?, updated_by = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?",
    )
    .bind(status)
    .bind(admin_id)
    .bind(channel_id)
    .execute(&mut **tx)
    .await?;
    Ok(())
}
