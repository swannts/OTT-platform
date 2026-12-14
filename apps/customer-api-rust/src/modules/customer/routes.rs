use laravel::http::middleware::Throttle;
use laravel::prelude::Router;

use crate::http::handlers::{
    customer_account, customer_account_delete, customer_device_sessions, customer_profile_update,
    customer_profiles, customer_security, customer_sessions, customer_tv_sessions,
};

pub(crate) fn routes(route: &mut Router) {
    route.get("/v3/profile-details", customer_account::profile_details);
    route.get("/user-profile-list", customer_profiles::index);
    route.get("/account-setting", customer_account::show);
    route.post("/update-profile", customer_profile_update::update);
    route.post("/delete-account", customer_account_delete::delete);
    route.post("/change-pin", customer_security::change_pin);
    route
        .get("/send-otp", customer_security::send_otp)
        .middleware(Throttle::per_minute(1));
    route
        .post("/verify-pin", customer_security::verify_pin)
        .middleware(Throttle::per_minute(5));
    route
        .post("/verify-otp", customer_security::verify_otp)
        .middleware(Throttle::per_minute(5));
    route.post("/update-parental-lock", customer_security::update_parental_lock);
    route
        .get("/tv/initiate-session", customer_tv_sessions::initiate)
        .middleware(Throttle::per_minute(30));
    route
        .post("/tv/confrim-session", customer_tv_sessions::confirm)
        .middleware(Throttle::per_minute(30));
    route
        .post("/tv/check-session", customer_tv_sessions::check)
        .middleware(Throttle::per_minute(30));
    route
        .post("/web-qr-scan", customer_tv_sessions::scan_qr)
        .middleware(Throttle::per_minute(60));
    route.get("/logout", customer_sessions::logout);
    route.get("/device-logout", customer_sessions::device_logout);
    route.get("/logout-all", customer_sessions::logout_all);
    route
        .post("/device-sessions/revoke", customer_device_sessions::revoke)
        .middleware(Throttle::per_minute(5));
    route
        .post("/device-sessions/revoke-all", customer_device_sessions::revoke_all)
        .middleware(Throttle::per_minute(5));
    route.get("/get-userprofile/{profile_id}", customer_profiles::show);
    route.post("/save-userprofile", customer_profiles::save);
    route.post("/select-userprofile/{profile_id}", customer_profiles::select);
    route.post("/delete-userprofile", customer_profiles::delete);
}
