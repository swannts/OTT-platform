use chrono::NaiveDateTime;
use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

use crate::ApiError;

pub(crate) enum SubscriptionError {
    Api(ApiError),
    JsonStatus(u16, String),
}

impl From<ApiError> for SubscriptionError {
    fn from(e: ApiError) -> Self {
        Self::Api(e)
    }
}

impl From<sqlx::Error> for SubscriptionError {
    fn from(e: sqlx::Error) -> Self {
        Self::Api(ApiError::from(e))
    }
}

#[derive(Default, Deserialize)]
pub(crate) struct PageQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub search: Option<String>,
    pub status: Option<String>,
    pub plan_id: Option<i64>,
}

#[derive(Deserialize)]
pub(crate) struct LegacyCancelReq {
    pub id: i64,
}

#[derive(Deserialize)]
pub(crate) struct PlanLimitsInput {
    pub device_limit: Option<i64>,
    pub profile_limit: Option<i64>,
    pub simultaneous_streams: Option<i64>,
    pub max_video_quality: Option<i64>,
}

#[derive(Deserialize)]
pub(crate) struct RegionalPriceInput {
    pub country_code: String,
    pub currency_code: String,
    pub amount: f64,
}

#[derive(Deserialize)]
pub(crate) struct StorePlanReq {
    pub name: String,
    pub name_translations: Option<Value>,
    pub identifier: Option<String>,
    pub price: f64,
    pub level: i32,
    pub duration: String,
    pub duration_value: i32,
    pub trial_days: Option<i32>,
    pub limits: Option<PlanLimitsInput>,
    pub description: Option<String>,
    pub status: Option<bool>,
    pub regional_prices: Option<Vec<RegionalPriceInput>>,
}

#[derive(Deserialize)]
pub(crate) struct UpdatePlanReq {
    pub name: Option<String>,
    pub name_translations: Option<Value>,
    pub identifier: Option<String>,
    pub price: Option<f64>,
    pub level: Option<i32>,
    pub duration: Option<String>,
    pub duration_value: Option<i32>,
    pub trial_days: Option<i32>,
    pub limits: Option<PlanLimitsInput>,
    pub description: Option<String>,
    pub regional_prices: Option<Vec<RegionalPriceInput>>,
}

#[derive(Deserialize)]
pub(crate) struct SimulateReq {
    pub plan_id: i64,
    pub required_plan_level: i32,
    pub profile_count: Option<i64>,
    pub device_count: Option<i64>,
    pub stream_count: Option<i64>,
    pub requested_video_quality: Option<i64>,
}

#[derive(Deserialize)]
pub(crate) struct StoreCouponReq {
    pub code: String,
    pub discount: f64,
    pub discount_type: String,
    pub max_redemptions: Option<i64>,
    pub per_user_limit: Option<i64>,
    pub start_date: Option<String>,
    pub expire_date: Option<String>,
    pub description: Option<String>,
    pub status: Option<bool>,
    pub subscription_plan_ids: Vec<i64>,
}

#[derive(Deserialize)]
pub(crate) struct UpdateCouponReq {
    pub code: Option<String>,
    pub discount: Option<f64>,
    pub discount_type: Option<String>,
    pub max_redemptions: Option<i64>,
    pub per_user_limit: Option<i64>,
    pub start_date: Option<String>,
    pub expire_date: Option<String>,
    pub description: Option<String>,
    pub status: Option<bool>,
    pub subscription_plan_ids: Option<Vec<i64>>,
}

#[derive(Default, Deserialize)]
pub(crate) struct FinancePaymentsQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub search: Option<String>,
    pub gateway: Option<String>,
    pub status: Option<String>,
    pub from: Option<String>,
    pub to: Option<String>,
}

#[derive(Deserialize)]
pub(crate) struct RequestRefundReq {
    pub verified_payment_id: i64,
    pub amount_minor: i64,
    pub reason: String,
    pub idempotency_key: String,
}

#[derive(Deserialize)]
pub(crate) struct ReviewRefundReq {
    pub decision: String,
    pub review_note: Option<String>,
}

#[derive(Default, Deserialize)]
pub(crate) struct DateRangeQuery {
    pub from: Option<String>,
    pub to: Option<String>,
}

