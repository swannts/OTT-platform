use laravel::db::{self, col};
use serde_json::Value;
use std::collections::HashMap;

#[derive(db::FromRow)]
struct PaymentSetting {
    name: String,
    val: Option<String>,
}

#[derive(Clone)]
pub(super) struct ProviderValidation {
    pub(super) status: String,
    pub(super) validation_id: String,
    pub(super) currency: Option<String>,
    pub(super) amount_minor: Option<i64>,
    pub(super) risk_level: i64,
    pub(super) bank_tran_id: String,
    pub(super) card_type: Option<String>,
    pub(super) risk_title: Option<String>,
    pub(super) tran_date: Option<String>,
    pub(super) error: Option<String>,
}

pub(super) async fn start_checkout(
    sandbox: bool,
    form: &HashMap<&str, String>,
) -> laravel::Result<Option<(String, String)>> {
    let endpoint = if sandbox {
        "https://sandbox.sslcommerz.com/gwprocess/v4/api.php"
    } else {
        "https://securepay.sslcommerz.com/gwprocess/v4/api.php"
    };
    let gateway = reqwest::Client::builder()
        .timeout(std::time::Duration::from_secs(20))
        .build()
        .map_err(|_| laravel::Error::msg("Could not initialize payment gateway client."))?
        .post(endpoint)
        .form(form)
        .send()
        .await;
    let session = match gateway {
        Ok(response) if response.status().is_success() => response
            .text()
            .await
            .ok()
            .and_then(|body| serde_json::from_str::<Value>(&body).ok())
            .filter(|body| body.get("status").and_then(Value::as_str) == Some("SUCCESS"))
            .and_then(|body| {
                let key = body.get("sessionkey")?.as_str()?.to_owned();
                let url = body.get("GatewayPageURL")?.as_str()?.to_owned();
                (!key.is_empty() && !url.is_empty()).then_some((key, url))
            }),
        _ => None,
    };
    Ok(session)
}

pub(super) async fn fetch_provider_validation(
    tran_id: &str,
    val_id: Option<&str>,
    sandbox: bool,
    credentials: &(String, String),
) -> Result<Value, reqwest::Error> {
    let base = if sandbox {
        "https://sandbox.sslcommerz.com"
    } else {
        "https://securepay.sslcommerz.com"
    };
    let endpoint = if val_id.is_some() {
        "validationserverAPI.php"
    } else {
        "merchantTransIDvalidationAPI.php"
    };
    let mut params = HashMap::from([
        ("store_id", credentials.0.as_str()),
        ("store_passwd", credentials.1.as_str()),
        ("format", "json"),
    ]);
    if let Some(val_id) = val_id {
        params.insert("val_id", val_id);
    } else {
        params.insert("tran_id", tran_id);
    }
    let client = reqwest::Client::builder()
        .connect_timeout(std::time::Duration::from_secs(8))
        .timeout(std::time::Duration::from_secs(15))
        .build()?;
    let response = client
        .get(format!("{base}/validator/api/{endpoint}"))
        .query(&params)
        .send()
        .await?
        .error_for_status()?;
    let value: Value = response.json().await?;
    Ok(if let Value::Array(items) = &value {
        items.first().cloned().unwrap_or(Value::Null)
    } else {
        value
    })
}

