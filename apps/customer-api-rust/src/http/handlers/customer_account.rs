use laravel::db::{self, col};
use laravel::http::StatusCode;
use laravel::prelude::*;
use serde::Serialize;
use serde_json::json;

use crate::http::assets::public_asset_url;
use crate::http::handlers::customer_auth::resolve_customer_viewer;

#[derive(db::FromRow)]
struct AccountFlags {
    is_parental_lock_enable: Option<i64>,
    is_subscribe: Option<i64>,
    mobile: Option<String>,
}

#[derive(db::FromRow)]
struct ProfileDetailsRecord {
    id: i64,
    first_name: Option<String>,
    last_name: Option<String>,
    email: Option<String>,
    mobile: Option<String>,
    gender: Option<String>,
    date_of_birth: Option<String>,
    login_type: Option<String>,
    email_verified_at: Option<String>,
    user_type: Option<String>,
    is_subscribe: Option<i64>,
    is_parental_lock_enable: Option<i64>,
    file_url: Option<String>,
    country_code: Option<String>,
    address: Option<String>,
}

#[derive(db::FromRow)]
struct WatchingProfileRecord {
    id: i64,
    user_id: i64,
    name: String,
    avatar: Option<String>,
    is_child_profile: Option<i64>,
}

#[derive(db::FromRow)]
struct DeviceRecord {
    id: i64,
    user_id: Option<i64>,
    sanctum_token_id: Option<i64>,
    device_id: Option<String>,
    device_name: Option<String>,
    active_profile: Option<String>,
    platform: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

#[derive(db::FromRow)]
struct SubscriptionRecord {
    id: i64,
    plan_id: Option<i64>,
    user_id: Option<i64>,
    start_date: Option<String>,
    end_date: Option<String>,
    status: Option<String>,
    amount: Option<f64>,
    discount_percentage: Option<f64>,
    tax_amount: Option<f64>,
    total_amount: Option<f64>,
    name: Option<String>,
    identifier: Option<String>,
    r#type: Option<String>,
    duration: Option<i64>,
    level: Option<i64>,
    plan_type: Option<String>,
    payment_id: Option<i64>,
    device_id: Option<String>,
    coupon_discount: Option<f64>,
    is_trial: Option<i64>,
    is_manual: Option<i64>,
    cancel_at_period_end: Option<i64>,
    cancelled_at: Option<String>,
    cancellation_reason: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

#[derive(Serialize)]
struct DeviceItem {
    id: i64,
    user_id: Option<i64>,
    device_id: Option<String>,
    device_name: Option<String>,
    active_profile: Option<String>,
    platform: Option<String>,
    created_at: Option<String>,
    updated_at: Option<String>,
}

impl From<DeviceRecord> for DeviceItem {
    fn from(device: DeviceRecord) -> Self {
        Self {
            id: device.id,
            user_id: device.user_id,
            device_id: device.device_id,
            device_name: device.device_name,
            active_profile: device.active_profile,
            platform: device.platform,
            created_at: device.created_at,
            updated_at: device.updated_at,
        }
    }
}

/// Return account settings and device sessions for the authenticated customer.
pub async fn show(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let account: Option<AccountFlags> = db::table("users")
        .select(["is_parental_lock_enable", "is_subscribe", "mobile"])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(account) = account else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let devices: Vec<DeviceRecord> = db::table("devices")
        .select([
            "id",
            "user_id",
            "sanctum_token_id",
            "device_id",
            "device_name",
            "active_profile",
            "platform",
            "created_at",
            "updated_at",
        ])
        .filter(col("user_id").eq(viewer.user_id))
        .order_by(col("id").asc())
        .get()
        .await?;
    let mut current_device = None;
    let mut other_devices = Vec::new();
    for device in devices {
        if device.sanctum_token_id == Some(viewer.sanctum_token_id) {
            current_device = Some(DeviceItem::from(device));
        } else {
            other_devices.push(DeviceItem::from(device));
        }
    }

    let plan_details = if account.is_subscribe.unwrap_or(0) == 1 {
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let subscription: Option<SubscriptionRecord> = db::table("subscriptions")
            .select([
                "id",
                "plan_id",
                "user_id",
                "start_date",
                "end_date",
                "status",
                "amount",
                "discount_percentage",
                "tax_amount",
                "total_amount",
                "name",
                "identifier",
                "type",
                "duration",
                "level",
                "plan_type",
                "payment_id",
                "device_id",
                "coupon_discount",
                "is_trial",
                "is_manual",
                "cancel_at_period_end",
                "cancelled_at",
                "cancellation_reason",
                "created_at",
                "updated_at",
            ])
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("status").eq("active"))
            .filter(col("end_date").is_null() | col("end_date").ge(now))
            .order_by(col("id").desc())
            .first()
            .await?;
        subscription.map(subscription_item)
    } else {
        None
    };

