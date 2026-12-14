use laravel::testing::prelude::*;

#[laravel::test]
async fn the_api_reports_laravels_version(app: Application) {
    app.get("/api/version").await.assert_ok().assert_json(json!({
        "service": "customer-api-rust",
        "framework": laravel::VERSION,
    }));
}

#[laravel::test]
async fn the_service_exposes_a_health_endpoint(app: Application) {
    app.get("/up").await.assert_ok();
}

#[laravel::test]
async fn native_login_validates_credentials_before_database_access(app: Application) {
    app.post("/api/login")
        .json(json!({ "email": "", "password": "" }))
        .await
        .assert_status(422)
        .assert_json(json!({
            "status": false,
            "message": "The email field is required and must be valid.",
            "code": 422,
        }));
}

#[laravel::test]
async fn native_registration_validates_required_fields_before_database_access(app: Application) {
    app.post("/api/register")
        .json(json!({ "first_name": "", "last_name": "", "email": "bad", "mobile": "", "password": "short" }))
        .await
        .assert_status(422)
        .assert_json(json!({
            "status": false,
            "message": "The first name field is required.",
            "code": 422,
        }));
}

#[laravel::test]
async fn native_mobile_existence_check_preserves_empty_mobile_response_without_database_access(app: Application) {
    app.post("/api/check-mobile-exists")
        .json(json!({ "mobile": " " }))
        .await
        .assert_ok()
        .assert_json(json!({
            "status": false,
            "message": "Mobile number is required",
        }));
}

