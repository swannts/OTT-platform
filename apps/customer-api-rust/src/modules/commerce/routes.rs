use laravel::http::middleware::Throttle;
use laravel::prelude::Router;

use crate::modules::commerce::handlers::commercial;

use super::handlers::{
    coupon_listing, customer_mobile_payments, customer_mobile_subscription_sync, customer_subscription,
    pay_per_view_catalog, pay_per_view_checkout, pay_per_view_verification, rented_content, subscription_cancellation,
    subscription_checkout, subscription_pricing, trial_eligibility, tvshow_plan_level,
};

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/pay-per-view-list", pay_per_view_catalog::index);
    route.get("/v3/rented-content-list", rented_content::index);
    route.get("/tvshows/{tvshow}/plan-level", tvshow_plan_level::show);
    route.get("/v3/subscription/plans", commercial::plans);
    route.get("/v3/user/subscription", customer_subscription::current);
    route.get("/user-subscription_histroy", customer_subscription::history);
    route.get("/plan-list", commercial::plans);
    route.post(
        "/save-subscription-details",
        customer_subscription::save_subscription_details,
    );
    route.post("/cancle-subscription", subscription_cancellation::cancel);
    route.post(
        "/save-payment-pay-per-view",
        customer_subscription::save_pay_per_view_details,
    );
    route.get("/coupon-list", coupon_listing::index);
    route.get("/v3/payment-methods", commercial::payment_methods);
    route.get("/payment-methods", commercial::payment_methods);
    route.post("/v3/coupon/validate", commercial::validate_coupon);
    route
        .post("/v3/mobile/payment-intent", customer_mobile_payments::create_intent)
        .middleware(Throttle::per_minute(10));
    route
        .post(
            "/v3/mobile/verify-payment-intent",
            customer_mobile_payments::verify_intent,
        )
        .middleware(Throttle::per_minute(10));
    route
        .post("/v3/subscription/trial-enrollment", commercial::create_trial_enrollment)
        .middleware(Throttle::per_minute(60));
    route
        .post("/v3/subscription/cancel", subscription_cancellation::cancel_current)
        .middleware(Throttle::per_minute(10));
    route
        .post("/v3/subscription/process-payment", subscription_checkout::process)
        .middleware(Throttle::per_minute(10));
    route
        .post(
            "/v3/subscription/verify-payment",
            pay_per_view_verification::verify_subscription,
        )
        .middleware(Throttle::per_minute(10));
    route
        .post(
            "/v3/user/subscription/sync-in-app-purchase",
            customer_mobile_subscription_sync::sync,
        )
        .middleware(Throttle::per_minute(10));
    route
        .get("/v3/subscription/trial-eligibility", trial_eligibility::show)
        .middleware(Throttle::per_minute(60));
    route
        .post("/v3/subscription/calculate-price", subscription_pricing::calculate)
        .middleware(Throttle::per_minute(60));
    route.post(
        "/v3/pay-per-view/calculate-price",
        commercial::calculate_pay_per_view_price,
    );
    route
        .post("/v3/pay-per-view/process-payment", pay_per_view_checkout::process)
        .middleware(Throttle::per_minute(10));
    route
        .post("/v3/pay-per-view/verify-payment", pay_per_view_verification::verify)
        .middleware(Throttle::per_minute(10));
}
