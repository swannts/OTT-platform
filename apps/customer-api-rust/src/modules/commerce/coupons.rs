use laravel::db::{self, col};
use laravel::prelude::Dates;
use serde_json::Value;
use uuid::Uuid;
#[derive(db::FromRow)]
struct CouponReservation {
    id: i64,
    coupon_id: i64,
    user_id: i64,
    status: String,
    subscription_id: Option<i64>,
}

#[derive(db::FromRow)]
struct CouponDetails {
    code: String,
    discount: f64,
}

pub(super) async fn consume_coupon(
    token: Option<&str>,
    coupon_id: i64,
    user_id: i64,
    subscription_id: i64,
) -> laravel::Result<()> {
    let reservation: Option<CouponReservation> = if let Some(token) = token {
        let reservation: Option<CouponReservation> = db::table("subscription_coupon_reservations")
            .select(["id", "coupon_id", "user_id", "status", "subscription_id"])
            .filter(col("token").eq(token))
            .lock_for_update()
            .first()
            .await?;
        let Some(reservation) = reservation else {
            return Err(laravel::Error::msg("Coupon checkout reservation is missing."));
        };
        if reservation.user_id != user_id || (coupon_id > 0 && reservation.coupon_id != coupon_id) {
            return Err(laravel::Error::msg(
                "Coupon checkout reservation does not match this customer.",
            ));
        }
        if reservation.status == "redeemed" && reservation.subscription_id == Some(subscription_id) {
            return Ok(());
        }
        if reservation.status != "pending" {
            return Err(laravel::Error::msg(
                "Coupon checkout reservation is no longer available.",
            ));
        }
        Some(reservation)
    } else {
        None
    };
    let coupon_id = reservation
        .as_ref()
        .map(|reservation| reservation.coupon_id)
        .unwrap_or(coupon_id);
    if coupon_id <= 0 {
        return Ok(());
    }
    let coupon: Option<CouponDetails> = db::table("coupons")
        .select(["code", "discount"])
        .filter(col("id").eq(coupon_id))
        .lock_for_update()
        .first()
        .await?;
    let Some(coupon) = coupon else {
        return Err(laravel::Error::msg(
            "The coupon associated with this checkout no longer exists.",
        ));
    };
    db::table("user_coupon_redeem")
        .insert(db::values! {
            coupon_code: coupon.code,
            discount: coupon.discount,
            user_id: user_id,
            coupon_id: coupon_id,
            booking_id: subscription_id,
            created_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
            updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
        })
        .await?;
    if let Some(reservation) = reservation {
        db::table("subscription_coupon_reservations")
            .filter(col("id").eq(reservation.id))
            .update(db::values! {
                status: "redeemed",
                redeemed_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
                subscription_id: subscription_id,
                updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
            })
            .await?;
    }
    Ok(())
}

pub(super) async fn reserve_coupon(coupon_id: i64, user_id: i64) -> laravel::Result<Option<String>> {
    let token = Uuid::new_v4().to_string();
    db::transaction(async |_| {
        let coupon: Option<Value> = db::table("coupons")
            .select([
                "id",
                "max_redemptions",
                "per_user_limit",
                "status",
                "start_date",
                "expire_date",
            ])
            .filter(col("id").eq(coupon_id))
            .filter(col("deleted_at").is_null())
            .lock_for_update()
            .first()
            .await?;
        let Some(coupon) = coupon else {
            return Ok(None);
        };
        if coupon.get("status").and_then(Value::as_i64) != Some(1) {
            return Ok(None);
        }
        let now = laravel::now().format("%Y-%m-%d %H:%M:%S").to_string();
        let redeemed = db::table("user_coupon_redeem")
            .filter(col("coupon_id").eq(coupon_id))
            .count()
            .await?;
        let pending = db::table("subscription_coupon_reservations")
            .filter(col("coupon_id").eq(coupon_id))
            .filter(col("status").eq("pending"))
            .filter(col("expires_at").gt(now.clone()))
            .count()
            .await?;
        if coupon
            .get("max_redemptions")
            .and_then(Value::as_i64)
            .is_some_and(|limit| (redeemed + pending) >= limit.max(0) as u64)
        {
            return Ok(None);
        }
        let user_redeemed = db::table("user_coupon_redeem")
            .filter(col("coupon_id").eq(coupon_id))
            .filter(col("user_id").eq(user_id))
            .count()
            .await?;
        let user_pending = db::table("subscription_coupon_reservations")
            .filter(col("coupon_id").eq(coupon_id))
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("pending"))
            .filter(col("expires_at").gt(now.clone()))
            .count()
            .await?;
        if coupon
            .get("per_user_limit")
            .and_then(Value::as_i64)
            .is_some_and(|limit| (user_redeemed + user_pending) >= limit.max(0) as u64)
        {
            return Ok(None);
        }
        let expires_at = laravel::now()
            .checked_add(laravel::time::SignedDuration::from_secs(86_400))
            .map_err(|error| {
                laravel::Error::msg(format!(
                    "Coupon reservation expiration could not be calculated: {error}"
                ))
            })?
            .format("%Y-%m-%d %H:%M:%S")
            .to_string();
        db::table("subscription_coupon_reservations")
            .insert(db::values! {
                token: token.clone(),
                coupon_id: coupon_id,
                user_id: user_id,
                status: "pending",
                expires_at: expires_at,
                created_at: now.clone(),
                updated_at: now,
            })
            .await?;
        Ok(Some(token.clone()))
    })
    .await
}

pub(super) async fn bind_coupon(token: &str, provider: &str, provider_reference: &str) -> laravel::Result<()> {
    db::table("subscription_coupon_reservations")
        .filter(col("token").eq(token))
        .filter(col("status").eq("pending"))
        .update(db::values! {
            provider: provider,
            provider_reference: provider_reference,
            updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
        })
        .await?;
    Ok(())
}

pub(super) async fn release_coupon(token: &str) -> laravel::Result<()> {
    db::table("subscription_coupon_reservations")
        .filter(col("token").eq(token))
        .filter(col("status").eq("pending"))
        .update(db::values! {
            status: "released",
            updated_at: laravel::now().format("%Y-%m-%d %H:%M:%S").to_string(),
        })
        .await?;
    Ok(())
}
