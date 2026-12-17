use laravel::db::{self, col};
use laravel::prelude::Dates;
use serde_json::Value;

#[derive(db::FromRow)]
pub(super) struct PpvWindow {
    pub(super) id: i64,
    first_play_date: Option<String>,
    view_expiry_date: Option<String>,
    access_duration: Option<i64>,
    calculated_expiry: Option<String>,
}

#[derive(db::FromRow)]
struct PpvTransaction {
    amount: f64,
    payment_type: String,
    transaction_id: Option<String>,
}

#[derive(db::FromRow)]
struct VerifiedPpvPayment {
    fulfilled_at: Option<String>,
    gateway_metadata: Option<String>,
}

pub(super) async fn start_ppv_playback_window(
    user_id: i64,
    content_id: &str,
    content_type: &str,
) -> laravel::Result<bool> {
    let mut types = vec![content_type.to_owned()];
    if content_type == "episode" {
        types.push("tvshow".to_owned());
    }
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::transaction(async |_| {
        let purchases: Vec<PpvWindow> = db::table("pay_per_views")
            .select(["id", "first_play_date", "view_expiry_date", "access_duration", "DATE_ADD(first_play_date, INTERVAL access_duration DAY) as calculated_expiry"])
            .filter(col("user_id").eq(user_id)).filter(col("movie_id").eq(content_id))
            .filter(col("type").is_in(&types)).order_by(col("id").desc()).lock_for_update().get().await?;
        for purchase in purchases {
            if !rental_window_available(&purchase, &now) || !has_verified_ppv_payment(user_id, purchase.id).await? {
                continue;
            }
            if purchase.first_play_date.is_none() {
                db::table("pay_per_views").filter(col("id").eq(purchase.id)).filter(col("user_id").eq(user_id))
                    .filter(col("first_play_date").is_null())
                    .update(db::values! { first_play_date: now.clone(), view_expiry_date: Option::<String>::None, updated_at: now.clone() }).await?;
            }
            return Ok(true);
        }
        Ok(false)
    }).await
}

pub(super) async fn start_exact_window(user_id: i64, content_id: &str, content_type: &str) -> laravel::Result<bool> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    db::transaction(async |_| {
        let candidates: Vec<PpvWindow> = db::table("pay_per_views")
            .select([
                "id",
                "first_play_date",
                "view_expiry_date",
                "access_duration",
                "DATE_ADD(first_play_date, INTERVAL access_duration DAY) as calculated_expiry",
            ])
            .filter(col("user_id").eq(user_id))
            .filter(col("movie_id").eq(content_id))
            .filter(col("type").eq(content_type))
            .order_by(col("id").desc())
            .lock_for_update()
            .get()
            .await?;

        for candidate in candidates {
            if !rental_window_available(&candidate, &now) {
                continue;
            }
            if !has_verified_ppv_payment(user_id, candidate.id).await? {
                continue;
            }

            if candidate.first_play_date.is_none() {
                db::table("pay_per_views")
                    .filter(col("id").eq(candidate.id))
                    .filter(col("user_id").eq(user_id))
                    .filter(col("first_play_date").is_null())
                    .update(db::values! {
                        first_play_date: now.clone(),
                        view_expiry_date: Option::<String>::None,
                        updated_at: now.clone(),
                    })
                    .await?;
            }
            return Ok(true);
        }
        Ok(false)
    })
    .await
}

pub(super) fn rental_window_available(window: &PpvWindow, now: &str) -> bool {
    match window.first_play_date.as_deref() {
        None => window.view_expiry_date.as_deref().is_none_or(|expiry| expiry > now),
        Some(_) if window.access_duration.is_some_and(|duration| duration > 0) => {
            window.calculated_expiry.as_deref().is_some_and(|expiry| expiry > now)
        }
        Some(_) if window.access_duration.is_none() => {
            window.view_expiry_date.as_deref().is_none_or(|expiry| expiry > now)
        }
        Some(_) => false,
    }
}