pub(super) async fn resolve_transaction_credentials(
    sandbox: bool,
    required_store_id: &str,
) -> laravel::Result<Option<(String, String)>> {
    let scope = if sandbox { "sandbox" } else { "live" };
    let prefix = if sandbox {
        "SSLCOMMERZ_SANDBOX"
    } else {
        "SSLCOMMERZ_LIVE"
    };
    let names = [
        format!("sslcommerz_{scope}_store_id"),
        format!("sslcommerz_{scope}_store_password"),
        format!("sslcommerz_{scope}_previous_store_id"),
        format!("sslcommerz_{scope}_previous_store_password"),
        format!("sslcommerz_{scope}_credential_history"),
        "sslcommerz_store_id".into(),
        "sslcommerz_store_password".into(),
    ];
    let rows: Vec<PaymentSetting> = db::table("settings")
        .select(["name", "val"])
        .filter(col("name").is_in(names))
        .get()
        .await?;
    let settings: HashMap<String, String> = rows
        .into_iter()
        .filter_map(|row| row.val.map(|value| (row.name, value)))
        .collect();
    let active_id = settings
        .get(&format!("sslcommerz_{scope}_store_id"))
        .filter(|value| !value.trim().is_empty())
        .cloned()
        .or_else(|| std::env::var(format!("{prefix}_STORE_ID")).ok());
    if active_id.as_deref() == Some(required_store_id)
        && let Some(password) = resolve_setting_secret(
            &settings,
            &format!("sslcommerz_{scope}_store_password"),
            &format!("{prefix}_STORE_PASSWORD"),
        )
    {
        return Ok(Some((required_store_id.to_owned(), password)));
    }
    let previous_id_key = format!("sslcommerz_{scope}_previous_store_id");
    let previous_pass_key = format!("sslcommerz_{scope}_previous_store_password");
    if settings
        .get(&previous_id_key)
        .is_some_and(|id| !id.trim().is_empty() && id == required_store_id)
        && let Some(password) = settings
            .get(&previous_pass_key)
            .filter(|value| !value.trim().is_empty())
            .and_then(|value| decrypt_setting(value).ok())
    {
        return Ok(Some((required_store_id.to_owned(), password)));
    }
    let history_key = format!("sslcommerz_{scope}_credential_history");
    if let Some(history) = settings.get(&history_key).and_then(|value| decrypt_setting(value).ok())
        && let Ok(history) = serde_json::from_str::<HashMap<String, String>>(&history)
        && let Some(password) = history.get(required_store_id).filter(|value| !value.trim().is_empty())
    {
        return Ok(Some((required_store_id.to_owned(), password.clone())));
    }
    let configured_environment = std::env::var("SSLCOMMERZ_SANDBOX")
        .ok()
        .is_none_or(|value| is_truthy(&value));
    if configured_environment == sandbox
        && settings
            .get("sslcommerz_store_id")
            .is_some_and(|id| !id.trim().is_empty() && id == required_store_id)
    {
        if let Some(password) = settings
            .get("sslcommerz_store_password")
            .and_then(|value| decrypt_setting(value).ok())
        {
            return Ok(Some((required_store_id.to_owned(), password)));
        }
        if let Ok(password) = std::env::var("SSLCOMMERZ_STORE_PASSWORD") {
            return Ok(Some((required_store_id.to_owned(), password)));
        }
    }
    Ok(None)
}

fn resolve_setting_secret(
    settings: &HashMap<String, String>,
    setting_key: &str,
    environment_key: &str,
) -> Option<String> {
    if let Some(value) = settings.get(setting_key).filter(|value| !value.trim().is_empty()) {
        return decrypt_setting(value).ok();
    }
    std::env::var(environment_key)
        .ok()
        .filter(|value| !value.trim().is_empty())
}

fn decrypt_setting(value: &str) -> Result<String, &'static str> {
    crate::config::laravel_encryption::decrypt_string(
        value,
        &std::env::var("APP_KEY").map_err(|_| "APP_KEY is missing")?,
    )
}

