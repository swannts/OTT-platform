use laravel::http::middleware::Throttle;
use laravel::prelude::Router;

use super::handlers::{customer_billing, customer_invoices, customer_payment_status};

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/user/billing-history", customer_billing::history);
    route.get(
        "/v3/payments/sslcommerz/status/{tran_id}",
        customer_payment_status::show,
    );
    route.get("/download-invoice/{id}", customer_invoices::subscription);
    route.get(
        "/download-payment-invoice/{id}",
        customer_invoices::subscription_payment,
    );
    route.get("/pay-per-view-invoice/{id}", customer_invoices::pay_per_view);
    route
        .get("/transaction-history", customer_billing::rental_history)
        .middleware(Throttle::per_minute(60));
}
