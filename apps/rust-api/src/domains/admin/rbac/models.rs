use chrono::NaiveDateTime;
use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

pub const RESERVED_SYSTEM_ROLES: &[&str] = &[
    "super-admin",
    "platform_admin",
    "content_manager",
    "content_editor",
    "content_reviewer",
    "media_manager",
    "subscription_manager",
    "finance_manager",
    "marketing_manager",
    "customer_support",
    "analytics_manager",
    "technical_operations_admin",
];

pub const ROLE_MORPH: &str = "App\\Models\\Role";
pub const INVITATION_MORPH: &str = "App\\Models\\AdminInvitation";

pub enum RbacOutcome {
    Ok(Value),
    Created(Value),
    MessageError { status: u16, message: &'static str },
}

#[derive(FromRow)]
pub struct AdminLoginUser {
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
    pub password: String,
    pub status: i8,
    pub is_banned: i8,
}

#[derive(Deserialize)]
pub struct AdminLoginPayload {
    pub email: Option<String>,
    pub password: Option<String>,
}

#[derive(FromRow)]
pub struct InvitationRow {
    pub id: u64,
    pub email: String,
    pub role_names: Value,
    pub expires_at: NaiveDateTime,
    pub accepted_at: Option<NaiveDateTime>,
    pub revoked_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct AcceptInvitationPayload {
    pub token: Option<String>,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub password: Option<String>,
    pub password_confirmation: Option<String>,
}

#[derive(FromRow)]
pub struct RoleRow {
    pub id: u64,
    pub name: String,
    pub title: String,
    pub description: Option<String>,
    pub is_fixed: i8,
    #[allow(dead_code)]
    pub is_admin_role: i8,
    pub is_active: i8,
}

#[derive(Default, Deserialize)]
pub struct RoleListFilters {
    pub search: Option<String>,
    pub scope: Option<String>,
    pub active: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct RoleUpsertPayload {
    pub title: Option<String>,
    pub description: Option<String>,
    pub is_active: Option<bool>,
    pub permissions: Option<Vec<String>>,
}

#[derive(FromRow)]
pub struct StaffMember {
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
    pub status: i8,
}

#[derive(FromRow)]
pub struct AuditRow {
    pub id: u64,
    pub actor_id: Option<u64>,
    pub action: String,
    pub resource_type: Option<String>,
    pub resource_id: Option<String>,
    pub request_id: Option<String>,
    pub before_values: Option<Value>,
    pub after_values: Option<Value>,
    pub outcome: String,
    pub created_at: NaiveDateTime,
}

#[derive(FromRow)]
pub struct StaffRow {
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: String,
    pub status: i8,
}

#[derive(FromRow)]
pub struct StaffRoleBadge {
    pub name: String,
    pub title: String,
    pub is_active: i8,
}

#[derive(Default, Deserialize)]
pub struct StaffFilters {
    pub search: Option<String>,
    pub status: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub struct InviteStaffPayload {
    pub email: Option<String>,
    pub role_names: Option<Vec<String>>,
    pub current_password: Option<String>,
}

#[derive(Deserialize)]
pub struct UpdateStaffRolesPayload {
    pub role_names: Option<Vec<String>>,
    pub current_password: Option<String>,
}

#[derive(Deserialize)]
pub struct UpdateStaffStatusPayload {
    pub active: Option<bool>,
}
