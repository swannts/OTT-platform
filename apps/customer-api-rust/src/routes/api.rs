use laravel::http::middleware::Throttle;
use laravel::prelude::*;

use crate::http::handlers::{
    analytics_batch, analytics_identity, banners, blogs, cast_crew, catalog, coming_soon, commercial, content_details,
    continue_watch, coupon_listing, customer_account, customer_account_delete, customer_ads, customer_billing,
    customer_device_sessions, customer_engagement, customer_invoices, customer_login, customer_marketing_consent,
    customer_mobile_payments, customer_mobile_subscription_sync, customer_notifications, customer_password_reset, customer_payment_status,
    customer_privacy_export, customer_privacy_requests, customer_profile_update, customer_profiles, customer_reminders, customer_security,
    customer_sessions, customer_social_login, customer_subscription, customer_tv_sessions, dashboard, episodes, faqs,
    genres, homepage, homepage_experiments, image_blurhash, live_tv, marketing, onboarding, pages,
    pay_per_view_catalog, pay_per_view_checkout, pay_per_view_verification, playback_diagnostics, playback_media,
    playback_sessions, purchase_checks, rented_content, reviews, search, search_history, short_drama, site_config,
    subscription_cancellation, subscription_checkout, subscription_pricing, trial_eligibility, tvshow_plan_level, videos, viewer_lists,
    visitor_analytics, watch_history, watchlist_mutations,
};
use crate::http::openapi;

