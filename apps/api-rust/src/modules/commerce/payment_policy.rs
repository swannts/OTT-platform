use serde_json::Value;

#[derive(Debug, PartialEq, Eq)]
pub(super) enum PaymentState {
    Revoked,
    Rejected,
    Held,
    Fulfilled,
    Failed,
    Pending,
    Other,
}

// Revocations and risk decisions take precedence over a historical receipt.
// Unrecognized provider states still require provider evidence before fulfillment.
pub(super) fn payment_state(metadata: &serde_json::Map<String, Value>, has_receipt: bool) -> PaymentState {
    let status = metadata.get("status").and_then(Value::as_str);
    match status {
        _ if status == Some("refunded") || metadata.get("entitlement_revoked_at").is_some_and(|v| !v.is_null()) => {
            PaymentState::Revoked
        }
        Some("risk_rejected") => PaymentState::Rejected,
        Some("risk_held") => PaymentState::Held,
        _ if has_receipt => PaymentState::Fulfilled,
        Some("fulfilled") => PaymentState::Fulfilled,
        Some("failed" | "cancelled") => PaymentState::Failed,
        None | Some("pending") => PaymentState::Pending,
        _ => PaymentState::Other,
    }
}

/// Bind two-decimal SSLCOMMERZ amounts to SQL without an intermediate float.
pub(super) fn decimal_amount(minor: i64) -> String {
    let sign = if minor < 0 { "-" } else { "" };
    let magnitude = minor.unsigned_abs();
    format!("{sign}{}.{:02}", magnitude / 100, magnitude % 100)
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn revocation_overrides_fulfillment() {
        let row = json!({"status":"fulfilled", "entitlement_revoked_at":"2026-01-01"});
        assert_eq!(payment_state(row.as_object().unwrap(), true), PaymentState::Revoked);
    }

    #[test]
    fn decisions_override_replays() {
        for (status, expected) in [
            ("risk_held", PaymentState::Held),
            ("risk_rejected", PaymentState::Rejected),
            ("refunded", PaymentState::Revoked),
            ("fulfilled", PaymentState::Fulfilled),
        ] {
            assert_eq!(
                payment_state(json!({"status":status}).as_object().unwrap(), true),
                expected
            );
        }
        assert_eq!(
            payment_state(json!({"status":"future"}).as_object().unwrap(), false),
            PaymentState::Other
        );
    }

    #[test]
    fn decimal_bindings_preserve_minor_units() {
        assert_eq!(decimal_amount(1), "0.01");
        assert_eq!(decimal_amount(50000), "500.00");
        assert_eq!(decimal_amount(i64::MAX), "92233720368547758.07");
        assert_eq!(decimal_amount(-1), "-0.01");
    }
}