pub(super) fn normalize_provider_validation(
    value: Value,
    expected_tran_id: &str,
    expected_val_id: Option<&str>,
) -> Option<ProviderValidation> {
    let object = value.as_object()?;
    let status = object.get("status")?.as_str()?.trim().to_ascii_uppercase();
    let tran_id = object
        .get("tran_id")
        .and_then(Value::as_str)
        .unwrap_or("")
        .trim()
        .to_owned();
    let provider_val_id = object
        .get("val_id")
        .and_then(Value::as_str)
        .unwrap_or("")
        .trim()
        .to_owned();
    if (!tran_id.is_empty() && tran_id != expected_tran_id)
        || (matches!(
            status.as_str(),
            "VALID" | "VALIDATED" | "FAILED" | "CANCELLED" | "EXPIRED"
        ) && tran_id != expected_tran_id)
        || (expected_val_id.is_some_and(|expected| !provider_val_id.is_empty() && expected != provider_val_id))
    {
        return None;
    }
    if !matches!(
        status.as_str(),
        "VALID" | "VALIDATED" | "FAILED" | "CANCELLED" | "EXPIRED" | "UNATTEMPTED"
    ) {
        return None;
    }
    let currency = object
        .get("currency_type")
        .or_else(|| object.get("currency"))
        .and_then(Value::as_str)
        .map(|value| value.trim().to_ascii_uppercase())
        .filter(|value| !value.is_empty());
    let amount_minor = object
        .get("currency_amount")
        .or_else(|| object.get("amount"))
        .and_then(parse_decimal_minor);
    if matches!(status.as_str(), "VALID" | "VALIDATED") && (currency.is_none() || amount_minor.is_none()) {
        return None;
    }
    Some(ProviderValidation {
        status,
        validation_id: if expected_val_id.is_some() {
            expected_val_id.unwrap_or_default().to_owned()
        } else {
            provider_val_id
        },
        currency,
        amount_minor,
        risk_level: object.get("risk_level").and_then(Value::as_i64).unwrap_or(0),
        bank_tran_id: object
            .get("bank_tran_id")
            .and_then(Value::as_str)
            .unwrap_or("")
            .to_owned(),
        card_type: object
            .get("card_type")
            .and_then(Value::as_str)
            .map(|value| value.chars().take(64).collect()),
        risk_title: object.get("risk_title").and_then(Value::as_str).map(str::to_owned),
        tran_date: object.get("tran_date").and_then(Value::as_str).map(str::to_owned),
        error: object
            .get("error")
            .and_then(Value::as_str)
            .map(|value| value.chars().take(255).collect()),
    })
}

fn parse_decimal_minor(value: &Value) -> Option<i64> {
    let raw = match value {
        Value::String(value) => value.trim().to_owned(),
        Value::Number(value) => value.to_string(),
        _ => return None,
    };
    if raw.contains(['e', 'E']) {
        return None;
    }
    if !raw.bytes().all(|byte| byte.is_ascii_digit() || byte == b'.') {
        return None;
    }
    let mut parts = raw.split('.');
    let whole_text = parts.next()?;
    if whole_text.is_empty() || (whole_text.len() > 1 && whole_text.starts_with('0')) {
        return None;
    }
    let whole = whole_text.parse::<i64>().ok()?;
    let fraction = parts.next().unwrap_or("");
    if parts.next().is_some() || fraction.len() > 2 || !fraction.bytes().all(|byte| byte.is_ascii_digit()) {
        return None;
    }
    let fraction = match fraction.len() {
        0 => 0,
        1 => fraction.parse::<i64>().ok()? * 10,
        2 => fraction.parse::<i64>().ok()?,
        _ => return None,
    };
    whole.checked_mul(100)?.checked_add(fraction)
}

fn is_truthy(value: &str) -> bool {
    matches!(value.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes" | "on")
}

#[cfg(test)]
mod tests {
    use super::{normalize_provider_validation, parse_decimal_minor};
    use serde_json::json;

    #[test]
    fn provider_amounts_are_parsed_without_float_rounding() {
        assert_eq!(parse_decimal_minor(&json!("123.45")), Some(12345));
        assert_eq!(parse_decimal_minor(&json!("123")), Some(12300));
        assert_eq!(parse_decimal_minor(&json!("1.234")), None);
        assert_eq!(parse_decimal_minor(&json!("1e2")), None);
        assert_eq!(parse_decimal_minor(&json!("-1.00")), None);
    }

    #[test]
    fn provider_validation_requires_matching_transaction_and_amount_evidence() {
        let valid = json!({"status":"VALID","tran_id":"SSLCZ-1","val_id":"VAL-1","currency_type":"BDT","currency_amount":"10.00"});
        assert!(normalize_provider_validation(valid.clone(), "SSLCZ-1", Some("VAL-1")).is_some());
        assert!(normalize_provider_validation(valid.clone(), "SSLCZ-2", Some("VAL-1")).is_none());
        assert!(normalize_provider_validation(valid.clone(), "SSLCZ-1", Some("VAL-2")).is_none());
        assert!(
            normalize_provider_validation(json!({"status":"VALID","tran_id":"SSLCZ-1"}), "SSLCZ-1", None).is_none()
        );
        assert!(normalize_provider_validation(json!({"status":"UNATTEMPTED"}), "SSLCZ-1", None).is_some());
        assert!(normalize_provider_validation(json!({"status":"FAILED"}), "SSLCZ-1", None).is_none());
    }
}