pub(super) async fn has_verified_ppv_payment(user_id: i64, ppv_id: i64) -> laravel::Result<bool> {
    let transactions: Vec<PpvTransaction> = db::table("payperviewstransactions")
        .select(["amount", "payment_type", "transaction_id"])
        .filter(col("user_id").eq(user_id))
        .filter(col("pay_per_view_id").eq(ppv_id))
        .get()
        .await?;

    for transaction in transactions {
        if transaction.payment_type == "free" && transaction.amount == 0.0 {
            return Ok(true);
        }
        let Some(reference) = transaction.transaction_id.as_deref() else {
            continue;
        };
        let payments: Vec<VerifiedPpvPayment> = db::table("verified_payments")
            .select(["fulfilled_at", "gateway_metadata"])
            .filter(col("gateway").eq(transaction.payment_type.as_str()))
            .filter(col("provider_reference").eq(reference))
            .filter(col("user_id").eq(user_id))
            .filter(col("purchase_type").eq("pay_per_view"))
            .filter(col("fulfillment_type").eq("pay_per_view"))
            .filter(col("fulfillment_id").eq(ppv_id))
            .filter(col("fulfilled_at").is_not_null())
            .get()
            .await?;
        if payments.into_iter().any(valid_verified_ppv_payment) {
            return Ok(true);
        }
    }
    Ok(false)
}

/// Match PHP's `availableForPlayback` scope for purchase-status endpoints.
/// Payment verification remains part of the separate playback authorization
/// path and PPV viewing-window activation.
pub(super) async fn has_available_ppv_rental(
    user_id: i64,
    content_id: &str,
    content_type: &str,
) -> laravel::Result<bool> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let candidates: Vec<PpvWindow> = db::table("pay_per_views")
        .select([
            "id",
            "first_play_date",
            "view_expiry_date",
            "access_duration",
            "DATE_ADD(first_play_date, INTERVAL access_duration DAY) as calculated_expiry",
        ])
        .filter(col("user_id").eq(user_id))
        .filter(col("movie_id").eq(content_id))
        .filter(col("type").eq(content_type))
        .order_by(col("id").desc())
        .get()
        .await?;
    for candidate in candidates {
        if rental_window_available(&candidate, &now) {
            return Ok(true);
        }
    }
    Ok(false)
}

fn valid_verified_ppv_payment(payment: VerifiedPpvPayment) -> bool {
    if payment.fulfilled_at.is_none() {
        return false;
    }
    let metadata: Value = payment
        .gateway_metadata
        .as_deref()
        .and_then(|value| serde_json::from_str(value).ok())
        .unwrap_or(Value::Null);
    metadata.get("entitlement_revoked_at").is_none_or(Value::is_null)
        && metadata
            .get("status")
            .and_then(Value::as_str)
            .is_none_or(|status| !matches!(status, "refunded" | "risk_rejected" | "risk_held"))
}

#[cfg(test)]
mod ppv_window_tests {
    use super::{PpvWindow, VerifiedPpvPayment, rental_window_available, valid_verified_ppv_payment};

    #[test]
    fn first_play_window_matches_legacy_access_duration_rules() {
        let not_started = PpvWindow {
            id: 1,
            first_play_date: None,
            view_expiry_date: Some("2026-12-20 00:00:00".into()),
            access_duration: Some(1),
            calculated_expiry: None,
        };
        assert!(rental_window_available(&not_started, "2026-12-14 00:00:00"));
        assert!(!rental_window_available(&not_started, "2026-12-20 00:00:00"));

        let active = PpvWindow {
            id: 2,
            first_play_date: Some("2026-12-13 00:00:00".into()),
            view_expiry_date: None,
            access_duration: Some(2),
            calculated_expiry: Some("2026-12-15 00:00:00".into()),
        };
        assert!(rental_window_available(&active, "2026-12-14 00:00:00"));
        assert!(!rental_window_available(&active, "2026-12-15 00:00:00"));
    }

    #[test]
    fn verified_purchase_rejects_revoked_refunded_and_risk_rejected_entitlements() {
        let valid = |metadata: Option<&str>| {
            valid_verified_ppv_payment(VerifiedPpvPayment {
                fulfilled_at: Some("2026-12-14 00:00:00".into()),
                gateway_metadata: metadata.map(str::to_owned),
            })
        };
        assert!(valid(None));
        assert!(!valid(Some(r#"{"entitlement_revoked_at":"2026-12-14"}"#)));
        assert!(!valid(Some(r#"{"status":"refunded"}"#)));
        assert!(!valid(Some(r#"{"status":"risk_rejected"}"#)));
    }
}
