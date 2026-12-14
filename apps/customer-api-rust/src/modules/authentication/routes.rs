use laravel::http::middleware::Throttle;
use laravel::prelude::Router;

use super::{login, password_reset, social_login};

pub(crate) fn routes(route: &mut Router) {
    route
        .post("/login", login::login)
        .middleware(Throttle::per_minute(5));
    route
        .post("/register", login::register)
        .middleware(Throttle::per_minute(10));
    route.post("/check-mobile-exists", login::check_mobile_exists);
    route
        .post("/change-password", login::change_password)
        .middleware(Throttle::per_minute(5));
    route
        .post("/forgot-password", password_reset::send_link)
        .middleware(Throttle::per_minute(5));
    route
        .post("/social-login", social_login::login)
        .middleware(Throttle::per_minute(10));
}
