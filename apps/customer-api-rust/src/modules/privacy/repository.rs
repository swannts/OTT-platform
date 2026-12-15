use std::fs;
use std::path::{Component, Path, PathBuf};

use laravel::db::{self, col};
use laravel::prelude::Dates;
use sha2::{Digest, Sha256};
use uuid::Uuid;

use super::requests::{ValidatedPrivacyRequest, ValidationError};

const DEFAULT_PRIVATE_STORAGE_PATH: &str = "storage/app/private";

#[derive(db::FromRow)]
struct CustomerVerification {
    email_verified_at: Option<String>,
}

#[derive(db::FromRow)]
pub(crate) struct CustomerPrivacyRequest {
    pub(crate) id: String,
    pub(crate) request_type: String,
    pub(crate) status: String,
    pub(crate) customer_note: Option<String>,
    pub(crate) created_at: String,
    pub(crate) updated_at: String,
    pub(crate) resolution_summary: Option<String>,
}

#[derive(db::FromRow)]
pub(crate) struct ExportRecord {
    pub(crate) request_type: String,
    pub(crate) status: String,
    pub(crate) execution_status: Option<String>,
    pub(crate) export_path: Option<String>,
    pub(crate) export_expires_at: Option<String>,
}

impl ExportRecord {
    pub(crate) fn is_ready_for_download(&self) -> bool {
        self.request_type == "access_export"
            && self.status == "resolved"
            && self.execution_status.as_deref().unwrap_or("completed") == "completed"
    }

    pub(crate) fn is_expired(&self) -> bool {
        self.export_expires_at.as_deref().is_some_and(expiry_has_passed)
    }
}

pub(crate) async fn list_for_customer(user_id: i64) -> laravel::Result<Vec<CustomerPrivacyRequest>> {
    db::table("admin_privacy_requests")
        .select([
            "id",
            "request_type",
            "status",
            "customer_note",
            "created_at",
            "updated_at",
            "resolution_summary",
        ])
        .filter(col("user_id").eq(user_id))
        .order_by(col("created_at").desc())
        .limit(50)
        .get()
        .await
}

pub(crate) async fn create_for_customer(
    user_id: i64,
    input: &ValidatedPrivacyRequest,
) -> laravel::Result<Result<CustomerPrivacyRequest, ValidationError>> {
    let id = Uuid::new_v4().to_string();
    let event_id = Uuid::new_v4().to_string();
    let active_key = hex::encode(Sha256::digest(format!("privacy-request:{user_id}").as_bytes()));
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let request_type = input.request_type.as_str();
    let customer_note = input.customer_note.as_deref();

    db::transaction(async |_| {
        let customer: Option<CustomerVerification> = db::table("users")
            .select(["email_verified_at"])
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let Some(customer) = customer else {
            return Ok(Err(ValidationError::new(
                "request",
                "The customer account could not be verified.",
            )));
        };
        if customer.email_verified_at.is_none() {
            return Ok(Err(ValidationError::new(
                "email",
                "Verify your account email before submitting a privacy request.",
            )));
        }
        let active = db::table("admin_privacy_requests")
            .filter(col("active_key").eq(active_key.as_str()))
            .count()
            .await?;
        if active > 0 {
            return Ok(Err(ValidationError::new(
                "request",
                "You already have an open privacy request.",
            )));
        }
        db::table("admin_privacy_requests")
            .insert(db::values! {
                id: id.as_str(),
                user_id: user_id,
                request_type: request_type,
                status: "received",
                customer_note: customer_note,
                identity_verified_at: now.as_str(),
                active_key: active_key.as_str(),
                created_at: now.as_str(),
                updated_at: now.as_str(),
            })
            .await?;
        db::table("admin_privacy_request_events")
            .insert(db::values! {
                id: event_id.as_str(),
                request_id: id.as_str(),
                actor_id: user_id,
                actor_kind: "customer",
                action: "submitted",
                from_status: Option::<&str>::None,
                to_status: "received",
                note: Option::<&str>::None,
                created_at: now.as_str(),
                updated_at: now.as_str(),
            })
            .await?;
        let created: Option<CustomerPrivacyRequest> = db::table("admin_privacy_requests")
            .select([
                "id",
                "request_type",
                "status",
                "customer_note",
                "created_at",
                "updated_at",
                "resolution_summary",
            ])
            .filter(col("id").eq(id.as_str()))
            .first()
            .await?;
        let created = created.ok_or_else(|| {
            laravel::Error::from(std::io::Error::other(
                "Privacy request could not be loaded after creation.",
            ))
        })?;
        Ok(Ok(created))
    })
    .await
}

pub(crate) async fn find_export_for_customer(user_id: i64, request_id: &str) -> laravel::Result<Option<ExportRecord>> {
    db::table("admin_privacy_requests")
        .select([
            "request_type",
            "status",
            "execution_status",
            "export_path",
            "export_expires_at",
        ])
        .filter(col("id").eq(request_id))
        .filter(col("user_id").eq(user_id))
        .first()
        .await
}

pub(crate) fn resolve_export_file(relative_path: &str) -> Option<PathBuf> {
    let root = std::env::var("PRIVATE_STORAGE_PATH").unwrap_or_else(|_| DEFAULT_PRIVATE_STORAGE_PATH.to_owned());
    safe_export_path(Path::new(&root), relative_path)
}

pub(crate) async fn open_export_file(path: &Path) -> Option<(tokio::fs::File, u64)> {
    let length = match tokio::fs::metadata(path).await {
        Ok(metadata) if metadata.is_file() => metadata.len(),
        _ => return None,
    };
    if length == 0 {
        return None;
    }
    let file = tokio::fs::File::open(path).await.ok()?;
    Some((file, length))
}

pub(crate) fn safe_export_path(root: &Path, relative: &str) -> Option<PathBuf> {
    let relative_path = Path::new(relative);
    if relative_path.is_absolute()
        || relative_path
            .components()
            .any(|component| !matches!(component, Component::Normal(_)))
    {
        return None;
    }
    let root = fs::canonicalize(root).ok()?;
    let candidate = fs::canonicalize(root.join(relative_path)).ok()?;
    candidate.starts_with(&root).then_some(candidate)
}

pub(crate) fn expiry_has_passed(value: &str) -> bool {
    let value = value.trim();
    let parsed = jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S", value)
        .or_else(|_| jiff::civil::DateTime::strptime("%Y-%m-%d %H:%M:%S%.f", value));
    parsed
        .and_then(|date| date.to_zoned(jiff::tz::TimeZone::UTC))
        .map(|expiry| expiry.timestamp().as_second() < jiff::Timestamp::now().as_second())
        .unwrap_or(true)
}

#[cfg(test)]
mod tests {
    use std::fs;

    use super::{ExportRecord, expiry_has_passed, safe_export_path};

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

    #[test]
    fn export_record_readiness_requires_resolved_completed_access_export() {
        let ready = ExportRecord {
            request_type: "access_export".to_owned(),
            status: "resolved".to_owned(),
            execution_status: Some("completed".to_owned()),
            export_path: Some("privacy-exports/request.json".to_owned()),
            export_expires_at: None,
        };
        assert!(ready.is_ready_for_download());

        let pending = ExportRecord {
            status: "received".to_owned(),
            ..ready
        };
        assert!(!pending.is_ready_for_download());
    }
}
