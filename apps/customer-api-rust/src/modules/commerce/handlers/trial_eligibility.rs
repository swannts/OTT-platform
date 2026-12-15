pub(crate) use crate::modules::commerce::geography::trusted_country;
use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::modules::authentication::resolve_authenticated_customer;

#[laravel::query]
pub struct TrialEligibilityQuery {
    plan_id: Option<String>,
    country_code: Option<String>,
}

#[derive(db::FromRow)]
struct PlanRecord {
    id: i64,
    status: i64,
    trial_days: Option<i64>,
    price: Option<f64>,
}

#[derive(db::FromRow)]
struct TrialPolicy {
    id: i64,
    plan_id: Option<i64>,
    trial_days: i64,
    eligibility_rule: Option<String>,
    requires_payment_method: Option<i64>,
    allowed_country_codes: Option<String>,
    max_redemptions: Option<i64>,
    per_user_limit: Option<i64>,
}

/// Return the authenticated customer's eligibility for a plan's trial offer.
pub async fn show(Query(query): Query<TrialEligibilityQuery>, request: Request) -> laravel::Result<Response> {
    let Some(user_id) = resolve_authenticated_customer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let Some(raw_plan_id) = query.plan_id.as_deref().filter(|value| !value.trim().is_empty()) else {
        return Ok(validation_error("plan_id", "The plan id field is required."));
    };
    let plan = find_plan(raw_plan_id).await?;
    let Some(plan) = plan.filter(|plan| plan.status == 1) else {
        return Ok(api_error(
            StatusCode::NOT_FOUND,
            "Selected plan is invalid or inactive.",
        ));
    };

    let country_code = if let Some(country) = query
        .country_code
        .as_deref()
        .filter(|country| !country.trim().is_empty())
    {
        if country.chars().count() > 8 {
            return Ok(validation_error(
                "country_code",
                "The country code may not be greater than 8 characters.",
            ));
        }
        Some(country.trim().to_ascii_uppercase())
    } else {
        trusted_country(&request).await?
    };

    let policy = load_policy(plan.id).await?;

    let result = evaluate_trial(&plan, policy, user_id, country_code.as_deref()).await?;
    Ok(Json(json!({
        "status": true,
        "message": "Trial eligibility evaluated.",
        "data": result,
    }))
    .into_response())
}

pub(crate) async fn evaluate_for_checkout(
    plan_id: i64,
    plan_price: f64,
    trial_days: i64,
    user_id: i64,
    request: &Request,
) -> laravel::Result<Value> {
    let plan = PlanRecord {
        id: plan_id,
        status: 1,
        trial_days: Some(trial_days),
        price: Some(plan_price),
    };
    let country_code = trusted_country(request).await?;
    let policy = load_policy(plan_id).await?;
    evaluate_trial(&plan, policy, user_id, country_code.as_deref()).await
}

async fn load_policy(plan_id: i64) -> laravel::Result<Option<TrialPolicy>> {
    let plan_policy = db::table("trial_policies")
        .select([
            "id",
            "plan_id",
            "trial_days",
            "eligibility_rule",
            "requires_payment_method",
            "allowed_country_codes",
            "max_redemptions",
            "per_user_limit",
        ])
        .filter(col("is_active").eq(1))
        .filter(col("plan_id").eq(plan_id))
        .order_by(col("id").desc())
        .first::<TrialPolicy>()
        .await?;
    if plan_policy.is_some() {
        Ok(plan_policy)
    } else {
        Ok(db::table("trial_policies")
            .select([
                "id",
                "plan_id",
                "trial_days",
                "eligibility_rule",
                "requires_payment_method",
                "allowed_country_codes",
                "max_redemptions",
                "per_user_limit",
            ])
            .filter(col("is_active").eq(1))
            .filter(col("plan_id").is_null())
            .order_by(col("id").desc())
            .first::<TrialPolicy>()
            .await?)
    }
}

