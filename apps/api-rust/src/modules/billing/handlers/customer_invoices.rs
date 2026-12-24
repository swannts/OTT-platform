use std::fs;
use std::path::PathBuf;

use laravel::axum::extract::Path;
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::json;

use crate::modules::authentication::resolve_authenticated_customer;

#[derive(db::FromRow)]
struct InvoiceRecord {
    id: i64,
    amount: Option<f64>,
    currency: Option<String>,
    description: Option<String>,
    created_at: Option<String>,
}

/// Return a generated subscription invoice for an owned subscription.
pub async fn subscription(Path(id): Path<i64>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let row: Option<InvoiceRecord> = db::table("subscriptions as s")
        .left_join("plans as p", col("p.id").eq(col("s.plan_id")))
        .select([
            "s.id",
            "s.total_amount as amount",
            "p.name as description",
            "s.created_at",
        ])
        .filter(col("s.id").eq(id))
        .filter(col("s.user_id").eq(user_id))
        .filter(col("s.deleted_at").is_null())
        .first()
        .await?;
    let Some(row) = row else {
        return Ok(error(StatusCode::NOT_FOUND, "Subscription not found."));
    };
    invoice_response("subscription", row, 1.0)
}

/// Return a generated invoice for an owned, fulfilled subscription payment.
pub async fn subscription_payment(Path(id): Path<i64>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let row: Option<InvoiceRecord> = db::table("verified_payments as vp")
        .left_join("subscriptions as s", col("s.id").eq(col("vp.fulfillment_id")))
        .left_join("plans as p", col("p.id").eq(col("s.plan_id")))
        .select([
            "vp.id",
            "vp.amount_minor as amount",
            "vp.currency",
            "p.name as description",
            "vp.created_at",
        ])
        .filter(col("vp.id").eq(id))
        .filter(col("vp.user_id").eq(user_id))
        .filter(col("vp.purchase_type").eq("subscription"))
        .filter(col("vp.fulfillment_type").eq("subscription"))
        .filter(col("vp.fulfilled_at").is_not_null())
        .first()
        .await?;
    let Some(row) = row else {
        return Ok(error(StatusCode::NOT_FOUND, "Subscription payment not found."));
    };
    invoice_response("subscription-payment", row, 100.0)
}

/// Return a generated invoice for an owned PPV rental.
pub async fn pay_per_view(Path(id): Path<i64>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let row: Option<InvoiceRecord> = db::table("pay_per_views as ppv")
        .left_join("entertainments as e", col("e.id").eq(col("ppv.movie_id")))
        .select([
            "ppv.id",
            "ppv.price as amount",
            "e.name as description",
            "ppv.created_at",
        ])
        .filter(col("ppv.id").eq(id))
        .filter(col("ppv.user_id").eq(user_id))
        .first()
        .await?;
    let Some(row) = row else {
        return Ok(error(StatusCode::NOT_FOUND, "Pay-per-view purchase not found."));
    };
    invoice_response("pay-per-view", row, 1.0)
}

fn invoice_response(kind: &str, row: InvoiceRecord, amount_scale: f64) -> laravel::Result<Response> {
    let storage_root = std::env::var("PUBLIC_STORAGE_PATH").unwrap_or_else(|_| "storage/app/public".to_owned());
    let directory = PathBuf::from(storage_root).join("invoices");
    fs::create_dir_all(&directory).map_err(|_| laravel::Error::msg("Invoice storage is unavailable."))?;
    let filename = format!("rust_{kind}_{}.pdf", row.id);
    let path = directory.join(&filename);
    let pdf = render_invoice_pdf(&row, amount_scale);
    fs::write(&path, pdf).map_err(|_| laravel::Error::msg("Could not store invoice."))?;
    let base_url = ["PUBLIC_ASSET_BASE_URL", "APP_URL"]
        .into_iter()
        .find_map(|name| {
            std::env::var(name)
                .ok()
                .map(|value| value.trim().to_owned())
                .filter(|value| !value.is_empty())
        })
        .unwrap_or_default();
    let url = format!("{}/storage/invoices/{filename}", base_url.trim_end_matches('/'));
    Ok(Json(json!({
        "status": true,
        "data": {"invoice_url": url.clone()},
        "invoice_url": url,
    }))
    .into_response())
}

