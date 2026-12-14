use std::collections::HashMap;

use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};
use uuid::Uuid;

use crate::http::handlers::commercial;
use crate::modules::authentication::resolve_authenticated_customer;

#[laravel::input]
#[derive(Default)]
struct CheckoutInput {
    movie_id: Option<Value>,
    r#type: Option<String>,
    payment_method: Option<String>,
    cus_phone: Option<String>,
}

#[derive(db::FromRow)]
struct Customer {
    first_name: Option<String>,
    last_name: Option<String>,
    email: Option<String>,
    mobile: Option<String>,
}

#[derive(db::FromRow)]
struct Setting {
    name: String,
    val: Option<String>,
}

/// Create the Laravel-compatible PPV rental or initialize an SSLCOMMERZ session.
/// The amount is recalculated from catalog and tax data and is never accepted from clients.
pub async fn process(request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    if !write_database_configured() {
        return Ok(error(
            StatusCode::SERVICE_UNAVAILABLE,
            "Customer API write database is not configured.",
        ));
    }
    let input: CheckoutInput = request.parse()?;
    let Some(raw_id) = input.movie_id.as_ref() else {
        return Ok(validation("movie_id", "The movie id field is required."));
    };
    let Some(kind) = input
        .r#type
        .as_deref()
        .filter(|kind| matches!(*kind, "movie" | "tvshow" | "video" | "episode"))
    else {
        return Ok(validation("type", "The selected type is invalid."));
    };
    let Some(content_id) = commercial::parse_content_id(raw_id, kind) else {
        return Ok(validation("movie_id", "The movie id must be a valid content ID."));
    };
    // PHP's checkout request contract requires an integer and verified_payments.purchase_id
    // is an unsigned BIGINT. Keep that storage boundary even though price lookup accepts UUIDs.
    let Some(purchase_id) = content_id.parse::<i64>().ok().filter(|id| *id > 0) else {
        return Ok(validation("movie_id", "The movie id field must be an integer."));
    };
    let Some(quote) = commercial::pay_per_view_quote(&content_id, kind, &request).await? else {
        return Ok(error(StatusCode::NOT_FOUND, "Content not found."));
    };
    let amount = quote.get("total_amount").and_then(Value::as_f64).unwrap_or(0.0);
    let payment_method = input
        .payment_method
        .as_deref()
        .unwrap_or("")
        .trim()
        .to_ascii_lowercase();
    if !matches!(payment_method.as_str(), "sslcommerz" | "free") {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "Only SSLCOMMERZ is active for Bangladesh web checkout.",
        ));
    }
    if payment_method == "free" && amount > 0.0 {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "This content is not eligible for free checkout.",
        ));
    }

    let customer: Option<Customer> = db::table("users")
        .select(["first_name", "last_name", "email", "mobile"])
        .filter(col("id").eq(user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(customer) = customer else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    if amount <= 0.0 {
        let result = activate_free_rental(user_id, &content_id, kind, &quote).await?;
        return Ok(Json(json!({"status": true, "message": "Content rented successfully.", "data": {"success": true, "ppv": result}})).into_response());
    }

    let settings: Vec<Setting> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in([
            "sslcommerz_payment_method",
            "sslcommerz_sandbox",
            "sslcommerz_store_id",
            "sslcommerz_store_password",
            "sslcommerz_sandbox_store_id",
            "sslcommerz_sandbox_store_password",
            "sslcommerz_live_store_id",
            "sslcommerz_live_store_password",
        ]))
        .get()
        .await?;
    let settings: HashMap<String, String> = settings
        .into_iter()
        .filter_map(|row| row.val.map(|val| (row.name, val)))
        .collect();
    let enabled = settings
        .get("sslcommerz_payment_method")
        .map(|value| is_truthy(value))
        .or_else(|| std::env::var("SSLCOMMERZ_ENABLED").ok().map(|value| is_truthy(&value)))
        .unwrap_or(true);
    if !enabled {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "SSLCOMMERZ checkout is currently unavailable.",
        ));
    }
    let sandbox = settings
        .get("sslcommerz_sandbox")
        .map(|value| is_truthy(value))
        .or_else(|| std::env::var("SSLCOMMERZ_SANDBOX").ok().map(|value| is_truthy(&value)))
        .unwrap_or(true);
    let (store_id, store_password) = match resolve_credentials(&settings, sandbox) {
        Some(credentials) => credentials,
        None => {
            return Ok(error(
                StatusCode::SERVICE_UNAVAILABLE,
                "SSLCOMMERZ checkout is not configured.",
            ));
        }
    };
    let Some(phone) =
        normalize_bangladesh_phone(input.cus_phone.as_deref().or(customer.mobile.as_deref()).unwrap_or(""))
    else {
        return Ok(validation(
            "cus_phone",
            "A valid Bangladesh mobile number is required for SSLCOMMERZ checkout.",
        ));
    };
    let title = quote.get("content_title").and_then(Value::as_str).unwrap_or("Content");
    let amount_text = format!("{amount:.2}");
    let transaction_id = format!("SSLCZ-{}", Uuid::new_v4().simple().to_string().to_ascii_uppercase());
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let amount_minor = (amount * 100.0).round() as i64;
    let metadata = json!({"status":"initiated", "sandbox":sandbox, "store_id":store_id, "content_type":kind});
    db::table("verified_payments")
        .insert(db::values! {
            gateway: "sslcommerz", provider_reference: transaction_id.clone(), user_id: user_id,
            purchase_type: "pay_per_view", purchase_id: purchase_id, amount_minor: amount_minor,
            currency: "BDT", gateway_metadata: metadata, created_at: now.clone(), updated_at: now.clone(),
        })
        .await?;

    let base_url = std::env::var("PHP_API_PUBLIC_URL")
        .or_else(|_| std::env::var("PUBLIC_ASSET_BASE_URL"))
        .or_else(|_| std::env::var("APP_URL"))
        .unwrap_or_else(|_| "http://localhost:8000".into());
    let full_name = [customer.first_name.as_deref(), customer.last_name.as_deref()]
        .into_iter()
        .flatten()
        .filter(|part| !part.trim().is_empty())
        .collect::<Vec<_>>()
        .join(" ");
    let mut form = HashMap::new();
    form.insert("store_id", store_id.clone());
    form.insert("store_passwd", store_password);
    form.insert("total_amount", amount_text);
    form.insert("currency", "BDT".into());
    form.insert("tran_id", transaction_id.clone());
    form.insert(
        "success_url",
        format!("{}/api/v3/payments/sslcommerz/success", base_url.trim_end_matches('/')),
    );
    form.insert(
        "fail_url",
        format!("{}/api/v3/payments/sslcommerz/fail", base_url.trim_end_matches('/')),
    );
    form.insert(
        "cancel_url",
        format!("{}/api/v3/payments/sslcommerz/cancel", base_url.trim_end_matches('/')),
    );
    form.insert(
        "ipn_url",
        format!("{}/api/webhooks/sslcommerz/ipn", base_url.trim_end_matches('/')),
    );
    form.insert(
        "cus_name",
        if full_name.is_empty() {
            "Customer".into()
        } else {
            full_name
        },
    );
    form.insert("cus_email", customer.email.unwrap_or_default());
    form.insert("cus_phone", phone);
    form.insert("product_name", format!("Pay-Per-View: {title}"));
    form.insert("product_category", "OTT PPV".into());
    form.insert("value_a", "pay_per_view".into());
    form.insert("value_b", content_id.clone());
    form.insert("value_c", user_id.to_string());
    form.insert("value_d", kind.to_owned());

    let endpoint = if sandbox {
        "https://sandbox.sslcommerz.com/gwprocess/v4/api.php"
    } else {
        "https://securepay.sslcommerz.com/gwprocess/v4/api.php"
    };
    let gateway_result = reqwest::Client::builder()
        .timeout(std::time::Duration::from_secs(20))
        .build()
        .map_err(|_| laravel::Error::msg("Could not initialize payment gateway client."))?
        .post(endpoint)
        .form(&form)
        .send()
        .await;
    let (session_key, redirect_url) = match gateway_result {
        Ok(response) if response.status().is_success() => match response
            .text()
            .await
            .ok()
            .and_then(|body| serde_json::from_str::<Value>(&body).ok())
        {
            Some(body) if body.get("status").and_then(Value::as_str) == Some("SUCCESS") => {
                let session = body.get("sessionkey").and_then(Value::as_str).unwrap_or("").to_owned();
                let url = body
                    .get("GatewayPageURL")
                    .and_then(Value::as_str)
                    .unwrap_or("")
                    .to_owned();
                if session.is_empty() || url.is_empty() {
                    (None, None)
                } else {
                    (Some(session), Some(url))
                }
            }
            _ => (None, None),
        },
        _ => (None, None),
    };
    let (Some(session_key), Some(redirect_url)) = (session_key, redirect_url) else {
        db::table("verified_payments").filter(col("provider_reference").eq(transaction_id.clone()))
            .update(db::values! { gateway_metadata: json!({"status":"init_failed", "sandbox":sandbox, "store_id":store_id, "content_type":kind}), updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string() }).await?;
        return Ok(error(
            StatusCode::BAD_GATEWAY,
            "Unable to initialize SSLCOMMERZ payment. Please try again.",
        ));
    };
    db::table("verified_payments").filter(col("provider_reference").eq(transaction_id.clone()))
        .update(db::values! { gateway_metadata: json!({"status":"pending", "sandbox":sandbox, "store_id":store_id, "content_type":kind, "sessionkey":session_key}), updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string() }).await?;
    Ok(Json(json!({"status":true, "message":"SSLCOMMERZ checkout session created.", "data":{"gateway":"sslcommerz", "tran_id":transaction_id, "sessionkey":session_key, "redirect_url":redirect_url}})).into_response())
}