pub fn routes(route: &mut Router) {
    route.get("/openapi.json", openapi::document);
    route.get("/docs", openapi::swagger_ui);
    route
        .post("/login", customer_login::login)
        .middleware(Throttle::per_minute(5));
    route
        .post("/register", customer_login::register)
        .middleware(Throttle::per_minute(10));
    route.post("/check-mobile-exists", customer_login::check_mobile_exists);
    route
        .post("/change-password", customer_login::change_password)
        .middleware(Throttle::per_minute(5));
    route
        .post("/forgot-password", customer_password_reset::send_link)
        .middleware(Throttle::per_minute(5));
    route
        .post("/social-login", customer_social_login::login)
        .middleware(Throttle::per_minute(10));
    route.get("/v3/movie-list", catalog::movies);
    route.get("/v3/tvshow-list", catalog::tv_shows);
    route.get("/v3/content-list", catalog::content_list);
    route.get("/v3/pay-per-view-list", pay_per_view_catalog::index);
    route.get("/v3/rented-content-list", rented_content::index);
    route.get("/v3/video-list", videos::index);
    route.get("/v3/banner-data", banners::index);
    route.get("/v3/coming-soon", coming_soon::index);
    // The Flutter client still requests this legacy unversioned route.
    route.get("/coming-soon", coming_soon::index);
    route.get("/v3/get-search-data", search::index);
    route.get("/v3/get-search", search::index);
    route.get("/get-rating", reviews::index);
    route.post("/save-rating", reviews::save);
    route.post("/delete-rating", reviews::delete);
    // Keep the customer web client's review endpoint names aligned with the
    // Flutter/Laravel rating routes while using the same owner-scoped handlers.
    route.post("/save-review", reviews::save);
    route.post("/delete-review", reviews::delete);
    route.post("/save-reminder", customer_reminders::save);
    route.post("/delete-reminder", customer_reminders::delete);
    route.post("/save-likes", customer_engagement::save_like);
    route.post("/save-entertainment-views", customer_engagement::save_view);
    route.post("/save-download", customer_engagement::save_download);
    route.post("/delete-download", customer_engagement::delete_download);
    route.get("/genre-list", genres::index);
    route.get("/castcrew-list", cast_crew::index);
    route.get("/v3/cast-details", cast_crew::show);
    route.get("/v3/episode-list", episodes::index);
    route.get("/v3/faqs", faqs::index);
    route.get("/faq-list", faqs::index);
    route.get("/v3/pages/{slug}", pages::show);
    route.get("/page-list", pages::index);
    route.get("/onboarding-data-list", onboarding::index);
    route.get("/v3/blogs", blogs::index);
    route.get("/v3/blogs/{slug}", blogs::show);
    route.get("/v3/blog-categories", blogs::categories);
    route.get("/v3/marketing/featured-collections", marketing::featured_collections);
    route.get("/v3/marketing/campaigns/{slug}", marketing::landing);
    route.get("/v3/branding", site_config::branding);
    route.get("/v3/seo-settings", site_config::seo_settings);
    route.get("/v3/app-configuration", site_config::app_configuration);
    route.get("/app-configuration", site_config::app_configuration);
    route.get("/v3/platform-runtime", site_config::runtime_config);
    route.get("/v3/homepage-config", homepage::show);
    route.get("/v3/homepage/experiment", homepage_experiments::show);
    route.get("/v3/image-blurhash", image_blurhash::show);
    route.get("/short-drama-config", short_drama::show);
    route.get("/v3/content-details", content_details::show);
    route.get("/v3/dashboard-detail", dashboard::detail);
    route.get("/v3/dashboard-detail-data", dashboard::detail_data);
    route.get("/v3/livetv-dashboard", live_tv::dashboard);
    route.get("/v3/channel-list", live_tv::channel_list);
    route.get("/v3/watch-list", viewer_lists::watch_list);
    route.post("/save-watchlist", watchlist_mutations::save);
    route.post("/delete-watchlist", watchlist_mutations::delete);
    route.post("/save-watch-content", watch_history::store);
    route.post("/save-continuewatch", continue_watch::store);
    route.post("/delete-continuewatch", continue_watch::destroy);
    route.get("/v3/continuewatch-list", continue_watch::index);
    route.get("/v3/profile-details", customer_account::profile_details);
    route
        .post("/playback/sessions/{session_id}/end", playback_sessions::end)
        .middleware(Throttle::per_minute(30));
    route
        .post("/v3/playback/sessions/{session_id}/end", playback_sessions::end)
        .middleware(Throttle::per_minute(30));
    route
        .post(
            "/v3/playback/sessions/{session_id}/heartbeat",
            playback_sessions::heartbeat,
        )
        .middleware(Throttle::per_minute(120));
    route.post("/start-date", playback_sessions::start_ppv_window);
    route
        .post("/v3/playback/details", playback_sessions::details)
        .middleware(Throttle::per_minute(30));
    route.get("/v3/playback/bunny-manifest/{asset_id}", playback_media::bunny_manifest);
    route.get("/v3/playback/media/{asset_id}/{*file}", playback_media::show);
    route.get("/check-movie-purchase", purchase_checks::check_movie);
    route.get("/check-episode-purchase", purchase_checks::check_episode);
    route
        .post("/v3/playback/diagnostics", playback_diagnostics::store)
        .middleware(Throttle::per_minute(30));
    route.post("/save-search", search_history::save);
    route.get("/delete-search", search_history::delete);
    route.get("/user-profile-list", customer_profiles::index);
    route.get("/account-setting", customer_account::show);
    route.post("/update-profile", customer_profile_update::update);
    // Keep the existing web client's GET call native while the legacy PHP API
    // transitions to the same account-scoped deletion handler.
    route.get("/delete-account", customer_account_delete::delete);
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
    route.get("/search-list", search_history::index);
    route.get("/v3/search-list", search_history::index);
    route.get("/popular-search-list", search_history::popular);
    route.get("/v3/popular-search-list", search_history::popular);
    route.get("/notification-count", customer_notifications::unread_count);
    route.post("/notification-mark-all-read", customer_notifications::mark_all_read);
    route.post("/notification/{id}/mark-read", customer_notifications::mark_read);
    route.post("/v3/delete-notification", customer_notifications::delete);
    route.get("/notification-list", customer_notifications::index);
    route.get("/channel-list", live_tv::channel_list);
    route.get("/v3/livetv-details", live_tv::show);
    route.get("/livetv-details", live_tv::show);
    route.get("/live-tv/schedules", live_tv::schedules);
    route.get("/v3/live-tv/schedules", live_tv::schedules);
    route.get("/tvshows/{tvshow}/plan-level", tvshow_plan_level::show);
    route.get("/v3/subscription/plans", commercial::plans);
    route.get("/v3/user/subscription", customer_subscription::current);
    route.get("/user-subscription_histroy", customer_subscription::history);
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
    route.get("/me/privacy-requests", customer_privacy_requests::index);
    route.get(
        "/me/privacy-requests/{request_id}/export",
        customer_privacy_export::download,
    );
    route
        .post("/me/privacy-requests", customer_privacy_requests::store)
        .middleware(Throttle::per_minute(5));
    route.get("/me/marketing-consents", customer_marketing_consent::show);
    route.put("/me/marketing-consents", customer_marketing_consent::update);
    route.get(
        "/marketing/unsubscribe/{token}",
        customer_marketing_consent::unsubscribe_prompt,
    );
    route.post(
        "/marketing/unsubscribe/{token}",
        customer_marketing_consent::unsubscribe,
    );
    route.get("/marketing/open/{token}", customer_marketing_consent::track_open);
    route.get("/marketing/click/{token}", customer_marketing_consent::track_click);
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
        .post("/v3/subscription/verify-payment", pay_per_view_verification::verify_subscription)
        .middleware(Throttle::per_minute(10));
    route
        .post("/v3/user/subscription/sync-in-app-purchase", customer_mobile_subscription_sync::sync)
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
    route.get("/v3/ads/display", customer_ads::display);
    route
        .post("/v3/ads/events", customer_ads::event)
        .middleware(Throttle::per_minute(120));
    route
        .post("/v3/analytics/anonymous-identity", analytics_identity::issue)
        .middleware(Throttle::per_minute(30));
    route
        .post("/v3/analytics/events", visitor_analytics::store)
        .middleware(Throttle::per_minute(120));
    route
        .post("/v3/analytics/events/batch", analytics_batch::store)
        .middleware(Throttle::per_minute(120));

    route.get("/version", async || {
        Json(serde_json::json!({
            "service": "customer-api-rust",
            "framework": laravel::VERSION,
        }))
    });
}