// A small dependency-free PDF writer keeps invoice downloads available in the
// customer API image. Non-ASCII text is transliterated conservatively because
// the built-in PDF font is Helvetica; amounts and ownership remain exact.
fn render_invoice_pdf(row: &InvoiceRecord, amount_scale: f64) -> Vec<u8> {
    let amount = row.amount.unwrap_or_default();
    let currency = row.currency.as_deref().unwrap_or("BDT");
    let description = row.description.as_deref().unwrap_or("OTT subscription or rental");
    let created = row.created_at.as_deref().unwrap_or("-");
    let lines = [
        invoice_title(),
        format!("Invoice: {}", row.id),
        format!("Description: {}", ascii(description)),
        format!("Amount: {currency} {:.2}", amount / amount_scale),
        format!("Date: {}", ascii(created)),
    ];
    let mut stream = String::from("BT /F1 18 Tf 50 790 Td ");
    for (index, line) in lines.iter().enumerate() {
        if index > 0 {
            stream.push_str("0 -32 Td /F1 12 Tf ");
        }
        stream.push('(');
        stream.push_str(&pdf_escape(line));
        stream.push_str(") Tj ");
    }
    stream.push_str("ET");
    let objects = [
        "<< /Type /Catalog /Pages 2 0 R >>".to_owned(),
        "<< /Type /Pages /Kids [3 0 R] /Count 1 >>".to_owned(),
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>".to_owned(),
        "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>".to_owned(),
        format!("<< /Length {} >>\nstream\n{}\nendstream", stream.len(), stream),
    ];
    let mut output = b"%PDF-1.4\n".to_vec();
    let mut offsets = vec![0usize];
    for (index, object) in objects.iter().enumerate() {
        offsets.push(output.len());
        output.extend_from_slice(format!("{} 0 obj\n{}\nendobj\n", index + 1, object).as_bytes());
    }
    let xref_offset = output.len();
    output.extend_from_slice(format!("xref\n0 {}\n0000000000 65535 f \n", offsets.len()).as_bytes());
    for offset in offsets.iter().skip(1) {
        output.extend_from_slice(format!("{offset:010} 00000 n \n").as_bytes());
    }
    output.extend_from_slice(
        format!(
            "trailer\n<< /Size {} /Root 1 0 R >>\nstartxref\n{xref_offset}\n%%EOF",
            offsets.len()
        )
        .as_bytes(),
    );
    output
}

fn invoice_title() -> String {
    let brand = ["APP_BRAND_NAME", "APP_NAME"]
        .into_iter()
        .find_map(|name| {
            std::env::var(name)
                .ok()
                .map(|value| value.trim().to_owned())
                .filter(|value| !value.is_empty())
        })
        .unwrap_or_default();
    if brand.is_empty() {
        "Invoice".to_owned()
    } else {
        format!("{} - Invoice", ascii(&brand))
    }
}

fn ascii(value: &str) -> String {
    value
        .chars()
        .map(|character| if character.is_ascii() { character } else { '?' })
        .collect()
}

fn pdf_escape(value: &str) -> String {
    value
        .replace('\\', "\\\\")
        .replace('(', "\\(")
        .replace(')', "\\)")
        .replace(['\n', '\r'], " ")
}

fn error(status: StatusCode, message: &str) -> Response {
    let mut response = Json(json!({"status": false, "message": message})).into_response();
    *response.status_mut() = status;
    response
}

#[cfg(test)]
mod tests {
    use super::{InvoiceRecord, invoice_title, pdf_escape, render_invoice_pdf};

    #[test]
    fn renders_a_valid_pdf_document_with_escaped_customer_data() {
        let pdf = render_invoice_pdf(
            &InvoiceRecord {
                id: 9,
                amount: Some(12.5),
                currency: Some("BDT".to_owned()),
                description: Some("Movie (Bangla)".to_owned()),
                created_at: Some("2026-12-14".to_owned()),
            },
            1.0,
        );
        let content = String::from_utf8(pdf).expect("PDF syntax should be ASCII");
        let expected_title = invoice_title();
        assert!(content.starts_with("%PDF-1.4"));
        assert!(content.contains(&pdf_escape(&expected_title)));
        assert!(content.contains("Movie \\(Bangla\\)"));
        assert!(content.ends_with("%%EOF"));
    }
}
