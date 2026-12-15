use laravel::db;

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CustomerViewer {
    pub user_id: i64,
    pub sanctum_token_id: i64,
    pub active_profile_id: Option<i64>,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CustomerManagementSession {
    pub user_id: i64,
    pub token_id: i64,
    pub token_name: String,
    pub can_manage_devices: bool,
}

#[derive(db::FromRow)]
pub(super) struct LoginUser {
    pub id: i64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: Option<String>,
    pub mobile: Option<String>,
    pub login_type: Option<String>,
    pub gender: Option<String>,
    pub date_of_birth: Option<String>,
    pub email_verified_at: Option<String>,
    pub is_banned: Option<i64>,
    pub is_subscribe: Option<i64>,
    pub is_parental_lock_enable: Option<i64>,
    pub status: Option<i64>,
    pub last_notification_seen: Option<String>,
    pub created_at: Option<String>,
    pub updated_at: Option<String>,
    pub deleted_at: Option<String>,
    pub file_url: Option<String>,
    pub country_code: Option<String>,
    pub address: Option<String>,
    pub user_type: Option<String>,
    pub password_hash: Option<String>,
}

#[derive(db::FromRow)]
pub(super) struct LoginSubscription {
    pub id: i64,
    pub plan_id: Option<i64>,
    pub user_id: Option<i64>,
    pub start_date: Option<String>,
    pub end_date: Option<String>,
    pub status: Option<String>,
    pub amount: Option<f64>,
    pub discount_percentage: Option<f64>,
    pub tax_amount: Option<f64>,
    pub total_amount: Option<f64>,
    pub name: Option<String>,
    pub identifier: Option<String>,
    pub r#type: Option<String>,
    pub duration: Option<i64>,
    pub level: Option<i64>,
    pub plan_type: Option<String>,
    pub payment_id: Option<i64>,
    pub device_id: Option<String>,
    pub coupon_discount: Option<f64>,
    pub is_trial: Option<i64>,
    pub is_manual: Option<i64>,
    pub cancel_at_period_end: Option<i64>,
    pub cancelled_at: Option<String>,
    pub cancellation_reason: Option<String>,
    pub created_at: Option<String>,
    pub updated_at: Option<String>,
}

#[derive(db::FromRow)]
pub(super) struct LoginDeviceRecord {
    pub id: i64,
    pub user_id: Option<i64>,
    pub device_id: Option<String>,
    pub device_name: Option<String>,
    pub active_profile: Option<String>,
    pub platform: Option<String>,
    pub created_at: Option<String>,
    pub updated_at: Option<String>,
}

#[derive(db::FromRow)]
pub(super) struct TvDeviceRecord {
    pub id: i64,
    pub user_id: Option<i64>,
    pub device_id: Option<String>,
    pub device_name: Option<String>,
    pub active_profile: Option<String>,
    pub platform: Option<String>,
    pub created_at: Option<String>,
    pub updated_at: Option<String>,
    pub deleted_at: Option<String>,
}

#[derive(db::FromRow)]
pub(super) struct UserPasswordSnapshot {
    pub name: Option<String>,
    pub password_hash: String,
}

pub(super) enum RegistrationRecordOutcome {
    EmailTaken,
    MobileTaken,
    Created { user_id: i64, token: String },
}

pub(super) enum RegistrationOutcome {
    WritesNotConfigured,
    EmailTaken,
    MobileTaken,
    Created {
        user_id: i64,
        first_name: String,
        last_name: String,
        username: Option<String>,
        email: String,
        mobile: String,
        token: String,
        login_type: Option<String>,
    },
}

pub(super) enum PasswordChangeOutcome {
    WritesNotConfigured,
    AccountMissing,
    OldPasswordMismatch,
    Changed { token: String, name: Option<String> },
}

#[allow(clippy::large_enum_variant)]
pub(super) enum LoginOutcome {
    WritesNotConfigured,
    UserNotFound,
    DemoLoginDisabled,
    InvalidCredentials,
    AccountInactive,
    DeviceLimitReached {
        devices: Vec<LoginDeviceRecord>,
        management_token: String,
        now_text: String,
    },
    Authenticated {
        user: LoginUser,
        subscription: Option<LoginSubscription>,
        token: String,
        session_id: String,
    },
}

#[allow(clippy::large_enum_variant)]
pub(super) enum TvLoginOutcome {
    UserNotFound,
    DeviceLimitReached {
        devices: Vec<TvDeviceRecord>,
    },
    AccountInactive,
    WritesNotConfigured,
    Authenticated {
        user: LoginUser,
        subscription: Option<LoginSubscription>,
        token: String,
        session_id: String,
    },
}
