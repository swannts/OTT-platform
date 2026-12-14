use std::fs;
use std::path::{Component, Path, PathBuf};

use futures_util::stream;
use laravel::axum::body::Body;
use laravel::axum::extract::Path as RoutePath;
use laravel::axum::http::header::{CONTENT_DISPOSITION, CONTENT_TYPE};
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use tokio::io::AsyncReadExt;

use crate::modules::authentication::resolve_authenticated_customer;

#[derive(db::FromRow)]
struct ExportRecord {
    request_type: String,
    status: String,
    execution_status: Option<String>,
    export_path: Option<String>,
    export_expires_at: Option<String>,
}

/// Download only the authenticated customer's completed, unexpired export.
pub async fn download(RoutePath(request_id): RoutePath<String>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !is_uuid(&request_id) {
        return Ok(error(StatusCode::NOT_FOUND, "Privacy request not found."));
    }

    let record: Option<ExportRecord> = db::table("admin_privacy_requests")
        .select([
            "request_type",
            "status",
            "execution_status",
            "export_path",
            "export_expires_at",
        ])
        .filter(col("id").eq(request_id.as_str()))
        .filter(col("user_id").eq(user_id))
        .first()
        .await?;
    let Some(record) = record else {
        return Ok(error(StatusCode::NOT_FOUND, "Privacy request not found."));
    };
    if record.request_type != "access_export"
        || record.status != "resolved"
        || record.execution_status.as_deref().unwrap_or("completed") != "completed"
    {
        return Ok(error(StatusCode::CONFLICT, "Export is not completed."));
    }
    if record
        .export_expires_at
        .as_deref()
        .is_some_and(|expires_at| expiry_has_passed(expires_at))
    {
        return Ok(error(
            StatusCode::GONE,
            "This privacy export has expired under the configured retention policy.",
        ));
    }
    let Some(relative_path) = record.export_path.as_deref() else {
        return Ok(error(StatusCode::NOT_FOUND, "Privacy export archive is not available."));
    };
    let root = std::env::var("PRIVATE_STORAGE_PATH")
        .unwrap_or_else(|_| "storage/app/private".to_owned());
    let Some(path) = safe_export_path(Path::new(&root), relative_path) else {
        return Ok(error(StatusCode::NOT_FOUND, "Export file not found on storage."));
    };
    let length = match tokio::fs::metadata(&path).await {
        Ok(metadata) if metadata.is_file() => metadata.len(),
        _ => return Ok(error(StatusCode::NOT_FOUND, "Export file not found on storage.")),
    };
    if length == 0 {
        return Ok(error(StatusCode::NOT_FOUND, "Export file not found on storage."));
    }
    let file = match tokio::fs::File::open(path).await {
        Ok(file) => file,
        Err(_) => return Ok(error(StatusCode::NOT_FOUND, "Export file not found on storage.")),
    };
    let body = stream::try_unfold(file, |mut file| async move {
        let mut chunk = vec![0; 64 * 1024];
        let count = file.read(&mut chunk).await?;
        if count == 0 {
            Ok::<_, std::io::Error>(None)
        } else {
            chunk.truncate(count);
            Ok(Some((chunk, file)))
        }
    });

    let mut response = Response::new(Body::from_stream(body));
    response.headers_mut().insert(CONTENT_TYPE, "application/json".parse().expect("static header value"));
    response.headers_mut().insert(
        "content-length",
        length.to_string().parse().expect("file length is a valid header value"),
    );
    response.headers_mut().insert(
        CONTENT_DISPOSITION,
        format!("attachment; filename=\"privacy-export-{request_id}.json\"")
            .parse()
            .expect("validated UUID produces a valid header"),
    );
    response
        .headers_mut()
        .insert("x-content-type-options", "nosniff".parse().expect("static header value"));
    Ok(response)
}

fn safe_export_path(root: &Path, relative: &str) -> Option<PathBuf> {
    let relative_path = Path::new(relative);
    if relative_path.is_absolute()
        || relative_path.components().any(|component| !matches!(component, Component::Normal(_)))
    {
        return None;
    }
    let root = fs::canonicalize(root).ok()?;
    let candidate = fs::canonicalize(root.join(relative_path)).ok()?;
    candidate.starts_with(&root).then_some(candidate)
}

fn expiry_has_passed(value: &str) -> bool {
    let value = value.trim();
    let parsed = jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", value)
        .or_else(|_| jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S%.f", value));
    parsed
        .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
        .map(|expiry| expiry.timestamp().as_second() < jiff::Timestamp::now().as_second())
        .unwrap_or(true)
}

fn is_uuid(value: &str) -> bool {
    value.len() == 36
        && value.bytes().enumerate().all(|(index, byte)| match index {
            8 | 13 | 18 | 23 => byte == b'-',
            _ => byte.is_ascii_hexdigit(),
        })
}

fn error(status: StatusCode, message: &str) -> Response {
    let mut response = Json(serde_json::json!({ "message": message })).into_response();
    *response.status_mut() = status;
    response
}

#[cfg(test)]
mod tests {
    use super::{expiry_has_passed, is_uuid, safe_export_path};
    use std::fs;

    #[test]
    fn privacy_export_ids_require_a_uuid() {
        assert!(is_uuid("14772480-b7bb-46a7-b8cb-172311fc06b7"));
        assert!(!is_uuid("../../secrets"));
        assert!(!is_uuid("14772480-b7bb-46a7-b8cb"));
    }

    #[test]
    fn expired_or_unparseable_exports_fail_closed() {
        assert!(expiry_has_passed("2000-01-01 00:00:00"));
        assert!(expiry_has_passed("invalid"));
    }

    #[test]
    fn private_export_paths_reject_traversal_and_symlink_escape() {
        let directory = std::env::temp_dir().join(format!("ott-privacy-export-{}", std::process::id()));
        let private = directory.join("private");
        let outside = directory.join("outside");
        fs::create_dir_all(private.join("privacy-exports")).unwrap();
        fs::create_dir_all(&outside).unwrap();
        fs::write(private.join("privacy-exports/request.json"), b"{}").unwrap();
        #[cfg(unix)]
        std::os::unix::fs::symlink(&outside, private.join("escape")).unwrap();

        assert!(safe_export_path(&private, "privacy-exports/request.json").is_some());
        assert!(safe_export_path(&private, "../outside/request.json").is_none());
        #[cfg(unix)]
        assert!(safe_export_path(&private, "escape/request.json").is_none());

        fs::remove_dir_all(directory).unwrap();
    }
}
