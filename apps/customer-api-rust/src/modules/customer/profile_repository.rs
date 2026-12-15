use laravel::db::{self, col};
use laravel::http::StatusCode;
use serde_json::Value;

use super::profile_policy::{
    PinSwitchDecision, can_convert_to_child_profile, can_create_profile, can_delete_profile,
    evaluate_profile_switch_pin, profile_limit_from_snapshot,
};
use super::security_service::hash_pin_portable;

#[derive(db::FromRow)]
pub(crate) struct ProfileRecord {
    pub(crate) id: i64,
    pub(crate) user_id: i64,
    pub(crate) name: String,
    pub(crate) avatar: Option<String>,
    pub(crate) is_child_profile: Option<i64>,
}

#[derive(db::FromRow)]
struct ParentalLockRecord {
    is_parental_lock_enable: Option<i64>,
}

#[derive(db::FromRow)]
struct ProfileId {
    id: i64,
}

#[derive(db::FromRow)]
struct ProfileLimitRecord {
    is_subscribe: Option<i64>,
}

#[derive(db::FromRow)]
struct SubscriptionSnapshot {
    plan_type: Option<String>,
}

#[derive(db::FromRow)]
struct ProfilePinAccount {
    is_parental_lock_enable: Option<i64>,
    pin_hash: Option<String>,
    pin: Option<String>,
}

#[derive(db::FromRow)]
struct DeviceTokenRecord {
    id: i64,
}

#[derive(Default)]
pub(crate) struct ProfileRepository;

