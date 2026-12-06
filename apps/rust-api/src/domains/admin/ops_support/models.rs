use chrono::{DateTime, NaiveDateTime, Utc};
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::FromRow;

pub const VISITOR_EVENTS: &[&str] = &[
    "page_view",
    "content_view",
    "playback_started",
    "playback_progress",
    "playback_completed",
    "registration_completed",
    "subscription_completed",
];

pub const RETRYABLE_JOBS: &[&str] = &[
    "App\\Jobs\\DispatchMarketingCampaign",
    "App\\Jobs\\SendMarketingCampaignDelivery",
];

pub const ALLOWED_SERVICES: &[&str] = &[
    "api",
    "database",
    "redis",
    "rabbitmq",
    "go_worker",
    "playback",
    "media_processing",
    "cdn",
    "drm",
];

pub fn fmt_dt(dt: Option<NaiveDateTime>) -> Option<String> {
    dt.map(|d| DateTime::<Utc>::from_naive_utc_and_offset(d, Utc).to_rfc3339())
}

#[derive(Deserialize)]
pub struct VisitorEventInput {
    pub event_id: String,
    pub visitor_id: String,
    pub event_name: String,
    pub path: Option<String>,
    pub content_type: Option<String>,
    pub content_id: Option<String>,
    pub playback_session_id: Option<String>,
    pub progress_percent: Option<i32>,
}

#[derive(Deserialize)]
pub struct LogsQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub severity: Option<String>,
}

#[derive(FromRow)]
pub struct OperationsEventRow {
    pub id: u64,
    pub event_code: String,
    pub service: String,
    pub severity: String,
    pub summary: String,
    pub occurrence_count: i64,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct JobsQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(FromRow)]
pub struct FailedJobRow {
    pub id: u64,
    pub uuid: Option<String>,
    pub connection: String,
    pub queue: String,
    pub payload: String,
    pub failed_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct IncidentsQuery {
    pub status: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(FromRow)]
pub struct IncidentRow {
    pub id: u64,
    pub title: String,
    pub summary: String,
    pub severity: String,
    pub status: String,
    pub affected_services: Option<String>,
    pub opened_by: Option<u64>,
    pub assigned_to: Option<u64>,
    pub resolved_by: Option<u64>,
    pub acknowledged_at: Option<NaiveDateTime>,
    pub resolved_at: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

impl IncidentRow {
    pub fn into_json(self) -> Value {
        let services: Value = self
            .affected_services
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!([]));
        json!({
            "id": self.id,
            "title": self.title,
            "summary": self.summary,
            "severity": self.severity,
            "status": self.status,
            "affected_services": services,
            "opened_by": self.opened_by,
            "assigned_to": self.assigned_to,
            "resolved_by": self.resolved_by,
            "acknowledged_at": fmt_dt(self.acknowledged_at),
            "resolved_at": fmt_dt(self.resolved_at),
            "created_at": fmt_dt(self.created_at),
            "updated_at": fmt_dt(self.updated_at),
        })
    }
}

#[derive(Deserialize)]
pub struct CreateIncidentInput {
    pub title: String,
    pub summary: String,
    pub severity: String,
    pub affected_services: Option<Vec<String>>,
}

#[derive(Deserialize)]
pub struct UpdateIncidentInput {
    pub status: Option<String>,
    pub assigned_to: Option<Option<u64>>,
    pub summary: Option<String>,
}

#[derive(Deserialize)]
pub struct CustomerSearchQuery {
    pub search: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(FromRow)]
pub struct CustomerRow {
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub username: Option<String>,
    pub email: String,
    pub status: i8,
    pub is_banned: i8,
    pub created_at: Option<NaiveDateTime>,
    pub email_verified_at: Option<NaiveDateTime>,
    pub last_notification_seen: Option<NaiveDateTime>,
}

impl CustomerRow {
    pub fn display_name(&self) -> String {
        let full = format!(
            "{} {}",
            self.first_name.as_deref().unwrap_or(""),
            self.last_name.as_deref().unwrap_or("")
        )
        .trim()
        .to_owned();
        if !full.is_empty() {
            full
        } else if let Some(ref u) = self.username {
            u.clone()
        } else {
            self.email.clone()
        }
    }