#[derive(FromRow)]
pub(crate) struct PlanSummaryRow {
    pub id: i64,
    pub public_id: Option<String>,
    pub name: String,
    pub name_translations: Option<String>,
    pub identifier: Option<String>,
    pub price: f64,
    pub discount: Option<i8>,
    pub discount_percentage: Option<f64>,
    pub total_price: Option<f64>,
    pub level: i32,
    pub duration: Option<String>,
    pub duration_value: Option<i32>,
    pub trial_days: Option<i32>,
    pub description: Option<String>,
    pub status: i8,
}

#[derive(FromRow)]
pub(crate) struct SubHistoryRow {
    pub id: i64,
    pub plan_id: i64,
    pub user_id: i64,
    pub start_date: Option<NaiveDateTime>,
    pub end_date: Option<NaiveDateTime>,
    pub status: String,
    pub amount: Option<f64>,
    pub discount_percentage: Option<f64>,
    pub total_amount: Option<f64>,
    pub name: Option<String>,
    pub identifier: Option<String>,
    #[sqlx(rename = "type")]
    pub sub_type: Option<String>,
    pub duration: Option<i32>,
    pub level: Option<i32>,
}

#[derive(FromRow)]
pub(crate) struct AdminSubscriberRow {
    pub id: i64,
    pub user_id: i64,
    pub plan_id: i64,
    pub name: Option<String>,
    pub identifier: Option<String>,
    pub status: String,
    pub start_date: Option<NaiveDateTime>,
    pub end_date: Option<NaiveDateTime>,
    pub amount: Option<f64>,
    pub level: Option<i32>,
    pub plan_name: Option<String>,
    pub plan_identifier: Option<String>,
}

#[derive(FromRow)]
pub(crate) struct AdminCouponRow {
    pub id: i64,
    pub code: String,
    pub discount: f64,
    pub discount_type: String,
    pub max_redemptions: Option<i64>,
    pub per_user_limit: Option<i64>,
    pub start_date: Option<String>,
    pub expire_date: Option<String>,
    pub description: Option<String>,
    pub status: i8,
}

#[derive(FromRow)]
pub(crate) struct FinancePaymentFeedRow {
    pub source: String,
    pub source_id: String,
    pub verified_payment_id: Option<i64>,
    pub gateway: Option<String>,
    pub provider_reference: Option<String>,
    pub user_id: Option<i64>,
    pub purchase_type: String,
    pub purchase_id: Option<i64>,
    pub amount_minor: Option<i64>,
    pub amount_major: Option<f64>,
    pub currency: Option<String>,
    pub status: String,
    pub fulfillment_type: Option<String>,
    pub fulfillment_id: Option<i64>,
    pub user_name: Option<String>,
    pub user_email: Option<String>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub(crate) struct VerifiedPaymentDetailRow {
    pub id: i64,
    pub gateway: String,
    pub provider_reference: String,
    pub user_id: i64,
    pub purchase_type: String,
    pub purchase_id: i64,
    pub amount_minor: i64,
    pub currency: String,
    #[allow(dead_code)]
    pub fulfillment_type: Option<String>,
    #[allow(dead_code)]
    pub fulfillment_id: Option<i64>,
    pub fulfilled_at: Option<NaiveDateTime>,
    pub created_at: Option<NaiveDateTime>,
    pub first_name: Option<String>,
    pub last_name: Option<String>,
    pub email: Option<String>,
}

#[derive(FromRow)]
pub(crate) struct RefundRow {
    pub id: i64,
    pub verified_payment_id: i64,
    pub amount_minor: i64,
    pub currency: String,
    pub reason: String,
    pub status: String,
    pub idempotency_key: String,
    pub requested_by: u64,
    pub reviewed_by: Option<u64>,
    pub reviewed_at: Option<NaiveDateTime>,
    pub executed_at: Option<NaiveDateTime>,
    pub provider_refund_id: Option<String>,
    pub failure_code: Option<String>,
    pub failure_message: Option<String>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub(crate) struct ReconHistoryRow {
    pub id: i64,
    pub verified_payment_id: i64,
    pub gateway: String,
    pub provider_reference: String,
    pub provider_status: Option<String>,
    pub provider_amount_minor: Option<i64>,
    pub provider_currency: Option<String>,
    pub provider_refunded_minor: Option<i64>,
    pub local_refunded_minor: Option<i64>,
    pub refunds_match: Option<i8>,
    pub amount_matches: Option<i8>,
    pub currency_matches: Option<i8>,
    pub status_matches: Option<i8>,
    pub result: String,
    pub failure_code: Option<String>,
    pub created_at: Option<NaiveDateTime>,
    pub performer_first_name: Option<String>,
    pub performer_last_name: Option<String>,
    pub performer_email: Option<String>,
}
