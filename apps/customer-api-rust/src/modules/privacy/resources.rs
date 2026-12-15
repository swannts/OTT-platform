use futures_util::stream;
use laravel::axum::body::Body;
use laravel::axum::http::header::{CONTENT_DISPOSITION, CONTENT_TYPE};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use tokio::io::AsyncReadExt;

use super::repository::CustomerPrivacyRequest;
use super::requests::ValidationError;

/// Map a privacy request record to its public JSON representation, omitting internal storage fields.
pub(crate) fn privacy_request_resource(record: CustomerPrivacyRequest) -> Value {
    json!({
        "id": record.id,
        "request_type": record.request_type,
        "status": record.status,
        "customer_note": record.customer_note,
        "created_at": record.created_at,
        "updated_at": record.updated_at,
        "resolution_summary": record.resolution_summary,
    })
}

pub(crate) fn privacy_request_collection(records: Vec<CustomerPrivacyRequest>) -> Response {
    let data: Vec<Value> = records.into_iter().map(privacy_request_resource).collect();
    Json(json!({ "data": data })).into_response()
}

pub(crate) fn privacy_request_created(record: CustomerPrivacyRequest) -> Response {
    (
        StatusCode::CREATED,
        Json(json!({ "data": privacy_request_resource(record) })),
    )
        .into_response()
}

pub(crate) fn validation_error(error: ValidationError) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "message": error.message, "errors": { error.field: [error.message] } })),
    )
        .into_response()
}

pub(crate) fn api_error(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

pub(crate) fn export_error(status: StatusCode, message: &str) -> Response {
    let mut response = Json(json!({ "message": message })).into_response();
    *response.status_mut() = status;
    response
}

pub(crate) fn export_download_response(request_id: &str, file: tokio::fs::File, length: u64) -> Response {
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
    response
        .headers_mut()
        .insert(CONTENT_TYPE, "application/json".parse().expect("static header value"));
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
    response.headers_mut().insert(
        "x-content-type-options",
        "nosniff".parse().expect("static header value"),
    );
    response
}

#[cfg(test)]
mod tests {
    use super::privacy_request_resource;
    use crate::modules::privacy::repository::CustomerPrivacyRequest;

    #[test]
    fn privacy_request_resource_exposes_only_public_fields() {
        let resource = privacy_request_resource(CustomerPrivacyRequest {
            id: "14772480-b7bb-46a7-b8cb-172311fc06b7".to_owned(),
            request_type: "access_export".to_owned(),
            status: "resolved".to_owned(),
            customer_note: Some("Need a copy".to_owned()),
            created_at: "2026-12-15 10:00:00".to_owned(),
            updated_at: "2026-12-15 10:05:00".to_owned(),
            resolution_summary: Some("Ready".to_owned()),
        });

        let object = resource.as_object().expect("resource should be an object");
        assert_eq!(object.len(), 7);
        assert_eq!(object["id"], "14772480-b7bb-46a7-b8cb-172311fc06b7");
        assert_eq!(object["request_type"], "access_export");
        assert_eq!(object["status"], "resolved");
        assert_eq!(object["customer_note"], "Need a copy");
        assert_eq!(object["created_at"], "2026-12-15 10:00:00");
        assert_eq!(object["updated_at"], "2026-12-15 10:05:00");
        assert_eq!(object["resolution_summary"], "Ready");
        assert!(!object.contains_key("export_path"));
        assert!(!object.contains_key("active_key"));
    }
}
