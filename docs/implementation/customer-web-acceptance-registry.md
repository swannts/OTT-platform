# Customer Web Acceptance Registry (`apps/web`)

- **Repository:** `swannts/OTT-platform`
- **Branch:** `feat/admin-management-completion`
- **Market / Locale / Currency / Timezone:** Bangladesh · English & Bangla · BDT (`৳`) · `Asia/Dhaka`
- **Payment Policy:** SSLCOMMERZ only for new paid purchases; approved no-card trials; manual prepaid renewal; mobile/TV consumption-only.
- **Test Framework:** Cypress `16.2.1` (`apps/web/cypress.config.ts`, Chromium 156 headless, standard browser security — `chromeWebSecurity: false` removed)
  - Full-stack acceptance specs: `apps/web/cypress/e2e/full-stack/*.cy.ts` (7 specs, **31/31 passing** against real Docker stack: Next.js `127.0.0.1:3000` + Laravel API + MySQL + Redis + Meilisearch)
  - Mocked UI specs: `apps/web/cypress/e2e/ui/*.cy.ts` (isolated UI/contract tests)
- **TypeScript Verification:** `npx tsc --noEmit` — **0 errors in `apps/web/src/`** (pre-existing Playwright config/spec files outside `src/` reference `@playwright/test`, which is not installed in the Docker `web` volume).
- **Last Updated:** 2026-12-12 (Final Customer Web Acceptance Complete)

---

## Route & Functionality Coverage Matrix

