use chrono::NaiveDateTime;
use serde::Deserialize;
use serde_json::Value;
use sqlx::FromRow;

use crate::ApiError;

pub(crate) enum PaymentError {
    Api(ApiError),
    JsonStatus(u16, String),
}

impl From<ApiError> for PaymentError {
    fn from(e: ApiError) -> Self {
        Self::Api(e)
    }
}

impl From<sqlx::Error> for PaymentError {
    fn from(e: sqlx::Error) -> Self {
        Self::Api(ApiError::from(e))
    }
}

#[derive(Debug, Clone, FromRow)]
pub(crate) struct PlanRow {
    pub id: i64,
    pub public_id: Option<String>,
    pub name: String,
    pub name_translations: Option<String>,
    pub identifier: Option<String>,
    pub android_identifier: Option<String>,
    pub apple_identifier: Option<String>,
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

#[derive(Debug, Clone, FromRow)]
pub(crate) struct RegionalPriceRow {
    pub country_code: String,
    pub currency_code: String,
    pub amount: f64,
}

#[derive(Debug, Clone, FromRow)]
pub(crate) struct PlanLimitationRow {
    pub limitation_slug: Option<String>,
    pub limitation_value: Option<i8>,
    pub limit: Option<String>,
    pub title: Option<String>,
    pub slug: Option<String>,
}

#[derive(Debug, Clone, FromRow)]
pub(crate) struct CouponRow {
    pub id: i64,
    pub code: String,
    pub discount: f64,
    pub discount_type: String,
    pub max_redemptions: Option<i64>,
    pub per_user_limit: Option<i64>,
    pub expire_date: Option<String>,
}

#[derive(Debug, Clone, FromRow)]
pub(crate) struct TaxRow {
    pub title: String,
    #[sqlx(rename = "type")]
    pub tax_type: String,
    pub value: f64,
}

#[derive(Debug, Clone)]
pub(crate) struct ResolvedPricing {
    pub amount: f64,
    pub discounted_amount: f64,
    pub currency: String,
    pub decimal_places: i32,
    pub country_code: Option<String>,
    pub regional: bool,
}

#[derive(Debug, Clone, FromRow)]
pub(crate) struct PpvContentRow {
    pub id: i64,
    pub name: String,
    pub price: Option<f64>,
    pub discount_percentage: Option<f64>,
    pub available_for: Option<i32>,
    pub access_duration: Option<i32>,
}

#[derive(Debug, Clone, FromRow)]
pub(crate) struct SubscriptionRow {
    pub id: i64,
    pub plan_id: i64,
    pub user_id: i64,
    pub start_date: Option<NaiveDateTime>,
    pub end_date: Option<NaiveDateTime>,
    pub status: String,
    pub is_trial: Option<i8>,
    pub amount: Option<f64>,
    pub discount_percentage: Option<f64>,
    pub total_amount: Option<f64>,
    pub name: Option<String>,
    pub identifier: Option<String>,
    #[sqlx(rename = "type")]
    pub sub_type: Option<String>,
    pub duration: Option<i32>,
    pub level: Option<i32>,
    pub plan_type: Option<String>,
    pub payment_id: Option<i64>,
}

#[derive(FromRow)]
pub(crate) struct BillingSubRow {
    pub id: i64,
    pub plan_name: Option<String>,
    pub plan_price: Option<f64>,
    pub tx_amount: Option<f64>,
    pub start_date: Option<NaiveDateTime>,
    pub end_date: Option<NaiveDateTime>,
    pub status: String,
    pub payment_type: Option<String>,
}

#[derive(FromRow)]
pub(crate) struct BillingPpvRow {
    pub id: i64,
    pub content_name: Option<String>,
    pub amount: Option<f64>,
    pub payment_type: Option<String>,
    pub created_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub(crate) struct ReservationRow {
    pub id: i64,
    pub coupon_id: i64,
    pub user_id: i64,
    pub status: String,
    pub subscription_id: Option<i64>,
}

#[derive(FromRow)]
pub(crate) struct VerifiedPaymentRow {
    pub id: i64,
    pub user_id: i64,
    pub purchase_type: String,
    pub purchase_id: i64,
    pub amount_minor: i64,
    pub currency: String,
    pub fulfillment_id: Option<i64>,
    pub fulfilled_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub(crate) struct PpvEntertainmentItem {
    pub id: i64,
    pub name: String,
    #[sqlx(rename = "type")]
    pub content_type: String,
    pub slug: Option<String>,
    pub price: Option<f64>,
    pub discount: Option<f64>,
    pub access_duration: Option<i32>,
    pub available_for: Option<i32>,
    pub description: Option<String>,
    pub poster_url: Option<String>,
    pub thumbnail_url: Option<String>,
    pub is_restricted: Option<i8>,
    pub movie_access: Option<String>,
}

#[derive(FromRow)]
pub(crate) struct PpvVideoItem {
    pub id: i64,
    pub name: String,
    pub slug: Option<String>,
    pub price: Option<f64>,
    pub discount: Option<f64>,
    pub access_duration: Option<i32>,
    pub available_for: Option<i32>,
    pub poster_url: Option<String>,
    pub is_restricted: Option<i8>,
    pub access: Option<String>,
}

#[derive(FromRow)]
pub(crate) struct PpvEpisodeItem {
    pub id: i64,
    pub name: String,
    pub slug: Option<String>,
    pub price: Option<f64>,
    pub discount: Option<f64>,
    pub access_duration: Option<i32>,
    pub available_for: Option<i32>,
    pub poster_url: Option<String>,
    pub is_restricted: Option<i8>,
    pub access: Option<String>,
}

#[derive(FromRow)]
pub(crate) struct PpvTxHistoryRow {
    pub id: i64,
    pub movie_id: i64,
    #[sqlx(rename = "type")]
    pub content_type: String,
    pub price: Option<f64>,
    pub content_price: Option<f64>,
    pub discount_percentage: Option<f64>,
    pub view_expiry_date: Option<NaiveDateTime>,
    pub access_duration: Option<i32>,
    pub created_at: Option<NaiveDateTime>,
    pub payment_type: Option<String>,
    pub payment_status: Option<String>,
    pub transaction_id: Option<String>,
}

#[derive(Deserialize)]
pub(crate) struct CalculateSubscriptionPriceReq {
    pub plan_id: Value,
    pub coupon_code: Option<String>,
    pub coupon_id: Option<i64>,
}

#[derive(Deserialize)]
pub(crate) struct ValidateCouponReq {
    pub coupon_code: String,
    pub plan_id: Option<Value>,
}

#[derive(Deserialize)]
pub(crate) struct CalculatePpvPriceReq {
    #[serde(rename = "type")]
    pub content_type: String,
    pub movie_id: i64,
}

#[derive(Deserialize)]
pub(crate) struct ProcessSubscriptionPaymentReq {
    pub plan_id: Value,
    pub payment_method: String,
    pub coupon_code: Option<String>,
    pub coupon_id: Option<i64>,
}

#[derive(Deserialize)]
pub(crate) struct VerifyGatewayPaymentReq {
    pub gateway: String,
    pub session_id: Option<String>,
    pub order_id: Option<String>,
    pub payment_id: Option<String>,
    pub signature: Option<String>,
    pub reference: Option<String>,
    #[allow(dead_code)]
    pub plan_id: Option<i64>,
    pub movie_id: Option<i64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
}

#[derive(Deserialize)]
pub(crate) struct CreateMobileIntentReq {
    pub purchase_type: String,
    pub plan_id: Option<i64>,
    pub movie_id: Option<i64>,
    #[serde(rename = "type")]
    pub content_type: Option<String>,
    pub coupon_code: Option<String>,
    pub coupon_id: Option<i64>,
}

#[derive(Deserialize)]
pub(crate) struct VerifyMobileIntentReq {
    pub payment_intent_id: String,
}

#[derive(Deserialize)]
pub(crate) struct ProcessPpvPaymentReq {
    #[serde(rename = "type")]
    pub content_type: String,
    pub movie_id: i64,
    pub payment_method: String,
}

#[derive(Default, Deserialize)]
pub(crate) struct PpvListQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
    pub is_restricted: Option<i8>,
}

#[derive(Deserialize)]
pub(crate) struct SetStartDateReq {
    pub entertainment_id: i64,
    pub entertainment_type: String,
}

#[derive(Default, Deserialize)]
pub(crate) struct TransactionHistoryQuery {
    pub page: Option<u64>,
    pub per_page: Option<u64>,
}

#[derive(Deserialize)]
pub(crate) struct EpisodePurchaseQuery {
    pub episode_id: i64,
}

#[derive(Deserialize)]
pub(crate) struct MoviePurchaseQuery {
    pub movie_id: i64,
}
