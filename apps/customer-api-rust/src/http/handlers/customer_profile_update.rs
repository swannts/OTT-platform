use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::http::UploadedFile;
use laravel::prelude::*;
use laravel::validation::ValidRequest;
use serde_json::json;

use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[laravel::input]
#[validate(anyone)]
pub struct UpdateProfileInput {
    first_name: Option<String>,
    last_name: Option<String>,
    email: Option<String>,
    mobile: Option<String>,
    country_code: Option<String>,
    gender: Option<String>,
    date_of_birth: Option<String>,
    address: Option<String>,
    #[validate(image, max_kilobytes(5120))]
    file_url: Option<UploadedFile>,
}

#[derive(db::FromRow)]
struct CurrentProfile {
    id: i64,
    first_name: Option<String>,
    last_name: Option<String>,
    country_code: Option<String>,
    gender: Option<String>,
    address: Option<String>,
    file_url: Option<String>,
    login_type: Option<String>,
    email_verified_at: Option<String>,
}

/// Update only customer-editable profile fields for the authenticated account.
pub async fn update(input: ValidRequest<UpdateProfileInput>) -> laravel::Result<Response> {
    let (form, request) = input.into_parts();
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_connection_configured() {
        return Ok(error_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }

    let Some(email) = form.email.as_deref().map(str::trim).filter(|value| !value.is_empty()) else {
        return Ok(validation_error("email", "The email field is required."));
    };
    let Some(mobile) = form.mobile.as_deref().map(str::trim).filter(|value| !value.is_empty()) else {
        return Ok(validation_error("mobile", "The mobile field is required."));
    };
    let Some(date_of_birth) = form
        .date_of_birth
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
    else {
        return Ok(validation_error(
            "date_of_birth",
            "The date of birth field is required.",
        ));
    };
    if !valid_email(email) {
        return Ok(validation_error("email", "The email must be a valid email address."));
    }
    let today = laravel::now().format("%Y-%m-%d").to_string();
    if !valid_date(date_of_birth) || date_of_birth > today.as_str() {
        return Ok(validation_error(
            "date_of_birth",
            "The date of birth must be a valid date on or before today.",
        ));
    }
    if form
        .first_name
        .as_deref()
        .is_some_and(|value| value.chars().count() > 50)
        || form
            .last_name
            .as_deref()
            .is_some_and(|value| value.chars().count() > 50)
    {
        return Ok(error_response(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Name fields may not exceed 50 characters.",
        ));
    }
    if form
        .gender
        .as_deref()
        .is_some_and(|value| !value.is_empty() && !matches!(value, "male" | "female" | "other"))
    {
        return Ok(validation_error("gender", "The selected gender is invalid."));
    }

    let email_taken = db::table("users")
        .filter(col("email").eq(email))
        .filter(col("id").ne(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    if email_taken > 0 {
        return Ok(validation_error("email", "The email has already been taken."));
    }
    let mobile_taken = db::table("users")
        .filter(col("mobile").eq(mobile))
        .filter(col("id").ne(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .count()
        .await?;
    if mobile_taken > 0 {
        return Ok(validation_error("mobile", "The mobile has already been taken."));
    }

    let current: Option<CurrentProfile> = db::table("users")
        .select([
            "id",
            "first_name",
            "last_name",
            "country_code",
            "gender",
            "address",
            "file_url",
            "login_type",
            "email_verified_at",
        ])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(current) = current else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let first_name = form
        .first_name
        .as_deref()
        .unwrap_or(current.first_name.as_deref().unwrap_or(""));
    let last_name = form
        .last_name
        .as_deref()
        .unwrap_or(current.last_name.as_deref().unwrap_or(""));
    let country_code = form
        .country_code
        .as_deref()
        .or(current.country_code.as_deref())
        .unwrap_or("");
    let gender = form.gender.as_deref().or(current.gender.as_deref()).unwrap_or("");
    let address = form.address.as_deref().or(current.address.as_deref()).unwrap_or("");
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::table("users")
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .update(db::values! {
            first_name: first_name,
            last_name: last_name,
            email: email,
            mobile: mobile,
            country_code: country_code,
            gender: gender,
            date_of_birth: date_of_birth,
            address: address,
            updated_at: now.clone(),
        })
        .await?;

    let stored_file = if let Some(file) = form.file_url {
        Some(file.store("users/image").disk("public").await?)
    } else {
        None
    };
    if let Some(path) = stored_file.as_deref() {
        let filename = path.rsplit('/').next().unwrap_or(path);
        db::table("users")
            .filter(col("id").eq(viewer.user_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! { file_url: filename, updated_at: now })
            .await?;
    }

    let file_url = stored_file
        .as_deref()
        .map(|path| format!("{}/storage/{}", asset_base_url().trim_end_matches('/'), path))
        .or_else(|| current.file_url.as_deref().map(profile_image_url));
    let full_name = [first_name, last_name]
        .into_iter()
        .filter(|part| !part.trim().is_empty())
        .collect::<Vec<_>>()
        .join(" ");
    Ok(Json(json!({
        "status": true,
        "data": {
            "id": current.id,
            "first_name": first_name,
            "last_name": last_name,
            "full_name": full_name,
            "email": email,
            "mobile": mobile,
            "country_code": country_code,
            "gender": gender,
            "date_of_birth": date_of_birth,
            "address": address,
            "login_type": current.login_type,
            "email_verified_at": current.email_verified_at,
            "file_url": file_url,
            "profile_image": file_url,
        },
        "message": "Profile updated.",
    }))
    .into_response())
}

fn valid_email(value: &str) -> bool {
    let Some((local, domain)) = value.rsplit_once('@') else {
        return false;
    };
    !local.is_empty() && domain.contains('.') && !domain.starts_with('.') && !domain.ends_with('.')
}

fn valid_date(value: &str) -> bool {
    let mut parts = value.split('-');
    let (Some(year), Some(month), Some(day), None) = (parts.next(), parts.next(), parts.next(), parts.next()) else {
        return false;
    };
    if year.len() != 4 || month.len() != 2 || day.len() != 2 {
        return false;
    }
    let (Ok(year), Ok(month), Ok(day)) = (year.parse::<u32>(), month.parse::<u32>(), day.parse::<u32>()) else {
        return false;
    };
    if !(1..=12).contains(&month) {
        return false;
    }
    let leap_year = year % 4 == 0 && (year % 100 != 0 || year % 400 == 0);
    let days_in_month = match month {
        2 if leap_year => 29,
        2 => 28,
        4 | 6 | 9 | 11 => 30,
        _ => 31,
    };
    (1..=days_in_month).contains(&day)
}

fn asset_base_url() -> String {
    std::env::var("PUBLIC_ASSET_BASE_URL")
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_default()
}

fn profile_image_url(filename: &str) -> String {
    format!(
        "{}/storage/users/image/{}",
        asset_base_url().trim_end_matches('/'),
        filename
    )
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] }, "code": 422 })),
    )
        .into_response()
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{valid_date, valid_email};

    #[test]
    fn validates_email_shape() {
        assert!(valid_email("user@example.org"));
        assert!(!valid_email("user@localhost"));
        assert!(!valid_email("@example.org"));
    }

    #[test]
    fn validates_strict_calendar_dates() {
        assert!(valid_date("2000-02-29"));
        assert!(!valid_date("2001-02-29"));
        assert!(!valid_date("01/02/2000"));
    }
}
