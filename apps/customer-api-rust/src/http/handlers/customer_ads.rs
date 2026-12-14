use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;
use serde_json::json;
use sha2::{Digest, Sha256};
use uuid::Uuid;

use crate::http::handlers::customer_auth::resolve_authenticated_customer;

#[derive(db::FromRow)]
struct CampaignRecord {
    id: String,
    name: String,
    format: String,
    frequency_cap_per_day: i64,
    consent_required: bool,
    daily_budget_minor: Option<i64>,
    cpm_minor: Option<i64>,
}

#[derive(db::FromRow)]
struct DeliveryTokenRecord {
    user_id: Option<i64>,
    ip_hash: Option<String>,
}

#[derive(db::FromRow)]
struct CampaignState {
    status: String,
    consent_required: bool,
    frequency_cap_per_day: i64,
}

#[derive(Serialize)]
struct AdDelivery {
    delivery_id: String,
    id: String,
    name: String,
    format: String,
    consent_required: bool,
}

#[laravel::input]
#[derive(Default)]
struct AdEventInput {
    delivery_id: Option<String>,
    campaign_id: Option<String>,
    event_type: Option<String>,
    consent_verified: Option<bool>,
}

/// Return eligible display campaigns with short-lived viewer-bound event tokens.
pub async fn display(request: Request) -> laravel::Result<Json<serde_json::Value>> {
    let user_id = resolve_authenticated_customer(&request).await?;
    let ip_hash = hash_ip(&request.ip().to_string());
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let today_start = laravel::now().format("%Y-%m-%d 00:00:00").to_string();

    let consent_granted = if let Some(user_id) = user_id {
        db::table("marketing_consents")
            .filter(col("user_id").eq(user_id))
            .filter(col("channel").eq("advertising"))
            .filter(col("consented").eq(true))
            .count()
            .await?
            > 0
    } else {
        false
    };

    let campaigns: Vec<CampaignRecord> = db::table("ad_display_campaigns")
        .select([
            "id",
            "name",
            "format",
            "frequency_cap_per_day",
            "consent_required",
            "daily_budget_minor",
            "cpm_minor",
        ])
        .filter(col("status").eq("active"))
        .when(!consent_granted, |query| {
            query.filter(col("consent_required").eq(false))
        })
        .order_by(col("approved_at").desc())
        .limit(20)
        .get()
        .await?;

    let mut deliveries = Vec::new();
    for campaign in campaigns {
        if campaign.daily_budget_minor.unwrap_or(0) > 0 && campaign.cpm_minor.unwrap_or(0) > 0 {
            let impressions: u64 = db::table("ad_delivery_events")
                .filter(col("campaign_id").eq(campaign.id.clone()))
                .filter(col("event_type").eq("impression"))
                .filter(col("occurred_at").ge(today_start.clone()))
                .count()
                .await?;
            let spend = (impressions as i64 * campaign.cpm_minor.unwrap_or(0)) / 1000;
            if spend >= campaign.daily_budget_minor.unwrap_or(0) {
                continue;
            }
        }

        if campaign.frequency_cap_per_day > 0 {
            let mut count_query = db::table("ad_delivery_events as e")
                .left_join("ad_delivery_tokens as t", col("t.id").eq(col("e.delivery_id")))
                .filter(col("e.campaign_id").eq(campaign.id.clone()))
                .filter(col("e.event_type").eq("impression"))
                .filter(col("e.occurred_at").ge(today_start.clone()));
            if let Some(user_id) = user_id {
                count_query = count_query.filter(col("e.user_id").eq(user_id));
            } else {
                count_query = count_query
                    .filter(col("e.user_id").is_null())
                    .filter(col("t.ip_hash").eq(ip_hash.clone()));
            }
            if count_query.count().await? >= campaign.frequency_cap_per_day as u64 {
                continue;
            }
        }

        let delivery_id = Uuid::new_v4().to_string();
        db::table("ad_delivery_tokens")
            .insert(db::values! {
                id: delivery_id.as_str(),
                campaign_id: campaign.id.as_str(),
                user_id: user_id,
                ip_hash: ip_hash.as_str(),
                issued_at: now.as_str(),
                expires_at: (laravel::now() + std::time::Duration::from_secs(30 * 60)).format("%Y-%m-%d %H:%M:%S").to_string(),
                created_at: now.as_str(),
                updated_at: now.as_str(),
            })
            .await?;

        deliveries.push(AdDelivery {
            delivery_id,
            id: campaign.id,
            name: campaign.name,
            format: campaign.format,
            consent_required: campaign.consent_required,
        });
    }

    Ok(Json(json!({ "data": deliveries })))
}