async fn find_plan(identifier: &str) -> laravel::Result<Option<PlanRecord>> {
    let identifier = identifier.trim();
    if let Ok(id) = identifier.parse::<i64>() {
        if id > 0 {
            return db::table("plan")
                .select(["id", "status", "trial_days", "price"])
                .filter(col("id").eq(id))
                .filter(col("deleted_at").is_null())
                .first()
                .await;
        }
        return Ok(None);
    }
    if uuid::Uuid::parse_str(identifier).is_err() {
        return Ok(None);
    }
    db::table("plan")
        .select(["id", "status", "trial_days", "price"])
        .filter(col("public_id").eq(identifier))
        .filter(col("deleted_at").is_null())
        .first()
        .await
}

async fn evaluate_trial(
    plan: &PlanRecord,
    policy: Option<TrialPolicy>,
    user_id: i64,
    country_code: Option<&str>,
) -> laravel::Result<Value> {
    let trial_days = policy
        .as_ref()
        .map_or(plan.trial_days.unwrap_or(0), |policy| policy.trial_days);
    let requires_method = policy
        .as_ref()
        .is_some_and(|policy| policy.requires_payment_method.unwrap_or(0) != 0);
    let policy_id = policy.as_ref().map(|policy| policy.id);
    if trial_days <= 0 {
        return Ok(eligibility(
            false,
            0,
            requires_method,
            Some("This plan does not include a free trial."),
            policy_id,
            plan,
        ));
    }

    if let Some(policy) = policy.as_ref()
        && let Some(allowed_json) = policy
            .allowed_country_codes
            .as_deref()
            .filter(|value| !value.trim().is_empty())
    {
        let allowed = serde_json::from_str::<Vec<Value>>(allowed_json).unwrap_or_default();
        if allowed.is_empty() {
            return Ok(eligibility(
                false,
                trial_days,
                requires_method,
                Some("This trial offer has no valid eligible territories."),
                policy_id,
                plan,
            ));
        }
        let normalized = country_code.unwrap_or_default().trim().to_ascii_uppercase();
        let matches = allowed.iter().any(|value| {
            value
                .as_str()
                .is_some_and(|code| code.trim().eq_ignore_ascii_case(&normalized))
        });
        if normalized.is_empty() || !matches {
            return Ok(eligibility(
                false,
                trial_days,
                requires_method,
                Some("This trial offer is not available in your region."),
                policy_id,
                plan,
            ));
        }
    }

    let user_trial_count = if let Some(policy) = policy.as_ref() {
        let redeemed = db::table("trial_redemptions")
            .filter(col("policy_id").eq(policy.id))
            .filter(col("user_id").eq(user_id))
            .count()
            .await?;
        redeemed + legacy_trial_count(policy.plan_id, Some(user_id)).await?
    } else {
        db::table("subscriptions")
            .filter(col("user_id").eq(user_id))
            .filter(col("is_trial").eq(1))
            .count()
            .await?
    };
    let per_user_limit = policy
        .as_ref()
        .and_then(|policy| policy.per_user_limit)
        .unwrap_or(1)
        .max(1) as u64;
    if user_trial_count >= per_user_limit {
        return Ok(eligibility(
            false,
            trial_days,
            requires_method,
            Some("You have reached the maximum number of trial redemptions for this account."),
            policy_id,
            plan,
        ));
    }

    if let Some(policy) = policy.as_ref()
        && let Some(limit) = policy.max_redemptions.filter(|limit| *limit > 0)
    {
        let redeemed = db::table("trial_redemptions")
            .filter(col("policy_id").eq(policy.id))
            .count()
            .await?;
        if redeemed + legacy_trial_count(policy.plan_id, None).await? >= limit as u64 {
            return Ok(eligibility(
                false,
                trial_days,
                requires_method,
                Some("This trial offer has reached its maximum redemption limit."),
                policy_id,
                plan,
            ));
        }
    }

    let rule = policy
        .as_ref()
        .and_then(|policy| policy.eligibility_rule.as_deref())
        .unwrap_or("new_subscribers");
    if let Some(reason) = check_rule(rule, plan.id, user_id).await? {
        return Ok(eligibility(
            false,
            trial_days,
            requires_method,
            Some(reason),
            policy_id,
            plan,
        ));
    }

    let reason = requires_method.then_some(
        "Payment-method-required trials are disabled for Bangladesh checkout. Please proceed with normal SSLCOMMERZ checkout or use a no-card trial offer.",
    );
    Ok(json!({
        "eligible": true,
        "trial_days": trial_days,
        "requires_payment_method": requires_method,
        "reason": reason,
        "policy_id": policy_id,
        "can_purchase_paid": plan.price.unwrap_or(0.0) > 0.0,
    }))
}