| # | Route | Feature | Expected Customer Action | Backend API Endpoint(s) | Implementation Status | Cypress Spec | Verification Status | External Dependency |
|---|---|---|---|---|---|---|---|---|
| 1 | `/` | Homepage & Discovery | View hero carousel, featured movies/series, Live TV, trending, recent, genre rails, navigation | `GET /v2/dashboard-detail`, `GET /v2/dashboard-detail-data`, `GET /home-slider-list` | Implemented | `full-stack/homepage-discovery.cy.ts`, `ui/home.cy.ts` | Verified (Passed) | None |
| 2 | `/login` | Authentication (Login/Logout) | Sign in with real credentials, reject invalid/banned users, HttpOnly `noor_session` persistence across reload, redirect, clean logout | `POST /api/backend/login`, `GET /api/backend/logout`, `DELETE /api/auth/session` | Implemented (fixed proxy origin check, HttpOnly reload hydration, 406 device-limit recovery) | `full-stack/authentication.cy.ts`, `ui/auth.cy.ts` | Verified (Passed) | None |
| 3 | `/register` | Customer Registration | Register new synthetic customer (`first_name`, `last_name`, `mobile`, `email`, `password`, `confirm_password`), reject duplicate email | `POST /api/backend/register` | Implemented (fixed missing `mobile`/`confirm_password` payload and Laravel `user` role `findOrCreate` 500 bug) | `full-stack/authentication.cy.ts`, `ui/auth.cy.ts` | Verified (Passed) | Live SMTP for external email delivery (local log driver in test) |
| 4 | `/movies` | Movie Catalog | Browse seeded free & paid movies, navigate to movie detail | `GET /v3/movie-list`, `GET /v2/genre-list` | Implemented | `full-stack/homepage-discovery.cy.ts`, `ui/catalog_media.cy.ts` | Verified (Passed) | None |
| 5 | `/movies/[id]` | Movie Details | View metadata, poster, watchlist toggle, invalid ID not-found handling | `GET /v3/content-details`, `POST /save-watchlist` | Implemented | `full-stack/homepage-discovery.cy.ts`, `full-stack/account-profiles-engagement.cy.ts` | Verified (Passed) | None |
| 6 | `/tv-shows` & `/tv-shows/[id]` | TV Series & Episodes | Browse series, inspect seasons & ordered episodes | `GET /v3/tvshow-list`, `GET /v3/tvshow-details`, `GET /v3/episode-list` | Implemented | `full-stack/homepage-discovery.cy.ts` | Verified (Passed) | None |
| 7 | `/videos` | Standalone Videos / Lectures | Browse standalone videos catalog | `GET /v3/video-list` | Implemented | `full-stack/homepage-discovery.cy.ts` | Verified (Passed) | None |
| 8 | `/search` | Global & Dedicated Search | Search English & Bangla titles via `/search?q=`, clean empty state | `GET /v3/get-search-data` | Implemented (fixed response parsing for `movieList`/`tvshowList`/`videoList`/`episodeList`) | `full-stack/search.cy.ts`, `ui/search.cy.ts` | Verified (Passed) | None |
| 9 | `/pricing` | Subscription Plans | Display seeded BDT plans (`Basic Monthly`, `Standard Monthly`, `Family Monthly`), checkout links | `GET /plan-list`, `GET /v3/user/subscription` | Implemented | `full-stack/pricing-checkout-payments.cy.ts`, `ui/checkout_pricing.cy.ts` | Verified (Passed) | None |
| 10 | `/checkout/[planId]` | Subscription Checkout & Coupons | Real backend price calculation, valid coupon apply/remove (`DEMO20`), invalid coupon rejection, SSLCOMMERZ-only gateway availability (no legacy PayPal/Stripe/Razorpay), unavailable-gateway state | `GET /v3/payment-methods`, `POST /v3/subscription/calculate-price`, `POST /v3/subscription/checkout`, `POST /v3/subscription/trial` | Implemented (removed undeclared state setters, respected `sslcommerz.enabled`, mapped `DEMO20` to paid plans in seeder) | `full-stack/pricing-checkout-payments.cy.ts`, `ui/checkout_pricing.cy.ts` | Verified (Passed) | Live SSLCOMMERZ merchant credentials & sandbox/prod IPN |
| 11 | `/payment-success` | Payment Confirmation | Backend verification for subscription, trial, free, PPV; rejects unverified `free=1`, cancelled callbacks, missing/invalid transaction references | `GET /v3/payments/{tx}/status`, `GET /v3/user/subscription` | Implemented (removed blind URL-param trust, separated PPV vs VIP copy/analytics) | `full-stack/pricing-checkout-payments.cy.ts`, `ui/checkout_pricing.cy.ts` | Verified (Passed) | Live SSLCOMMERZ IPN callback |
| 12 | `/rent/[type]/[id]` | PPV / Rental Checkout | View PPV offer pricing in BDT (`৳`) and checkout state | `GET /v3/ppv/offer/{type}/{id}`, `POST /v3/pay-per-view/calculate-price` | Implemented (added missing `@/lib/format-currency` module) | `full-stack/pricing-checkout-payments.cy.ts` | Verified (Passed) | Live SSLCOMMERZ |
| 13 | `/watch/[type]/[id]` | Video Playback, Auth & Controls | Free movie playback, paid subscriber authorized private HLS playback (`readyState > 0`, `currentTime > 0`, pause, seek), churned user paywall gate | `POST /v3/playback/details`, `GET /v3/playback/media/{id}/*`, `POST /v3/playback/diagnostics`, `POST /v3/analytics/events/batch` | Implemented (fixed `PlaybackAuthorizationAction` broken `PlaybackDiagnosticRecorder` namespace 500, auto-resolved & bound default profile on playback, added internal Docker HLS proxy URL rewrite, bound paid plan_id in demo seeder) | `full-stack/playback-and-live-tv.cy.ts` | Verified (Passed) | Commercial Widevine/FairPlay DRM license server |
| 14 | `/live-tv` | Live TV | Channel listing, free & paid channels, channel switching | `GET /v3/livetv-dashboard` | Implemented | `full-stack/playback-and-live-tv.cy.ts`, `ui/live_tv.cy.ts` | Verified (Passed) | External live broadcast ingest |
| 15 | `/profiles` | Household Profiles | List household profiles for authenticated customer | `GET /user-profile-list`, `POST /select-userprofile/{id}` | Implemented | `full-stack/account-profiles-engagement.cy.ts` | Verified (Passed) | None |
| 16 | `/account` | Account Settings | View & update profile settings and persist across reload | `GET /v3/profile-details`, `POST /update-profile` | Implemented (fixed `email_verified_at` typing) | `full-stack/account-profiles-engagement.cy.ts` | Verified (Passed) | None |
| 17 | `/account/security` | Security & Devices | View security settings and registered devices | `GET /account-setting`, `POST /logout-device` | Implemented | `full-stack/account-profiles-engagement.cy.ts` | Verified (Passed) | None |
| 18 | `/account/billing` | Subscription & Billing History | View active plan details and BDT billing history | `GET /v3/user/subscription`, `GET /v3/user/billing-history` | Implemented (fixed `SubscriptionStatus.plan` typing) | `full-stack/account-profiles-engagement.cy.ts` | Verified (Passed) | None |
| 19 | `/watchlist` | Watchlist | Toggle watchlist on a real movie and persist across reload | `GET /v3/watch-list`, `POST /save-watchlist`, `POST /delete-watchlist` | Implemented | `full-stack/account-profiles-engagement.cy.ts` | Verified (Passed) | None |
| 20 | `/notifications` | Notifications | Load authenticated customer notifications list | `GET /notification-list` | Implemented | `full-stack/account-profiles-engagement.cy.ts` | Verified (Passed) | None |
| 21 | `/blog`, `/blog/[slug]` | Blog / Journal | List seeded articles and open article detail | `GET /blog-list`, `GET /blog-details` | Implemented | `full-stack/blog-cms-localization-responsive.cy.ts`, `ui/blog.cy.ts` | Verified (Passed) | None |
| 22 | `/pages/[slug]` | CMS & Legal Pages | Render Privacy Policy, Terms of Service, FAQ, About Us, and handle unknown slugs | `GET /page-list`, `GET /faq-list` | Implemented | `full-stack/blog-cms-localization-responsive.cy.ts`, `ui/static_pages.cy.ts`, `ui/navbar_footer.cy.ts` | Verified (Passed) | None |
| 23 | All routes | EN/BN Localization & Responsive | Explicit Bangla (`bn`) locale persistence across reload; no horizontal overflow on desktop (`1440×900`), tablet (`768×1024`), and mobile (`390×844`) | `noor_locale` cookie + `localStorage` | Implemented (`cypress/support/e2e.ts` preserves explicit `noor_locale`) | `full-stack/blog-cms-localization-responsive.cy.ts` | Verified (Passed) | None |