#[laravel::test]
async fn native_password_change_requires_a_server_authenticated_device(app: Application) {
    app.post("/api/change-password")
        .json(json!({ "old_password": "old-value", "new_password": "new-value-123" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_ad_event_validates_required_fields_before_database_access(app: Application) {
    app.post("/api/v3/ads/events")
        .json(json!({ "event_type": "invalid" }))
        .await
        .assert_status(422)
        .assert_json(json!({
            "message": "The advertisement event fields are invalid."
        }));
}

#[laravel::test]
async fn visitor_analytics_rejects_invalid_event_before_database_access(app: Application) {
    app.post("/api/v3/analytics/events")
        .json(json!({ "event_id": "invalid", "visitor_id": "invalid", "event_name": "unknown" }))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn visitor_analytics_requires_authorized_playback_context_fields(app: Application) {
    app.post("/api/v3/analytics/events")
        .json(json!({
            "event_id": "550e8400-e29b-41d4-a716-446655440000",
            "visitor_id": "550e8400-e29b-41d4-a716-446655440001",
            "event_name": "playback_started"
        }))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn analytics_batch_validates_event_envelope_before_database_access(app: Application) {
    app.post("/api/v3/analytics/events/batch")
        .json(json!({ "events": [] }))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn analytics_batch_honors_explicit_analytics_consent_denial_without_event_storage(app: Application) {
    app.post("/api/v3/analytics/events/batch")
        .json(json!({
            "analytics_consent": false,
            "events": [{
                "event_id": "550e8400-e29b-41d4-a716-446655440000",
                "event_category": "search",
                "event_type": "search_performed",
                "occurred_at": "2026-12-14T12:00:00Z",
                "viewer_key": "anonymous-key"
            }]
        }))
        .await
        .assert_status(202)
        .assert_json(json!({ "data": { "accepted": 0, "deduplicated": 0, "rejected": 1, "consent_blocked": true } }));
}

#[laravel::test]
async fn native_pay_per_view_price_validates_required_input_before_database_access(app: Application) {
    app.post("/api/v3/pay-per-view/calculate-price")
        .json(json!({}))
        .await
        .assert_status(422)
        .assert_json(json!({
            "status": false,
            "message": "The movie id field is required and must be a valid content ID.",
            "errors": { "movie_id": ["The movie id field is required and must be a valid content ID."] },
            "code": 422,
        }));
}

#[laravel::test]
async fn native_pay_per_view_checkout_requires_customer_authentication(app: Application) {
    app.post("/api/v3/pay-per-view/process-payment")
        .json(json!({ "movie_id": 1, "type": "movie", "payment_method": "sslcommerz" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_pay_per_view_verification_requires_customer_authentication(app: Application) {
    app.post("/api/v3/pay-per-view/verify-payment")
        .json(json!({ "gateway": "sslcommerz", "tran_id": "SSLCZ-test" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_coupon_validation_requires_a_code_before_database_access(app: Application) {
    app.post("/api/v3/coupon/validate")
        .json(json!({}))
        .await
        .assert_status(422)
        .assert_json(json!({
            "status": false,
            "message": "The coupon code field is required.",
            "errors": { "coupon_code": ["The coupon code field is required."] },
            "code": 422,
        }));
}

#[laravel::test]
async fn native_coupon_listing_requires_customer_authentication(app: Application) {
    app.get("/api/coupon-list").await.assert_status(401);
}

#[laravel::test]
async fn native_trial_enrollment_requires_authentication_before_returning_disabled_flow(app: Application) {
    app.post("/api/v3/subscription/trial-enrollment")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_trial_eligibility_requires_authentication_before_reading_plan(app: Application) {
    app.get("/api/v3/subscription/trial-eligibility?plan_id=1")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_subscription_price_calculation_validates_required_plan_before_database_access(app: Application) {
    app.post("/api/v3/subscription/calculate-price")
        .json(json!({}))
        .await
        .assert_status(422)
        .assert_json(json!({
            "status": false,
            "message": "The plan id field is required.",
            "errors": { "plan_id": ["The plan id field is required."] },
            "code": 422,
        }));
}

#[laravel::test]
async fn native_current_subscription_requires_customer_authentication(app: Application) {
    app.get("/api/v3/user/subscription")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn legacy_subscription_recording_endpoint_requires_customer_authentication(app: Application) {
    app.post("/api/save-subscription-details")
        .json(json!({}))
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn legacy_ppv_recording_endpoint_returns_gone_without_accepting_client_payments(app: Application) {
    app.post("/api/save-payment-pay-per-view")
        .json(json!({ "price": 1, "payment_id": "untrusted" }))
        .await
        .assert_status(410)
        .assert_json(json!({
            "status": false,
            "message": "Direct client payment recording is no longer supported."
        }));
}

#[laravel::test]
async fn native_billing_history_requires_customer_authentication(app: Application) {
    app.get("/api/v3/user/billing-history")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_invoice_routes_require_customer_authentication(app: Application) {
    app.get("/api/download-invoice/1").await.assert_status(401);
    app.get("/api/download-payment-invoice/1").await.assert_status(401);
    app.get("/api/pay-per-view-invoice/1").await.assert_status(401);
}

#[laravel::test]
async fn native_sslcommerz_transaction_status_requires_customer_authentication(app: Application) {
    app.get("/api/v3/payments/sslcommerz/status/SSLCZ-test")
        .await
        .assert_status(401)
        .assert_json(json!({
            "message": "Unauthenticated."
        }));
}

#[laravel::test]
async fn native_flutter_rental_history_requires_a_registered_customer_device(app: Application) {
    app.get("/api/transaction-history?page=1&per_page=10")
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_flutter_rented_content_requires_customer_authentication(app: Application) {
    app.get("/api/v3/rented-content-list").await.assert_status(401);
}

#[laravel::test]
async fn native_flutter_subscription_history_requires_customer_authentication(app: Application) {
    app.get("/api/user-subscription_histroy")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_flutter_subscription_cancellation_requires_customer_authentication(app: Application) {
    app.post("/api/cancle-subscription")
        .json(json!({ "id": 123, "user_id": 456 }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_web_subscription_cancellation_requires_customer_authentication(app: Application) {
    app.post("/api/v3/subscription/cancel").await.assert_status(401);
}

#[laravel::test]
async fn native_subscription_checkout_requires_customer_authentication(app: Application) {
    app.post("/api/v3/subscription/process-payment")
        .json(json!({"plan_id":1,"payment_method":"sslcommerz"}))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_subscription_payment_verification_requires_customer_authentication(app: Application) {
    app.post("/api/v3/subscription/verify-payment")
        .json(json!({"gateway":"sslcommerz","tran_id":"SSLCZ-test"}))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_in_app_subscription_sync_requires_customer_authentication(app: Application) {
    app.post("/api/v3/user/subscription/sync-in-app-purchase")
        .json(json!({}))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_privacy_request_endpoints_require_customer_authentication(app: Application) {
    app.get("/api/me/privacy-requests").await.assert_status(401);
    app.get("/api/me/privacy-requests/14772480-b7bb-46a7-b8cb-172311fc06b7/export")
        .await
        .assert_status(401);
    app.post("/api/me/privacy-requests")
        .json(json!({ "request_type": "account_deletion" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_marketing_consent_endpoints_require_customer_authentication(app: Application) {
    app.get("/api/me/marketing-consents").await.assert_status(401);
    app.put("/api/me/marketing-consents")
        .json(json!({ "channel": "email", "consented": true }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_marketing_unsubscribe_rejects_invalid_tokens_before_database_access(app: Application) {
    app.get("/api/marketing/unsubscribe/not-a-token")
        .await
        .assert_status(404);
    app.post("/api/marketing/unsubscribe/not-a-token")
        .await
        .assert_status(404);
    app.get("/api/marketing/open/not-a-token").await.assert_status(404);
    app.get("/api/marketing/click/not-a-token").await.assert_status(404);
}

#[laravel::test]
async fn unknown_customer_api_routes_return_not_found(app: Application) {
    app.get("/api/not-a-customer-route").await.assert_status(404);
}

#[laravel::test]
async fn native_watch_list_requires_a_server_authenticated_customer(app: Application) {
    app.get("/api/v3/watch-list")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_watchlist_mutations_require_a_server_authenticated_customer(app: Application) {
    app.post("/api/save-watchlist")
        .json(json!({ "entertainment_id": "0194a91b-2fe4-7d1c-a152-1ed811872153", "type": "movie" }))
        .await
        .assert_status(401);
    app.post("/api/delete-watchlist")
        .json(json!({ "id": "12", "is_ajax": 1 }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_completed_watch_history_requires_a_server_authenticated_customer(app: Application) {
    app.post("/api/save-watch-content")
        .json(json!({ "entertainment_id": "0194a91b-2fe4-7d1c-a152-1ed811872153", "entertainment_type": "movie" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_continue_watch_routes_require_a_server_authenticated_customer(app: Application) {
    app.get("/api/v3/continuewatch-list?user_id=1").await.assert_status(401);
    app.post("/api/save-continuewatch")
        .json(json!({ "entertainment_id": "0194a91b-2fe4-7d1c-a152-1ed811872153", "entertainment_type": "movie" }))
        .await
        .assert_status(401);
    app.post("/api/delete-continuewatch?id=1").await.assert_status(401);
}

#[laravel::test]
async fn native_profile_list_requires_a_server_authenticated_customer(app: Application) {
    app.get("/api/user-profile-list?user_id=1")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_logout_requires_a_server_authenticated_device(app: Application) {
    app.get("/api/logout").await.assert_status(401).assert_json(json!({
        "status": false,
        "message": "Unauthenticated.",
        "code": 401,
    }));
}

#[laravel::test]
async fn native_device_logout_and_logout_all_require_authentication(app: Application) {
    app.get("/api/device-logout?id=1").await.assert_status(401);
    app.get("/api/logout-all").await.assert_status(401);
}

#[laravel::test]
async fn native_device_session_revocation_requires_authentication(app: Application) {
    app.post("/api/device-sessions/revoke")
        .json(json!({ "device_id": 1 }))
        .await
        .assert_status(401);
    app.post("/api/device-sessions/revoke-all").await.assert_status(401);
}

#[laravel::test]
async fn native_account_settings_require_a_server_authenticated_device(app: Application) {
    app.get("/api/account-setting")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_profile_details_require_a_server_authenticated_device(app: Application) {
    app.get("/api/v3/profile-details")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_account_deletion_requires_a_server_authenticated_device(app: Application) {
    app.get("/api/delete-account").await.assert_status(405);
    app.post("/api/delete-account").await.assert_status(401);
}

#[laravel::test]
async fn native_profile_update_requires_a_server_authenticated_device(app: Application) {
    app.post("/api/update-profile")
        .json(json!({ "email": "user@example.org", "mobile": "123456789", "date_of_birth": "2000-01-01" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_customer_security_mutations_require_a_server_authenticated_device(app: Application) {
    app.get("/api/send-otp?user_id=999").await.assert_status(401);
    app.post("/api/change-pin")
        .json(json!({ "pin": "1234", "confirm_pin": "1234" }))
        .await
        .assert_status(401);
    app.post("/api/update-parental-lock")
        .json(json!({ "is_parental_lock_enable": 1 }))
        .await
        .assert_status(401);
    app.post("/api/verify-pin")
        .json(json!({ "pin": "1234" }))
        .await
        .assert_status(401);
    app.post("/api/verify-otp")
        .json(json!({ "otp": "1234" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_tv_pairing_confirmation_requires_a_server_authenticated_device(app: Application) {
    app.post("/api/tv/confrim-session")
        .json(json!({ "session_id": "c5506c20-8db0-4bf8-9f60-3ce87f09d118" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_flutter_qr_scan_requires_a_registered_customer_device(app: Application) {
    app.post("/api/web-qr-scan")
        .json(json!({
            "session_id": "c5506c20-8db0-4bf8-9f60-3ce87f09d118",
            "type": "television"
        }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_tv_pairing_polling_validates_the_uuid_before_database_access(app: Application) {
    app.post("/api/tv/check-session")
        .json(json!({ "session_id": "not-a-uuid" }))
        .await
        .assert_status(422);
}

#[laravel::test]
async fn native_review_mutations_require_a_server_authenticated_device(app: Application) {
    app.post("/api/save-rating")
        .json(json!({ "entertainment_id": 1, "rating": 5, "review": "Good" }))
        .await
        .assert_status(401);
    app.post("/api/delete-rating")
        .json(json!({ "id": 1 }))
        .await
        .assert_status(401);
    app.post("/api/save-review")
        .json(json!({ "entertainment_id": 1, "rating": 5, "review": "Good" }))
        .await
        .assert_status(401);
    app.post("/api/delete-review")
        .json(json!({ "id": 1 }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_playback_heartbeat_requires_a_registered_customer_device(app: Application) {
    app.post("/api/v3/playback/sessions/00000000-0000-4000-8000-000000000001/heartbeat")
        .json(json!({ "format": "hls" }))
        .await
        .assert_status(401);
    app.post("/api/v3/playback/sessions/00000000-0000-4000-8000-000000000001/end")
        .json(json!({}))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_playback_details_requires_a_registered_customer_device(app: Application) {
    app.post("/api/v3/playback/details")
        .json(json!({ "id": "1", "type": "movie", "profile_id": 1 }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_playback_media_rejects_an_invalid_signature_before_accessing_storage(app: Application) {
    app.get("/api/v3/playback/media/1/master.m3u8?expires=1797100200&sessionId=00000000-0000-4000-8000-000000000001&signature=deadbeef")
        .await
        .assert_status(403);
}

#[laravel::test]
async fn native_bunny_manifest_rejects_an_invalid_signature_before_accessing_database(app: Application) {
    app.get("/api/v3/playback/bunny-manifest/1?expires=1797100200&sessionId=00000000-0000-4000-8000-000000000001&signature=deadbeef")
        .await
        .assert_status(403);
}

#[laravel::test]
async fn native_mobile_card_payment_endpoints_require_customer_authentication(app: Application) {
    app.post("/api/v3/mobile/payment-intent")
        .json(json!({ "purchase_type": "subscription", "plan_id": 1 }))
        .await
        .assert_status(401);
    app.post("/api/v3/mobile/verify-payment-intent")
        .json(json!({ "payment_intent_id": "pi_disabled" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_reminder_mutations_require_a_server_authenticated_device(app: Application) {
    app.post("/api/save-reminder")
        .json(json!({ "entertainment_id": 1, "is_remind": 1, "release_date": "2026-12-30" }))
        .await
        .assert_status(401);
    app.post("/api/delete-reminder")
        .json(json!({ "id": 1 }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_engagement_mutations_require_a_server_authenticated_device(app: Application) {
    app.post("/api/save-likes")
        .json(json!({ "entertainment_id": 1, "is_like": 1, "type": "movie" }))
        .await
        .assert_status(401);
    app.post("/api/save-entertainment-views")
        .json(json!({ "entertainment_id": 1, "entertainment_type": "movie" }))
        .await
        .assert_status(401);
    app.post("/api/save-download")
        .json(json!({ "entertainment_id": 1, "entertainment_type": "movie" }))
        .await
        .assert_status(401);
    app.post("/api/delete-download")
        .json(json!({ "id": 1 }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_profile_delete_requires_a_server_authenticated_customer(app: Application) {
    app.post("/api/delete-userprofile")
        .json(json!({ "profile_id": 1 }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_profile_detail_requires_a_server_authenticated_customer(app: Application) {
    app.get("/api/get-userprofile/1").await.assert_status(401);
}

#[laravel::test]
async fn native_profile_save_requires_a_server_authenticated_customer(app: Application) {
    app.post("/api/save-userprofile")
        .json(json!({ "name": "Amina" }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_profile_selection_requires_a_server_authenticated_device(app: Application) {
    app.post("/api/select-userprofile/1")
        .json(json!({ "pin": ["1", "2", "3", "4"] }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_search_history_mutations_require_a_server_authenticated_customer(app: Application) {
    app.get("/api/search-list?user_id=1&profile_id=1")
        .await
        .assert_status(401);
    app.get("/api/popular-search-list?per_page=5").await.assert_status(401);
    app.post("/api/save-search")
        .json(json!({ "search_query": "Seerah", "profile_id": 1 }))
        .await
        .assert_status(401);
    app.get("/api/delete-search?type=clear_all&profile_id=1")
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_v3_search_history_routes_require_a_registered_customer_device(app: Application) {
    app.get("/api/v3/search-list").await.assert_status(401);
    app.get("/api/v3/popular-search-list").await.assert_status(401);
}

#[laravel::test]
async fn native_playback_session_end_requires_a_server_authenticated_device(app: Application) {
    app.post("/api/playback/sessions/0194a91b-2fe4-7d1c-a152-1ed811872153/end")
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_ppv_window_start_requires_customer_authentication(app: Application) {
    app.post("/api/start-date")
        .json(json!({
            "entertainment_id": "42",
            "entertainment_type": "movie",
            "user_id": 999,
        }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_ppv_purchase_checks_keep_the_legacy_unauthenticated_response(app: Application) {
    app.get("/api/check-movie-purchase?movie_id=42")
        .await
        .assert_status(200)
        .assert_json(json!({
            "status": false,
            "message": "User not authenticated",
            "is_purchased": false
        }));
    app.get("/api/check-episode-purchase?episode_id=42")
        .await
        .assert_status(200)
        .assert_json(json!({
            "status": false,
            "message": "User not authenticated",
            "is_purchased": false
        }));
}

#[laravel::test]
async fn native_ppv_catalog_validates_pagination_before_database_access(app: Application) {
    app.get("/api/v3/pay-per-view-list?page=0")
        .await
        .assert_status(422)
        .assert_json(json!({ "status": false, "message": "Invalid page parameter" }));
    app.get("/api/v3/pay-per-view-list?per_page=not-a-number")
        .await
        .assert_status(422)
        .assert_json(json!({ "status": false, "message": "Invalid per_page parameter" }));
}

#[laravel::test]
async fn native_playback_diagnostics_require_a_server_authenticated_device(app: Application) {
    app.post("/api/v3/playback/diagnostics")
        .json(json!({
            "session_id": "0194a91b-2fe4-7d1c-a152-1ed811872153",
            "event_type": "started"
        }))
        .await
        .assert_status(401);
}

#[laravel::test]
async fn native_notification_count_requires_a_server_authenticated_customer(app: Application) {
    app.get("/api/notification-count?user_id=1")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_notification_list_requires_a_server_authenticated_customer(app: Application) {
    app.get("/api/notification-list?user_id=1")
        .await
        .assert_status(401)
        .assert_json(json!({
            "status": false,
            "message": "Unauthenticated.",
            "code": 401,
        }));
}

#[laravel::test]
async fn native_notification_actions_require_a_server_authenticated_customer(app: Application) {
    app.post("/api/notification-mark-all-read").await.assert_status(401);
    app.post("/api/notification/test-id/mark-read").await.assert_status(401);
    app.post("/api/v3/delete-notification?id=test-id")
        .await
        .assert_status(401);
}

#[laravel::test]
async fn blurhash_requires_a_public_storage_image_url(app: Application) {
    app.get("/api/v3/image-blurhash")
        .await
        .assert_status(404)
        .assert_json(json!({
            "message": "Only public storage images are supported.",
        }));
}

#[laravel::test]
async fn forgot_password_rejects_invalid_email_without_database_access(app: Application) {
    app.post("/api/forgot-password")
        .json(json!({"email":"not-an-email"}))
        .await
        .assert_status(422)
        .assert_json_path("status", false);
}

#[laravel::test]
async fn social_login_requires_a_firebase_identity_token(app: Application) {
    app.post("/api/social-login")
        .json(json!({"login_type":"google","email":"customer@example.com"}))
        .await
        .assert_status(422)
        .assert_json_path("status", false);
}

#[laravel::test]
async fn short_drama_config_is_disabled_when_php_addon_is_unavailable(app: Application) {
    app.get("/api/short-drama-config").await.assert_ok().assert_json(json!({
        "status": true,
        "message": "Short Drama config loaded",
        "data": {
            "feature_name": "Shorts",
            "feature_icon": null,
            "is_active": false,
        },
    }));
}

#[laravel::test]
async fn the_openapi_document_and_swagger_ui_are_available(app: Application) {
    app.get("/api/openapi.json")
        .await
        .assert_ok()
        .assert_json_path("openapi", "3.1.0")
        .assert_json_path(
            "paths./api/login.post.summary",
            "Authenticate a customer and create a device-bound Sanctum session",
        )
        .assert_json_path(
            "paths./api/register.post.summary",
            "Register a customer and create the initial profile and device session",
        )
        .assert_json_path(
            "paths./api/check-mobile-exists.post.summary",
            "Check whether a mobile number has a customer account",
        )
        .assert_json_path(
            "paths./api/change-password.post.summary",
            "Change the authenticated customer's password and rotate the current device token",
        )
        .assert_json_path(
            "paths./api/send-otp.get.summary",
            "Send a parental-control OTP to the authenticated customer's email",
        )
        .assert_json_path(
            "paths./api/forgot-password.post.summary",
            "Send a customer a PHP-compatible password reset link",
        )
        .assert_json_path(
            "paths./api/social-login.post.summary",
            "Sign in with a Firebase-verified Google, Apple, or phone account",
        )
        .assert_json_path(
            "paths./api/delete-account.post.summary",
            "Permanently delete the authenticated customer account",
        )
        .assert_json_path(
            "paths./api/app-configuration.get.summary",
            "Get legacy Flutter app configuration",
        )
        .assert_json_path(
            "paths./api/payment-methods.get.summary",
            "Get Flutter SSLCOMMERZ payment gateway availability",
        )
        .assert_json_path(
            "paths./api/v3/subscription/verify-payment.post.summary",
            "Verify an authenticated customer's SSLCOMMERZ subscription payment",
        )
        .assert_json_path(
            "paths./api/v3/user/subscription/sync-in-app-purchase.post.summary",
            "Synchronize the authenticated customer's app-store subscription",
        )
        .assert_json_path(
            "paths./api/user-subscription_histroy.get.summary",
            "Get the authenticated Flutter customer's subscription history",
        )
        .assert_json_path(
            "paths./api/save-payment-pay-per-view.post.summary",
            "Reject deprecated client-recorded PPV payments",
        )
        .assert_json_path(
            "paths./api/transaction-history.get.summary",
            "Get authenticated Flutter customer's pay-per-view rental history",
        )
        .assert_json_path(
            "paths./api/v3/ads/display.get.summary",
            "Get eligible display ad campaigns",
        )
        .assert_json_path("paths./api/v3/movie-list.get.summary", "List published movies")
        .assert_json_path(
            "paths./api/short-drama-config.get.summary",
            "Get mobile short-drama feature configuration",
        )
        .assert_json_path(
            "paths./api/v3/content-list.get.summary",
            "List public catalog content with filters",
        )
        .assert_json_path(
            "paths./api/v3/watch-list.get.summary",
            "List published content saved to the authenticated viewer profile",
        )
        .assert_json_path(
            "paths./api/v3/profile-details.get.summary",
            "Get the authenticated customer's profile details and viewing profiles",
        )
        .assert_json_path(
            "paths./api/save-watchlist.post.summary",
            "Add published content to the active viewer profile watchlist",
        )
        .assert_json_path(
            "paths./api/delete-watchlist.post.summary",
            "Remove content from the active viewer profile watchlist",
        )
        .assert_json_path(
            "paths./api/save-watch-content.post.summary",
            "Record completed content for the active viewer profile",
        )
        .assert_json_path(
            "paths./api/save-continuewatch.post.summary",
            "Save playback progress for the active viewer profile",
        )
        .assert_json_path(
            "paths./api/delete-continuewatch.post.summary",
            "Remove continue-watching progress from the active profile",
        )
        .assert_json_path(
            "paths./api/v3/continuewatch-list.get.summary",
            "List published continue-watching items for the active profile",
        )
        .assert_json_path(
            "paths./api/user-profile-list.get.summary",
            "List profiles belonging to the authenticated customer",
        )
        .assert_json_path(
            "paths./api/delete-userprofile.post.summary",
            "Delete a profile owned by the authenticated customer",
        )
        .assert_json_path(
            "paths./api/get-userprofile/{profile_id}.get.summary",
            "Get a profile owned by the authenticated customer",
        )
        .assert_json_path(
            "paths./api/save-userprofile.post.summary",
            "Create or update an authenticated customer's profile",
        )
        .assert_json_path(
            "paths./api/select-userprofile/{profile_id}.post.summary",
            "Select a customer profile for the current device",
        )
        .assert_json_path(
            "paths./api/save-search.post.summary",
            "Save a search for the active viewer profile",
        )
        .assert_json_path(
            "paths./api/search-list.get.summary",
            "List search history for the active viewer profile",
        )
        .assert_json_path(
            "paths./api/popular-search-list.get.summary",
            "List the most frequently searched published titles",
        )
        .assert_json_path(
            "paths./api/v3/search-list.get.summary",
            "List search history for the active viewer profile (v3)",
        )
        .assert_json_path(
            "paths./api/v3/popular-search-list.get.summary",
            "List popular titles for Flutter v3",
        )
        .assert_json_path(
            "paths./api/delete-search.get.summary",
            "Delete one or all search history entries from the active profile",
        )
        .assert_json_path("paths./api/logout.get.summary", "Log out the current customer device")
        .assert_json_path(
            "paths./api/device-logout.get.summary",
            "Log out a selected customer device",
        )
        .assert_json_path("paths./api/logout-all.get.summary", "Log out all customer devices")
        .assert_json_path(
            "paths./api/account-setting.get.summary",
            "Get customer account and device settings",
        )
        .assert_json_path(
            "paths./api/device-sessions/revoke.post.summary",
            "Revoke one customer device session",
        )
        .assert_json_path(
            "paths./api/device-sessions/revoke-all.post.summary",
            "Revoke all customer device sessions",
        )
        .assert_json_path(
            "paths./api/tv/initiate-session.get.summary",
            "Create a short-lived TV pairing session",
        )
        .assert_json_path(
            "paths./api/web-qr-scan.post.summary",
            "Link a web QR login or confirm a TV login from Flutter",
        )
        .assert_json_path(
            "paths./api/tv/confrim-session.post.summary",
            "Confirm a TV pairing session from an authenticated customer device",
        )
        .assert_json_path(
            "paths./api/tv/check-session.post.summary",
            "Poll for TV pairing confirmation and issue a device-bound customer token once",
        )
        .assert_json_path(
            "paths./api/marketing/unsubscribe/{token}.post.summary",
            "Unsubscribe from marketing email",
        )
        .assert_json_path(
            "paths./api/marketing/open/{token}.get.summary",
            "Record an email campaign open",
        )
        .assert_json_path(
            "paths./api/marketing/click/{token}.get.summary",
            "Record a campaign click and redirect to its destination",
        )
        .assert_json_path(
            "paths./api/v3/subscription/cancel.post.summary",
            "Schedule cancellation of the authenticated customer's active subscription",
        )
        .assert_json_path(
            "paths./api/tvshows/{tvshow}/plan-level.get.summary",
            "Get a TV show's subscription plan level",
        )
        .assert_json_path("paths./api/coupon-list.get.summary", "List active customer coupons")
        .assert_json_path(
            "paths./api/playback/sessions/{session_id}/end.post.summary",
            "End a playback session owned by the authenticated device",
        )
        .assert_json_path(
            "paths./api/v3/playback/details.post.summary",
            "Authorize and start customer playback",
        )
        .assert_json_path(
            "paths./api/v3/playback/bunny-manifest/{asset_id}.get.summary",
            "Fetch the signed Bunny Stream master playlist",
        )
        .assert_json_path(
            "paths./api/v3/mobile/payment-intent.post.summary",
            "Return the disabled mobile card-payment checkout policy",
        )
        .assert_json_path(
            "paths./api/v3/mobile/verify-payment-intent.post.summary",
            "Return the disabled mobile card-payment verification policy",
        )
        .assert_json_path(
            "paths./api/check-movie-purchase.get.summary",
            "Check the authenticated customer's movie PPV purchase",
        )
        .assert_json_path(
            "paths./api/check-episode-purchase.get.summary",
            "Check the authenticated customer's episode PPV purchase",
        )
        .assert_json_path(
            "paths./api/v3/pay-per-view-list.get.summary",
            "List public PPV movies, shows, seasons, episodes, and videos",
        )
        .assert_json_path(
            "paths./api/v3/pay-per-view/process-payment.post.summary",
            "Create a PPV rental or start an SSLCOMMERZ checkout",
        )
        .assert_json_path(
            "paths./api/v3/rented-content-list.get.summary",
            "List the authenticated customer's active PPV rentals",
        )
        .assert_json_path(
            "paths./api/cancle-subscription.post.summary",
            "Cancel the authenticated customer's selected subscription",
        )
        .assert_json_path(
            "paths./api/start-date.post.summary",
            "Start the authenticated customer's pay-per-view viewing window",
        )
        .assert_json_path(
            "paths./api/v3/playback/diagnostics.post.summary",
            "Record a diagnostic event for an active playback session",
        )
        .assert_json_path(
            "paths./api/notification-count.get.summary",
            "Get the authenticated customer's unread notification count",
        )
        .assert_json_path(
            "paths./api/notification-list.get.summary",
            "List the authenticated customer's latest notifications",
        )
        .assert_json_path(
            "paths./api/notification-mark-all-read.post.summary",
            "Mark all of the authenticated customer's notifications as read",
        )
        .assert_json_path(
            "paths./api/notification/{id}/mark-read.post.summary",
            "Mark one of the authenticated customer's notifications as read",
        )
        .assert_json_path(
            "paths./api/v3/delete-notification.post.summary",
            "Delete notifications owned by the authenticated customer",
        )
        .assert_json_path(
            "paths./api/v3/content-details.get.summary",
            "Get public catalog item metadata",
        )
        .assert_json_path(
            "paths./api/v3/dashboard-detail.get.summary",
            "Get public dashboard sections",
        )
        .assert_json_path(
            "paths./api/v3/dashboard-detail-data.get.summary",
            "Get public discovery dashboard sections",
        )
        .assert_json_path("paths./api/v3/tvshow-list.get.summary", "List published TV shows")
        .assert_json_path("paths./api/genre-list.get.summary", "List published genres")
        .assert_json_path("paths./api/castcrew-list.get.summary", "List cast and crew members")
        .assert_json_path(
            "paths./api/v3/cast-details.get.summary",
            "Get public cast or crew details",
        )
        .assert_json_path("paths./api/v3/episode-list.get.summary", "List published episodes")
        .assert_json_path("paths./api/v3/faqs.get.summary", "List public FAQs")
        .assert_json_path("paths./api/faq-list.get.summary", "List FAQs for the Flutter client")
        .assert_json_path(
            "paths./api/page-list.get.summary",
            "List published CMS pages for web and mobile clients",
        )
        .assert_json_path(
            "paths./api/onboarding-data-list.get.summary",
            "List active onboarding slides for mobile clients",
        )
        .assert_json_path(
            "paths./api/v3/pages/{slug}.get.summary",
            "Get published CMS page by slug or ID",
        )
        .assert_json_path("paths./api/v3/blogs.get.summary", "List published blog articles")
        .assert_json_path(
            "paths./api/v3/blogs/{slug}.get.summary",
            "Get published blog article details and related posts",
        )
        .assert_json_path(
            "paths./api/v3/blog-categories.get.summary",
            "List published blog categories with counts",
        )
        .assert_json_path(
            "paths./api/v3/marketing/featured-collections.get.summary",
            "List published featured collections",
        )
        .assert_json_path(
            "paths./api/v3/marketing/campaigns/{slug}.get.summary",
            "Get a published marketing landing page",
        )
        .assert_json_path(
            "paths./api/v3/branding.get.summary",
            "Get public platform branding metadata",
        )
        .assert_json_path("paths./api/v3/seo-settings.get.summary", "Get public SEO metadata")
        .assert_json_path(
            "paths./api/v3/app-configuration.get.summary",
            "Get public app configuration",
        )
        .assert_json_path(
            "paths./api/v3/platform-runtime.get.summary",
            "Get public runtime configuration",
        )
        .assert_json_path(
            "paths./api/v3/homepage-config.get.summary",
            "Get localized public homepage layout and curated content",
        )
        .assert_json_path(
            "paths./api/v3/homepage/experiment.get.summary",
            "Get anonymous homepage experiment assignment",
        )
        .assert_json_path(
            "paths./api/v3/video-list.get.summary",
            "List published standalone videos",
        )
        .assert_json_path(
            "paths./api/v3/banner-data.get.summary",
            "List currently visible banners",
        )
        .assert_json_path(
            "paths./api/v3/coming-soon.get.summary",
            "List upcoming published releases",
        )
        .assert_json_path(
            "paths./api/coming-soon.get.summary",
            "List upcoming published releases for legacy Flutter clients",
        )
        .assert_json_path(
            "paths./api/v3/get-search-data.get.summary",
            "Search published catalog across movies, series, videos, episodes, and Live TV",
        )
        .assert_json_path("paths./api/v3/get-search.get.summary", "Search public customer catalog")
        .assert_json_path("paths./api/get-rating.get.summary", "List public customer reviews")
        .assert_json_path(
            "paths./api/v3/livetv-dashboard.get.summary",
            "Get public Live TV categories and channels metadata",
        )
        .assert_json_path(
            "paths./api/v3/livetv-details.get.summary",
            "Get public Live TV channel metadata",
        )
        .assert_json_path(
            "paths./api/v3/live-tv/schedules.get.summary",
            "List upcoming and active public Live TV program schedules (v3)",
        )
        .assert_json_path(
            "paths./api/v3/channel-list.get.summary",
            "List public Live TV channels for mobile clients",
        )
        .assert_json_path(
            "paths./api/channel-list.get.summary",
            "List public Live TV channels for Flutter clients",
        )
        .assert_json_path(
            "paths./api/v3/subscription/plans.get.summary",
            "List active public subscription plans",
        )
        .assert_json_path(
            "paths./api/plan-list.get.summary",
            "List active subscription plans using the Flutter API path",
        )
        .assert_json_path(
            "paths./api/v3/payment-methods.get.summary",
            "Get public SSLCOMMERZ payment gateway availability",
        )
        .assert_json_path(
            "paths./api/v3/image-blurhash.get.summary",
            "Generate a blurhash for a public storage image",
        )
        .assert_json_path("paths./api/version.get.summary", "Get service and framework versions")
        .assert_json_path("paths./up.get.summary", "Check service health");

    app.get("/api/docs")
        .await
        .assert_ok()
        .assert_header_contains("content-type", "text/html")
        .assert_see("SwaggerUIBundle")
        .assert_see("/api/openapi.json");
}

#[laravel::test]
async fn generic_content_list_requires_a_type(app: Application) {
    app.get("/api/v3/content-list")
        .await
        .assert_status(400)
        .assert_json(json!({
            "status": false,
            "message": "Type parameter is required.",
        }));
}

#[laravel::test]
async fn empty_search_query_returns_php_compatible_v3_envelope(app: Application) {
    app.get("/api/v3/get-search-data").await.assert_ok().assert_json(json!({
        "status": true,
        "message": "Search list",
        "data": null,
        "movieList": [],
        "tvshowList": [],
        "videoList": [],
        "seasonList": [],
        "episodeList": [],
        "channelList": [],
        "actors_list": [],
        "directors_list": [],
    }));

    app.get("/api/v3/get-search")
        .await
        .assert_ok()
        .assert_json_path("message", "Search list");
}