    pub fn summary_json(&self) -> Value {
        json!({
            "id": self.id,
            "name": self.display_name(),
            "email": self.email,
            "status": self.status,
            "banned": self.is_banned != 0,
            "created_at": fmt_dt(self.created_at),
        })
    }
}

#[derive(FromRow)]
pub struct SubscriptionRow {
    pub id: u64,
    pub name: Option<String>,
    pub identifier: Option<String>,
    pub status: Option<String>,
    pub start_date: Option<NaiveDateTime>,
    pub end_date: Option<NaiveDateTime>,
    pub amount: Option<f64>,
    pub level: Option<i64>,
}

#[derive(FromRow)]
pub struct VerifiedPaymentRow {
    pub id: u64,
    pub gateway: String,
    pub provider_reference: String,
    pub purchase_type: String,
    pub purchase_id: u64,
    pub amount_minor: i64,
    pub currency: String,
    pub fulfilled_at: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct LegacySubTxRow {
    pub id: u64,
    pub subscriptions_id: Option<u64>,
    pub payment_type: Option<String>,
    pub transaction_id: Option<String>,
    pub amount: Option<f64>,
    pub currency_code: Option<String>,
    pub payment_status: Option<String>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct DeviceRow {
    pub id: u64,
    pub device_name: Option<String>,
    pub platform: Option<String>,
    pub active_profile: Option<String>,
    pub session_id: Option<String>,
    pub last_activity: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct PlaybackSessionRow {
    pub id: u64,
    pub session_id: String,
    pub profile_id: Option<u64>,
    pub content_id: Option<String>,
    pub content_type: Option<String>,
    pub last_heartbeat_at: Option<NaiveDateTime>,
    pub expires_at: Option<NaiveDateTime>,
    pub ended_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct PlaybackDiagRow {
    pub id: u64,
    pub session_id: Option<String>,
    pub event_code: String,
    pub content_type: Option<String>,
    pub content_id: Option<String>,
    pub occurred_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct TicketsQuery {
    pub search: Option<String>,
    pub status: Option<String>,
    pub priority: Option<String>,
    pub category: Option<String>,
    pub assigned_to: Option<String>,
    pub escalated: Option<String>,
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(FromRow)]
pub struct TicketListRow {
    pub id: u64,
    pub public_id: String,
    pub customer_id: u64,
    pub subject: String,
    pub category: String,
    pub priority: String,
    pub status: String,
    pub escalation_target: Option<String>,
    pub assigned_to: Option<u64>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct TicketFullRow {
    pub id: u64,
    pub public_id: String,
    pub customer_id: u64,
    pub created_by: Option<u64>,
    pub assigned_to: Option<u64>,
    pub subject: String,
    pub description: String,
    pub category: String,
    pub priority: String,
    pub status: String,
    pub escalation_target: Option<String>,
    pub first_response_at: Option<NaiveDateTime>,
    pub resolved_at: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
    pub updated_at: Option<NaiveDateTime>,
}

impl TicketFullRow {
    pub fn into_json(self) -> Value {
        json!({
            "id": self.id,
            "public_id": self.public_id,
            "customer_id": self.customer_id,
            "created_by": self.created_by,
            "assigned_to": self.assigned_to,
            "subject": self.subject,
            "description": self.description,
            "category": self.category,
            "priority": self.priority,
            "status": self.status,
            "escalation_target": self.escalation_target,
            "first_response_at": fmt_dt(self.first_response_at),
            "resolved_at": fmt_dt(self.resolved_at),
            "created_at": fmt_dt(self.created_at),
            "updated_at": fmt_dt(self.updated_at),
        })
    }
}

#[derive(FromRow)]
pub struct AssigneeRow {
    pub id: u64,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub username: Option<String>,
    pub email: String,
}

#[derive(Deserialize)]
pub struct CreateTicketInput {
    pub customer_id: u64,
    pub subject: String,
    pub description: String,
    pub category: Option<String>,
    pub priority: Option<String>,
    pub assigned_to: Option<u64>,
}

#[derive(FromRow)]
pub struct TicketNoteRow {
    pub id: u64,
    pub author_id: Option<u64>,
    pub note: String,
    pub is_internal: i8,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(Deserialize)]
pub struct UpdateTicketInput {
    pub status: Option<String>,
    pub priority: Option<String>,
    pub assigned_to: Option<Option<u64>>,
}

#[derive(Deserialize)]
pub struct AddNoteInput {
    pub note: String,
}

#[derive(Deserialize)]
pub struct EscalateInput {
    pub target: String,
    pub reason: String,
}