/// Record a deduplicated display-ad event only for a valid, viewer-bound delivery.
pub async fn event(request: Request) -> laravel::Result<Response> {
    let input: AdEventInput = request.parse()?;
    let (Some(delivery_id), Some(campaign_id), Some(event_type), Some(_client_consent)) = (
        input.delivery_id.as_deref(),
        input.campaign_id.as_deref(),
        input.event_type.as_deref(),
        input.consent_verified,
    ) else {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The advertisement event fields are invalid.",
        ));
    };
    if !is_uuid(delivery_id) || !is_uuid(campaign_id) || !matches!(event_type, "impression" | "completion" | "click") {
        return Ok(error(
            StatusCode::UNPROCESSABLE_ENTITY,
            "The advertisement event fields are invalid.",
        ));
    }

    let user_id = resolve_authenticated_customer(&request).await?;
    let ip_hash = hash_ip(&request.ip().to_string());
    let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
    let token: Option<DeliveryTokenRecord> = db::table("ad_delivery_tokens")
        .select(["user_id", "ip_hash"])
        .filter(col("id").eq(delivery_id))
        .filter(col("campaign_id").eq(campaign_id))
        .filter(col("expires_at").gt(now.clone()))
        .first()
        .await?;
    let Some(token) = token else {
        return Ok(error(
            StatusCode::FORBIDDEN,
            "Invalid or expired advertisement delivery token.",
        ));
    };
    if (token.user_id.is_some() && token.user_id != user_id)
        || (token.user_id.is_none() && token.ip_hash.as_deref() != Some(ip_hash.as_str()))
    {
        return Ok(error(StatusCode::FORBIDDEN, "Delivery token viewer binding mismatch."));
    }

    let campaign: Option<CampaignState> = db::table("ad_display_campaigns")
        .select(["status", "consent_required", "frequency_cap_per_day"])
        .filter(col("id").eq(campaign_id))
        .first()
        .await?;
    let Some(campaign) = campaign.filter(|campaign| campaign.status == "active") else {
        return Ok(error(StatusCode::CONFLICT, "Campaign is not active."));
    };

    let consent_granted = if let Some(user_id) = user_id {
        db::table("marketing_consents")
            .filter(col("user_id").eq(user_id))
            .filter(col("channel").eq("advertising"))
            .filter(col("consented").eq(true))
            .count()
            .await?
            > 0
    } else {
        false
    };
    if campaign.consent_required && !consent_granted {
        return Ok(error(
            StatusCode::FORBIDDEN,
            "Authoritative advertising consent record is required before recording ad events.",
        ));
    }

    if event_type == "impression" && campaign.frequency_cap_per_day > 0 {
        let today_start = laravel::now().format("%Y-%m-%d 00:00:00").to_string();
        let mut count_query = db::table("ad_delivery_events as e")
            .left_join("ad_delivery_tokens as t", col("t.id").eq(col("e.delivery_id")))
            .filter(col("e.campaign_id").eq(campaign_id))
            .filter(col("e.event_type").eq("impression"))
            .filter(col("e.occurred_at").ge(today_start));
        if let Some(user_id) = user_id {
            count_query = count_query.filter(col("e.user_id").eq(user_id));
        } else {
            count_query = count_query
                .filter(col("e.user_id").is_null())
                .filter(col("t.ip_hash").eq(ip_hash.clone()));
        }
        if count_query.count().await? >= campaign.frequency_cap_per_day as u64 {
            return Ok(error(
                StatusCode::TOO_MANY_REQUESTS,
                "Advertisement daily frequency cap reached.",
            ));
        }
    }

    let inserted = db::table("ad_delivery_events")
        .insert_or_ignore(db::values! {
            id: Uuid::new_v4().to_string(),
            campaign_id: campaign_id,
            delivery_id: delivery_id,
            event_type: event_type,
            user_id: user_id.or(token.user_id),
            consent_verified: consent_granted,
            occurred_at: now.as_str(),
            created_at: now.as_str(),
            updated_at: now.as_str(),
        })
        .await?;
    let status = if inserted > 0 {
        StatusCode::CREATED
    } else {
        StatusCode::OK
    };
    Ok((
        status,
        Json(json!({ "status": if inserted > 0 { "recorded" } else { "already_recorded" } })),
    )
        .into_response())
}

fn hash_ip(ip: &str) -> String {
    let digest = Sha256::digest(if ip.is_empty() { "unknown" } else { ip }.as_bytes());
    hex::encode(digest)
}

fn is_uuid(value: &str) -> bool {
    Uuid::parse_str(value).is_ok()
}

fn error(status: StatusCode, message: &str) -> Response {
    (status, Json(json!({ "message": message }))).into_response()
}