async fn legacy_trial_count(plan_id: Option<i64>, user_id: Option<i64>) -> laravel::Result<u64> {
    let mut query = db::table("subscriptions as s")
        .left_join("trial_redemptions as r", col("r.subscription_id").eq(col("s.id")))
        .filter(col("s.is_trial").eq(1))
        .filter(col("r.id").is_null());
    if let Some(plan_id) = plan_id {
        query = query.filter(col("s.plan_id").eq(plan_id));
    }
    if let Some(user_id) = user_id {
        query = query.filter(col("s.user_id").eq(user_id));
    }
    query.count().await
}

async fn check_rule(rule: &str, plan_id: i64, user_id: i64) -> laravel::Result<Option<&'static str>> {
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    match rule {
        "new_subscribers" => {
            let has_subscription = db::table("subscriptions")
                .filter(col("user_id").eq(user_id))
                .count()
                .await?
                > 0;
            Ok(has_subscription.then_some("This free trial is available only to accounts with no prior subscription."))
        }
        "winback" => {
            let has_active = db::table("subscriptions")
                .filter(col("user_id").eq(user_id))
                .filter(col("status").eq("active"))
                .filter(col("deleted_at").is_null())
                .filter(col("end_date").is_null() | col("end_date").ge(now.clone()))
                .count()
                .await?
                > 0;
            let has_prior_ended = db::table("subscriptions")
                .filter(col("user_id").eq(user_id))
                .filter(col("status").is_in(["inactive", "cancelled", "expired"]) | col("end_date").lt(now))
                .count()
                .await?
                > 0;
            Ok((has_active || !has_prior_ended).then_some(
                "This winback trial requires a prior expired or cancelled subscription and no active subscription.",
            ))
        }
        "all_users" => {
            let active = db::table("subscriptions")
                .filter(col("user_id").eq(user_id))
                .filter(col("status").eq("active"))
                .filter(col("deleted_at").is_null())
                .filter(col("end_date").is_null() | col("end_date").ge(now))
                .filter(col("plan_id").eq(plan_id) | col("is_trial").eq(1))
                .count()
                .await?
                > 0;
            Ok(active.then_some("You already have an active trial or subscription for this plan."))
        }
        _ => Ok(Some("Trial eligibility rule is not supported.")),
    }
}

fn eligibility(
    eligible: bool,
    trial_days: i64,
    requires_payment_method: bool,
    reason: Option<&str>,
    policy_id: Option<i64>,
    plan: &PlanRecord,
) -> Value {
    json!({
        "eligible": eligible,
        "trial_days": trial_days,
        "requires_payment_method": requires_payment_method,
        "reason": reason,
        "policy_id": policy_id,
        "can_purchase_paid": plan.price.unwrap_or(0.0) > 0.0,
    })
}

fn validation_error(field: &str, message: &str) -> Response {
    (
        StatusCode::UNPROCESSABLE_ENTITY,
        Json(json!({ "status": false, "message": message, "errors": { field: [message] }, "code": 422 })),
    )
        .into_response()
}

fn api_error(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "status": false, "message": message }))).into_response()
}

fn error_response(status: StatusCode, message: &str) -> Response {
    (
        status,
        Json(json!({ "status": false, "message": message, "code": status.as_u16() })),
    )
        .into_response()
}