async fn activate_free_rental(user_id: i64, content_id: &str, kind: &str, quote: &Value) -> laravel::Result<Value> {
    let availability = quote
        .get("available_for_days")
        .and_then(Value::as_i64)
        .unwrap_or(2)
        .max(1);
    let access_duration = quote
        .get("access_duration_days")
        .and_then(Value::as_i64)
        .unwrap_or(availability)
        .max(1);
    let id = db::transaction(async |_| {
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let expiry = laravel::now()
            .checked_add(laravel::time::SignedDuration::from_secs(availability * 86_400))
            .map_err(|err| laravel::Error::msg(format!("Rental expiration could not be calculated: {err}")))?
            .format("%Y-%m-%d %H:%M:%S")
            .to_string();
        let content_price = quote.get("original_price").and_then(Value::as_f64).unwrap_or(0.0);
        let available_for = availability.to_string();
        let ppv_id = db::table("pay_per_views").insert_get_id(db::values! {
            user_id: user_id, movie_id: content_id.to_owned(), r#type: kind.to_owned(),
            content_price: content_price,
            price: 0.0_f64, discount_percentage: 0.0_f64, view_expiry_date: expiry.clone(),
            access_duration: access_duration, available_for: available_for.clone(), created_at: now.clone(), updated_at: now.clone(),
        }, "id").await?;
        let transaction_id = format!("FREE-{}", Uuid::new_v4().simple());
        db::table("payperviewstransactions")
            .insert(db::values! {
                user_id: user_id, amount: 0.0_f64, payment_type: "free", payment_status: "paid",
                transaction_id: transaction_id, pay_per_view_id: ppv_id, created_at: now.clone(), updated_at: now.clone(),
            })
            .await?;
        Ok(json!({
            "id": ppv_id,
            "user_id": user_id,
            "movie_id": content_id,
            "type": kind,
            "content_price": content_price,
            "price": 0,
            "discount_percentage": 0,
            "first_play_date": null,
            "view_expiry_date": expiry,
            "access_duration": access_duration,
            "available_for": available_for,
            "created_at": now,
            "updated_at": now,
        }))
    })
    .await?;
    Ok(id)
}

