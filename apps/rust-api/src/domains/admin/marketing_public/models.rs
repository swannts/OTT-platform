use sqlx::{types::chrono::NaiveDateTime, FromRow};

#[derive(FromRow)]
pub struct CampaignRow {
    pub name: String,
    pub body: String,
    pub call_to_action: Option<String>,
    pub destination_url: Option<String>,
    pub featured_content: Option<String>,
    pub landing_page: Option<String>,
    pub coupon_id: Option<i64>,
    pub expires_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct CollectionRow {
    pub id: i64,
    pub name: String,
    pub slug: Option<String>,
    pub featured_content: Option<String>,
    pub published_at: Option<NaiveDateTime>,
    pub expires_at: Option<NaiveDateTime>,
}

#[derive(FromRow)]
pub struct CouponRow {
    pub code: String,
    pub discount_type: String,
    pub discount: String,
}