---

## Real Application Defects Uncovered & Fixed During Acceptance

### Frontend (`apps/web`)
1. **Checkout runtime/TS defects (`src/app/checkout/[planId]/page.tsx`):** Removed undeclared `setTrialEnrollment(null)` and `setTrialCardError(null)` calls; respected real `methods?.sslcommerz?.enabled === true` from `GET /v3/payment-methods`; added `data-testid="payment-gateway-unavailable"` and blocked paid checkout when gateway is unavailable while preserving free-plan and no-card trial eligibility.
2. **Payment confirmation integrity (`src/app/payment-success/page.tsx`):** Removed blind trust of URL flags (`free=1`, `trial=1`); verified actual entitlement/transaction via API; separated PPV purchase confirmation copy and analytics from VIP subscription confirmation.
3. **Search response parsing (`src/app/search/page.tsx`):** Fixed parsing of `/v3/get-search-data` (`movieList`, `tvshowList`, `videoList`, `episodeList`) instead of non-existent `data.data`, and added explicit error state.
4. **Customer registration payload (`src/app/register/page.tsx`, `src/lib/api.ts`, `src/providers/AuthProvider.tsx`):** Added `mobile` field, split full name into `first_name`/`last_name`, and sent `confirm_password` matching Laravel's `POST /api/register` contract.
5. **HttpOnly session reload hydration (`src/providers/AuthProvider.tsx`):** Always probes `api.getProfile()` on mount so HttpOnly `noor_session` cookies hydrate cleanly across reloads without relying on `localStorage.token`.
6. **Same-origin proxy check & Docker HLS URL rewrite (`src/app/api/backend/[...path]/route.ts`, `src/app/api/auth/session/route.ts`):** Accepted `x-forwarded-host`/`host` origin headers in Docker dev and rewrote internal `INTERNAL_API_URL` (`http://api:8000/api/...`) playback manifest/segment URLs to same-origin `/api/backend/...` while preserving upstream signed URLs.
7. **Auto-resolution of default viewing profile on playback (`src/lib/api.ts`):** `getPlaybackDetails()` resolves and binds the customer's default profile via `/user-profile-list` + `/select-userprofile/{id}` when `noor_profile_id` is not yet cached in `localStorage`.
8. **TypeScript compilation (`0` errors in `src/`):** Created `src/lib/format-currency.ts` (`formatBdt`) and fixed type mismatches in `src/types/index.ts`, `src/features/account/types/account.types.ts`, `src/features/account/components/ProfileSection.tsx`, and `src/features/player/components/VidstackPlayer.tsx`.

### Backend (`apps/api`)
9. **P0 Playback Authorization HTTP 500 (`Modules/Entertainment/Services/PlaybackAuthorizationAction.php`):** Fixed broken namespace import `App\Services\Playback\PlaybackDiagnosticRecorder` → `App\Support\Playback\PlaybackDiagnosticRecorder`.
10. **P0 Customer Registration HTTP 500 (`app/Http/Controllers/Auth/Trait/AuthTrait.php`):** Ensured the `user` role exists for guard `web` via `Spatie\Permission\Models\Role::findOrCreate($user->user_type, 'web')` before `$user->assignRole()`.
11. **P1 Device-Limit Recovery Deadlock (`app/Http/Middleware/CheckApiDeviceAuthorization.php`):** Allowed scoped `device-management` tokens (`ability: device-sessions:manage`) to call `/api/logout-all` and `/api/device-logout` on `406` device-limit recovery.
12. **Demo Seeder Relational Fixes (`database/seeders/Demo/DemoCatalogAndMediaSeeder.php`, `DemoLiveTvAdMarketingSupportSeeder.php`):** Assigned minimum paid `plan_id` to seeded paid movies/series (so `PlaybackEntitlementService` authorizes active subscribers) and mapped `DEMO20` coupon to paid plans in `coupon_subscription_plan`.

---

## External Dependencies & Deferred Post-Release Backlog
- **External dependencies (cannot be verified live in local sandbox):**
  - Live SSLCOMMERZ merchant credentials, hosted gateway redirect, and real IPN webhook callbacks.
  - Commercial Widevine/FairPlay DRM license server.
  - Live SMTP/SMS delivery for verification/OTP messages.
  - External Live TV HLS broadcast ingest streams.
- **Deferred non-blocking items:**
  - Install `@playwright/test` in `apps/web` if legacy Playwright specs (`e2e/customer.spec.ts`) are later re-enabled alongside Cypress.
  - Automate private HLS/DASH fixture file generation inside `DemoCatalogAndMediaSeeder` for all seeded media assets (currently generated for the deterministic acceptance titles).