pub(super) fn resolve_credentials(settings: &HashMap<String, String>, sandbox: bool) -> Option<(String, String)> {
    let scope = if sandbox { "sandbox" } else { "live" };
    let prefix = if sandbox {
        "SSLCOMMERZ_SANDBOX"
    } else {
        "SSLCOMMERZ_LIVE"
    };
    let scoped_id = settings
        .get(&format!("sslcommerz_{scope}_store_id"))
        .cloned()
        .or_else(|| std::env::var(format!("{prefix}_STORE_ID")).ok());
    let scoped_password_setting = settings.get(&format!("sslcommerz_{scope}_store_password"));
    let scoped_password = scoped_password_setting
        .cloned()
        .or_else(|| std::env::var(format!("{prefix}_STORE_PASSWORD")).ok());
    let (store_id, raw_password, encrypted_password) = if scoped_id.is_some() || scoped_password.is_some() {
        (scoped_id?, scoped_password?, scoped_password_setting.is_some())
    } else {
        // Legacy credentials belong only to the environment configured by the
        // original Laravel SSLCOMMERZ_SANDBOX setting.
        let configured_environment = std::env::var("SSLCOMMERZ_SANDBOX")
            .ok()
            .map(|value| is_truthy(&value))
            .unwrap_or(true);
        if sandbox != configured_environment {
            return None;
        }
        let legacy_password_setting = settings.get("sslcommerz_store_password");
        (
            settings
                .get("sslcommerz_store_id")
                .cloned()
                .or_else(|| std::env::var("SSLCOMMERZ_STORE_ID").ok())?,
            legacy_password_setting
                .cloned()
                .or_else(|| std::env::var("SSLCOMMERZ_STORE_PASSWORD").ok())?,
            legacy_password_setting.is_some(),
        )
    };
    let password = if encrypted_password {
        crate::config::laravel_encryption::decrypt_string(&raw_password, &std::env::var("APP_KEY").ok()?).ok()?
    } else {
        raw_password
    };
    if store_id.trim().is_empty() || password.trim().is_empty() {
        return None;
    }
    Some((store_id, password))
}