impl ProfileRepository {
    pub(crate) async fn is_parental_lock_enabled(&self, user_id: i64) -> laravel::Result<bool> {
        let lock: Option<ParentalLockRecord> = db::table("users")
            .select(["is_parental_lock_enable"])
            .filter(col("id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await?;
        Ok(lock.and_then(|record| record.is_parental_lock_enable).unwrap_or(0) != 0)
    }

    pub(crate) async fn list_paginated(
        &self,
        user_id: i64,
        per_page: u64,
        page: u64,
    ) -> laravel::Result<Vec<ProfileRecord>> {
        Ok(db::table("user_multi_profiles")
            .select(["id", "user_id", "name", "avatar", "is_child_profile"])
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .order_by(col("id").asc())
            .paginate::<ProfileRecord>(per_page)
            .page(page)
            .await?
            .into_items())
    }

    pub(crate) async fn list_all(&self, user_id: i64) -> laravel::Result<Vec<ProfileRecord>> {
        db::table("user_multi_profiles")
            .select(["id", "user_id", "name", "avatar", "is_child_profile"])
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .order_by(col("id").asc())
            .get()
            .await
    }

    pub(crate) async fn find_for_user(&self, user_id: i64, profile_id: i64) -> laravel::Result<Option<ProfileRecord>> {
        db::table("user_multi_profiles")
            .select(["id", "user_id", "name", "avatar", "is_child_profile"])
            .filter(col("id").eq(profile_id))
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .first()
            .await
    }

    pub(crate) async fn update_avatar(
        &self,
        user_id: i64,
        profile_id: i64,
        avatar: &str,
        now: &str,
    ) -> laravel::Result<u64> {
        db::table("user_multi_profiles")
            .filter(col("id").eq(profile_id))
            .filter(col("user_id").eq(user_id))
            .filter(col("deleted_at").is_null())
            .update(db::values! { avatar: avatar, updated_at: now })
            .await
    }

    /// Atomically create or update a profile while enforcing account profile limits and parent invariants.
    pub(crate) async fn save_profile(
        &self,
        user_id: i64,
        profile_id: Option<i64>,
        name: &str,
        avatar: &str,
        is_child: bool,
        now: &str,
    ) -> laravel::Result<Result<(i64, bool), StatusCode>> {
        db::transaction(async |_| {
            let account: Option<ProfileId> = db::table("users")
                .select(["id"])
                .filter(col("id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .lock_for_update()
                .first()
                .await?;
            if account.is_none() {
                return Ok(Err(StatusCode::UNAUTHORIZED));
            }

            let current = if let Some(id) = profile_id {
                self.find_for_user(user_id, id).await?
            } else {
                None
            };
            let is_update = current.is_some();
            let profile_count = db::table("user_multi_profiles")
                .filter(col("user_id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .count()
                .await?;

            if is_update && is_child {
                let other_parents = db::table("user_multi_profiles")
                    .filter(col("user_id").eq(user_id))
                    .filter(col("deleted_at").is_null())
                    .filter(col("is_child_profile").eq(0))
                    .filter(col("id").ne(profile_id.unwrap_or_default()))
                    .count()
                    .await?;
                if !can_convert_to_child_profile(profile_count, other_parents) {
                    return Ok(Err(StatusCode::NOT_ACCEPTABLE));
                }
            }
            if !is_update {
                let user: Option<ProfileLimitRecord> = db::table("users")
                    .select(["is_subscribe"])
                    .filter(col("id").eq(user_id))
                    .first()
                    .await?;
                let is_subscribed = user.and_then(|user| user.is_subscribe).unwrap_or(0) != 0;
                let active_limit = if is_subscribed {
                    self.active_profile_limit(user_id, now).await?
                } else {
                    None
                };
                if !can_create_profile(profile_count, is_subscribed, active_limit) {
                    return Ok(Err(StatusCode::NOT_ACCEPTABLE));
                }
            }

            let saved_id = if let Some(current) = current {
                db::table("user_multi_profiles")
                    .filter(col("id").eq(current.id))
                    .filter(col("user_id").eq(user_id))
                    .filter(col("deleted_at").is_null())
                    .update(db::values! {
                        name: name,
                        avatar: avatar,
                        is_child_profile: i64::from(is_child),
                        updated_at: now,
                    })
                    .await?;
                current.id
            } else {
                db::table("user_multi_profiles")
                    .insert(db::values! {
                        user_id: user_id,
                        name: name,
                        avatar: avatar,
                        is_child_profile: i64::from(is_child),
                        created_at: now,
                        updated_at: now,
                    })
                    .await?;
                let created: Option<ProfileId> = db::table("user_multi_profiles")
                    .select(["id"])
                    .filter(col("user_id").eq(user_id))
                    .filter(col("deleted_at").is_null())
                    .order_by(col("id").desc())
                    .first()
                    .await?;
                let Some(created) = created else {
                    return Ok(Err(StatusCode::INTERNAL_SERVER_ERROR));
                };
                created.id
            };

            Ok(Ok((saved_id, is_update)))
        })
        .await
    }

    /// Atomically validate parental PIN requirements and persist the device's `active_profile`.
    pub(crate) async fn select_active_profile(
        &self,
        user_id: i64,
        sanctum_token_id: i64,
        profile_id: i64,
        pin: Option<&str>,
        now: &str,
    ) -> laravel::Result<Result<i64, StatusCode>> {
        db::transaction(async |_| {
            let account: Option<ProfilePinAccount> = db::table("users")
                .select(["is_parental_lock_enable", "pin_hash", "pin"])
                .filter(col("id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .lock_for_update()
                .first()
                .await?;
            let Some(account) = account else {
                return Ok(Err(StatusCode::UNAUTHORIZED));
            };
            let Some(profile) = self.find_for_user(user_id, profile_id).await? else {
                return Ok(Err(StatusCode::NOT_FOUND));
            };

            match evaluate_profile_switch_pin(
                profile.is_child_profile.unwrap_or(0) != 0,
                account.is_parental_lock_enable.unwrap_or(0) != 0,
                pin,
                account.pin_hash.as_deref(),
                account.pin.as_deref(),
            ) {
                PinSwitchDecision::PinRequiredOrInvalid => {
                    return Ok(Err(StatusCode::NOT_ACCEPTABLE));
                }
                PinSwitchDecision::Allowed {
                    needs_hash_upgrade: true,
                } => {
                    let Some(pin_value) = pin else {
                        return Ok(Err(StatusCode::NOT_ACCEPTABLE));
                    };
                    let Ok(upgraded_hash) = hash_pin_portable(pin_value) else {
                        return Ok(Err(StatusCode::INTERNAL_SERVER_ERROR));
                    };
                    db::table("users")
                        .filter(col("id").eq(user_id))
                        .update(db::values! {
                            pin_hash: upgraded_hash,
                            pin: Option::<String>::None,
                            updated_at: now,
                        })
                        .await?;
                }
                PinSwitchDecision::Allowed {
                    needs_hash_upgrade: false,
                } => {}
            }

            let device: Option<DeviceTokenRecord> = db::table("devices")
                .select(["id"])
                .filter(col("user_id").eq(user_id))
                .filter(col("sanctum_token_id").eq(sanctum_token_id))
                .order_by(col("id").desc())
                .lock_for_update()
                .first()
                .await?;
            let Some(device) = device else {
                return Ok(Err(StatusCode::CONFLICT));
            };
            db::table("devices")
                .filter(col("user_id").eq(user_id))
                .filter(col("sanctum_token_id").eq(sanctum_token_id))
                .filter(col("id").ne(device.id))
                .delete()
                .await?;
            db::table("devices")
                .filter(col("id").eq(device.id))
                .filter(col("user_id").eq(user_id))
                .filter(col("sanctum_token_id").eq(sanctum_token_id))
                .update(db::values! { active_profile: profile_id.to_string(), updated_at: now })
                .await?;
            Ok(Ok(profile_id))
        })
        .await
    }

    /// Atomically soft-delete a profile while preserving the invariant that at least one parent profile remains.
    pub(crate) async fn soft_delete_profile(
        &self,
        user_id: i64,
        profile_id: i64,
        now: &str,
    ) -> laravel::Result<Result<bool, StatusCode>> {
        db::transaction(async |_| {
            let _: Option<ProfileId> = db::table("users")
                .select(["id"])
                .filter(col("id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .lock_for_update()
                .first()
                .await?;
            let Some(profile) = self.find_for_user(user_id, profile_id).await? else {
                return Ok(Err(StatusCode::NOT_FOUND));
            };

            let is_child = profile.is_child_profile.unwrap_or(0) != 0;
            if !is_child {
                let other_parents = db::table("user_multi_profiles")
                    .filter(col("user_id").eq(user_id))
                    .filter(col("deleted_at").is_null())
                    .filter(col("is_child_profile").eq(0))
                    .filter(col("id").ne(profile_id))
                    .count()
                    .await?;
                if !can_delete_profile(is_child, other_parents) {
                    return Ok(Err(StatusCode::NOT_ACCEPTABLE));
                }
            }

            let affected = db::table("user_multi_profiles")
                .filter(col("id").eq(profile_id))
                .filter(col("user_id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .update(db::values! { deleted_at: now, updated_at: now })
                .await?;
            Ok(Ok(affected == 1))
        })
        .await
    }

    async fn active_profile_limit(&self, user_id: i64, now: &str) -> laravel::Result<Option<i64>> {
        let subscription: Option<SubscriptionSnapshot> = db::table("subscriptions")
            .select(["plan_type"])
            .filter(col("user_id").eq(user_id))
            .filter(col("status").eq("active"))
            .filter(col("deleted_at").is_null())
            .filter(col("end_date").is_null() | col("end_date").ge(now))
            .order_by(col("id").desc())
            .first()
            .await?;
        Ok(subscription
            .and_then(|subscription| subscription.plan_type)
            .and_then(|snapshot| serde_json::from_str::<Value>(&snapshot).ok())
            .and_then(|snapshot| profile_limit_from_snapshot(&snapshot)))
    }
}
