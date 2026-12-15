use serde_json::{Value, json};

pub(super) fn verified_purchase(kind: &str, fulfillment: Value) -> Value {
    let (message, key) = if kind == "subscription" {
        ("Subscription activated successfully.", "subscription")
    } else {
        ("Pay-per-view rental unlocked successfully.", "ppv")
    };
    json!({"status":true, "message":message, "data":{(key):fulfillment}})
}

/// Match the extra field appended by PHP's SubscriptionResource.
pub(super) fn add_subscription_resource_fields(subscription: &mut Value) {
    let Some(fields) = subscription.as_object_mut() else {
        return;
    };
    let amount = fields.get("amount").and_then(number_as_f64).unwrap_or(0.0);
    let discount_percentage = fields
        .get("discount_percentage")
        .and_then(number_as_f64)
        .unwrap_or(0.0);
    fields.insert("discount_amount".into(), json!((amount / 100.0) * discount_percentage));
}

fn number_as_f64(value: &Value) -> Option<f64> {
    value.as_f64().or_else(|| value.as_str()?.parse::<f64>().ok())
}


#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn preserves_purchase_response_keys() {
        for (kind, key) in [("subscription", "subscription"), ("pay_per_view", "ppv")] {
            let body = verified_purchase(kind, json!({"id":42}));
            assert_eq!(body["data"][key]["id"], 42);
            assert_eq!(body["status"], true);
        }
    }
}