pub(super) fn normalize_bangladesh_phone(phone: &str) -> Option<String> {
    let digits: String = phone.chars().filter(char::is_ascii_digit).collect();
    let local = if let Some(rest) = digits.strip_prefix("880") {
        format!("0{rest}")
    } else if digits.starts_with('1') && digits.len() == 10 {
        format!("0{digits}")
    } else {
        digits
    };
    (local.len() == 11 && local.starts_with("01") && matches!(local.as_bytes()[2], b'3'..=b'9')).then_some(local)
}

pub(super) fn write_database_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|url| !url.trim().is_empty())
}
fn is_truthy(value: &str) -> bool {
    matches!(value.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes" | "on")
}
fn validation(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({"status":false,"message":message,"errors":{field:[message]}})),
    )
        .into_response()
}
fn error(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({"status":false,"message":message,"code":status.as_u16()})),
    )
        .into_response()
}

#[cfg(test)]
mod tests {
    use super::{normalize_bangladesh_phone, resolve_credentials};
    use std::collections::HashMap;

    #[test]
    fn accepts_only_normalized_bangladesh_mobile_numbers() {
        assert_eq!(
            normalize_bangladesh_phone("+8801712345678").as_deref(),
            Some("01712345678")
        );
        assert_eq!(normalize_bangladesh_phone("1712345678").as_deref(), Some("01712345678"));
        assert!(normalize_bangladesh_phone("02012345678").is_none());
    }

    #[test]
    fn does_not_fall_back_to_live_credentials_when_sandbox_credentials_are_partial() {
        let mut settings = HashMap::new();
        settings.insert("sslcommerz_sandbox_store_id".into(), "sandbox-id".into());
        settings.insert("sslcommerz_live_store_id".into(), "live-id".into());
        assert!(resolve_credentials(&settings, true).is_none());
    }
}