    Ok(Json(json!({
        "status": true,
        "data": {
            "is_parental_lock_enable": account.is_parental_lock_enable,
            "plan_details": plan_details,
            "register_mobile_number": account.mobile,
            "your_device": current_device,
            "other_device": other_devices,
        },
        "message": "Account settings loaded.",
    }))
    .into_response())
}

/// Return the authenticated customer's account details and viewing profiles.
pub async fn profile_details(request: Request) -> laravel::Result<Response> {
    let Some(viewer) = resolve_customer_viewer(&request).await? else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };
    let user: Option<ProfileDetailsRecord> = db::table("users")
        .select([
            "id",
            "first_name",
            "last_name",
            "email",
            "mobile",
            "gender",
            "date_of_birth",
            "login_type",
            "email_verified_at",
            "user_type",
            "is_subscribe",
            "is_parental_lock_enable",
            "file_url",
            "country_code",
            "address",
        ])
        .filter(col("id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .first()
        .await?;
    let Some(user) = user else {
        return Ok(error_response(StatusCode::UNAUTHORIZED, "Unauthenticated."));
    };

    let profiles: Vec<WatchingProfileRecord> = db::table("user_multi_profiles")
        .select(["id", "user_id", "name", "avatar", "is_child_profile"])
        .filter(col("user_id").eq(viewer.user_id))
        .filter(col("deleted_at").is_null())
        .order_by(col("id").asc())
        .get()
        .await?;
    let watching_profiles: Vec<serde_json::Value> = profiles
        .into_iter()
        .map(|profile| {
            let is_child = profile.is_child_profile.unwrap_or(0);
            json!({
                "id": profile.id,
                "user_id": profile.user_id,
                "name": profile.name,
                "avatar": profile.avatar,
                "is_active": i64::from(viewer.active_profile_id == Some(profile.id)),
                "is_child_profile": is_child,
                "is_protected_profile": i64::from(is_child == 0 && user.is_parental_lock_enable.unwrap_or(0) != 0),
            })
        })
        .collect();

    let plan_details = if user.is_subscribe.unwrap_or(0) == 1 {
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let subscription: Option<SubscriptionRecord> = db::table("subscriptions")
            .select([
                "id",
                "plan_id",
                "user_id",
                "start_date",
                "end_date",
                "status",
                "amount",
                "discount_percentage",
                "tax_amount",
                "total_amount",
                "name",
                "identifier",
                "type",
                "duration",
                "level",
                "plan_type",
                "payment_id",
                "device_id",
                "coupon_discount",
                "is_trial",
                "is_manual",
                "cancel_at_period_end",
                "cancelled_at",
                "cancellation_reason",
                "created_at",
                "updated_at",
            ])
            .filter(col("user_id").eq(viewer.user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .filter(col("end_date").is_null() | col("end_date").ge(now))
            .order_by(col("id").desc())
            .first()
            .await?;
        subscription.map(|row| {
            let mut details = subscription_item(row);
            if let Some(fields) = details.as_object_mut() {
                for field in ["payment_id", "device_id", "created_at", "updated_at"] {
                    fields.remove(field);
                }
            }
            details
        })
    } else {
        None
    };

    let first_name = user.first_name.unwrap_or_default();
    let last_name = user.last_name.unwrap_or_default();
    let data = json!({
        "id": user.id,
        "first_name": first_name,
        "last_name": last_name,
        "full_name": format!("{first_name} {last_name}"),
        "email": user.email,
        "mobile": user.mobile,
        "gender": user.gender,
        "date_of_birth": user.date_of_birth.map(|value| date_part(&value)),
        "login_type": user.login_type,
        "email_verified_at": user.email_verified_at,
        "user_type": user.user_type.unwrap_or_else(|| "user".to_owned()),
        "is_subscribe": user.is_subscribe.unwrap_or(0),
        "is_parental_lock_enable": user.is_parental_lock_enable.unwrap_or(0),
        "profile_image": public_asset_url(user.file_url, "users", "image"),
        "country_code": user.country_code,
        "address": user.address,
        "plan_details": plan_details,
        "watching_profiles": watching_profiles,
    });
    Ok(Json(json!({ "status": true, "data": data, "message": "User details loaded." })).into_response())
}

fn subscription_item(subscription: SubscriptionRecord) -> serde_json::Value {
    json!({
        "id": subscription.id,
        "plan_id": subscription.plan_id,
        "user_id": subscription.user_id,
        "start_date": subscription.start_date.map(|value| date_part(&value)),
        "end_date": subscription.end_date.map(|value| date_part(&value)),
        "status": subscription.status,
        "amount": subscription.amount,
        "discount_percentage": subscription.discount_percentage,
        "discount_amount": subscription.amount.zip(subscription.discount_percentage).map(|(amount, percent)| amount * percent / 100.0),
        "tax_amount": subscription.tax_amount,
        "total_amount": subscription.total_amount,
        "name": subscription.name,
        "identifier": subscription.identifier,
        "type": subscription.r#type,
        "duration": subscription.duration,
        "level": subscription.level,
        "plan_type": subscription.plan_type,
        "payment_id": subscription.payment_id,
        "device_id": subscription.device_id,
        "coupon_discount": subscription.coupon_discount,
        "is_trial": subscription.is_trial,
        "is_manual": subscription.is_manual,
        "cancel_at_period_end": subscription.cancel_at_period_end,
        "cancelled_at": subscription.cancelled_at,
        "cancellation_reason": subscription.cancellation_reason,
        "created_at": subscription.created_at,
        "updated_at": subscription.updated_at,
    })
}

fn date_part(value: &str) -> String {
    value
        .get(..10)
        .filter(|date| date.chars().nth(4) == Some('-'))
        .unwrap_or(value)
        .to_owned()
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
    use super::{SubscriptionRecord, date_part, subscription_item};

    fn subscription() -> SubscriptionRecord {
        SubscriptionRecord {
            id: 2,
            plan_id: Some(1),
            user_id: Some(7),
            start_date: Some("2026-01-02 03:04:05".into()),
            end_date: Some("2026-02-02".into()),
            status: Some("active".into()),
            amount: Some(120.0),
            discount_percentage: Some(25.0),
            tax_amount: Some(5.0),
            total_amount: Some(95.0),
            name: Some("Monthly".into()),
            identifier: Some("monthly".into()),
            r#type: Some("subscription".into()),
            duration: Some(1),
            level: Some(2),
            plan_type: Some("[]".into()),
            payment_id: Some(4),
            device_id: None,
            coupon_discount: Some(0.0),
            is_trial: Some(0),
            is_manual: Some(0),
            cancel_at_period_end: Some(0),
            cancelled_at: None,
            cancellation_reason: None,
            created_at: None,
            updated_at: None,
        }
    }

    #[test]
    fn account_subscription_keeps_mobile_fields_and_formats_dates() {
        let item = subscription_item(subscription());
        assert_eq!(item["start_date"], "2026-01-02");
        assert_eq!(item["discount_amount"], 30.0);
        assert_eq!(item["plan_type"], "[]");
        assert_eq!(date_part("invalid"), "invalid");
    }
}
