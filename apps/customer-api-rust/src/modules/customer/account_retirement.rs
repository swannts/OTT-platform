use laravel::db::{self, col};
use laravel::prelude::Dates;

#[derive(db::FromRow)]
struct AccountId {
    id: i64,
}

#[derive(Debug, PartialEq, Eq)]
pub(crate) struct RetiredAccountFields {
    pub(crate) username: String,
    pub(crate) first_name: &'static str,
    pub(crate) last_name: &'static str,
    pub(crate) email: String,
    pub(crate) status: i64,
    pub(crate) is_banned: i64,
    pub(crate) is_subscribe: i64,
}

#[derive(Debug, PartialEq, Eq)]
pub(crate) enum AccountRetirementError {
    WriteDbUnavailable,
    AccountNotFound,
}

pub(crate) fn retired_account_fields(user_id: i64, epoch_seconds: i64) -> RetiredAccountFields {
    RetiredAccountFields {
        username: format!("deleted-{user_id}-{epoch_seconds}"),
        first_name: "Deleted",
        last_name: "User",
        email: format!("deleted-{user_id}-{epoch_seconds}@redacted.local"),
        status: 0,
        is_banned: 0,
        is_subscribe: 0,
    }
}

pub(crate) struct AccountRetirementService;

impl AccountRetirementService {
    /// Retire the customer account without destroying required financial or entitlement
    /// history. Revokes active access, anonymizes PII, and soft-deletes the `users` row
    /// while preserving `users.id`, `verified_payments`, `subscriptions`, `pay_per_views`,
    /// and audit records. NEVER physically deletes `users`.
    pub(crate) async fn retire(user_id: i64) -> laravel::Result<Result<(), AccountRetirementError>> {
        if !write_connection_configured() {
            return Ok(Err(AccountRetirementError::WriteDbUnavailable));
        }

        let retired = db::transaction(async |_| {
            let account: Option<AccountId> = db::table("users")
                .select(["id"])
                .filter(col("id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .lock_for_update()
                .first()
                .await?;
            if account.as_ref().map(|account| account.id) != Some(user_id) {
                return Ok(false);
            }

            let now_dt = laravel::now();
            let now = now_dt.format("%Y-%m-%d %H:%M:%S").to_string();
            let fields = retired_account_fields(user_id, now_dt.timestamp().as_second());
            let retired_secret = format!("retired-{user_id}-{now}-{}", uuid::Uuid::new_v4());
            let retired_password = tokio::task::spawn_blocking(move || bcrypt::hash(retired_secret, 12))
                .await
                .map_err(|error| laravel::Error::msg(format!("Account retirement hash task failed: {error}")))?
                .map_err(|error| laravel::Error::msg(format!("Account retirement hash failed: {error}")))?;

            db::table("playback_sessions")
                .filter(col("user_id").eq(user_id))
                .filter(col("ended_at").is_null())
                .update(db::values! { ended_at: now.clone(), updated_at: now.clone() })
                .await?;
            db::table("sessions")
                .filter(col("user_id").eq(user_id))
                .delete()
                .await?;
            db::table("personal_access_tokens")
                .filter(col("tokenable_id").eq(user_id))
                .filter(col("tokenable_type").eq("App\\Models\\User"))
                .delete()
                .await?;
            db::table("devices")
                .filter(col("user_id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .update(db::values! {
                    sanctum_token_id: Option::<i64>::None,
                    session_id: Option::<String>::None,
                    deleted_at: now.clone(),
                    updated_at: now.clone(),
                })
                .await?;
            db::table("user_multi_profiles")
                .filter(col("user_id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .update(db::values! { deleted_at: now.clone(), updated_at: now.clone() })
                .await?;

            // Cancel active/scheduled subscriptions while preserving billing & entitlement records.
            db::table("subscriptions")
                .filter(col("user_id").eq(user_id))
                .filter(col("status").is_in(["active", "scheduled"]))
                .filter(col("deleted_at").is_null())
                .update(db::values! {
                    status: "cancelled",
                    cancelled_at: now.clone(),
                    cancellation_reason: "Customer account retired",
                    updated_at: now.clone(),
                })
                .await?;
            for table in [
                "continue_watch",
                "watchlists",
                "entertainment_downloads",
                "user_reminder",
            ] {
                db::table(table)
                    .filter(col("user_id").eq(user_id))
                    .filter(col("deleted_at").is_null())
                    .update(db::values! { deleted_at: now.clone(), updated_at: now.clone() })
                    .await?;
            }

            // Preserve users.id row for verified_payments, subscriptions, pay_per_views,
            // and audit integrity while redacting PII and marking the account retired.
            db::table("users")
                .filter(col("id").eq(user_id))
                .filter(col("deleted_at").is_null())
                .update(db::values! {
                    username: fields.username,
                    first_name: fields.first_name,
                    last_name: fields.last_name,
                    email: fields.email,
                    mobile: Option::<String>::None,
                    address: Option::<String>::None,
                    date_of_birth: Option::<String>::None,
                    file_url: Option::<String>::None,
                    pin: Option::<String>::None,
                    pin_hash: Option::<String>::None,
                    otp: Option::<String>::None,
                    remember_token: Option::<String>::None,
                    password: retired_password,
                    status: fields.status,
                    is_banned: fields.is_banned,
                    is_subscribe: fields.is_subscribe,
                    deleted_at: now.clone(),
                    updated_at: now,
                })
                .await?;
            Ok(true)
        })
        .await?;

        if !retired {
            return Ok(Err(AccountRetirementError::AccountNotFound));
        }
        Ok(Ok(()))
    }
}

fn write_connection_configured() -> bool {
    std::env::var("DB_WRITE_URL").is_ok_and(|value| !value.trim().is_empty())
}

#[cfg(test)]
mod tests {
    use super::retired_account_fields;

    #[test]
    fn retired_account_redacts_identity_and_deactivates_access() {
        let fields = retired_account_fields(42, 1_765_792_000);
        assert_eq!(fields.username, "deleted-42-1765792000");
        assert_eq!(fields.email, "deleted-42-1765792000@redacted.local");
        assert_eq!(fields.first_name, "Deleted");
        assert_eq!(fields.last_name, "User");
        assert_eq!(fields.status, 0);
        assert_eq!(fields.is_subscribe, 0);
    }
}
