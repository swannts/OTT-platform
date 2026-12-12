<?php

use App\Http\Controllers\Auth\API\AuthController;
use App\Http\Controllers\Backend\API\DashboardController;
use App\Http\Controllers\Backend\API\NotificationsController;
use App\Http\Controllers\Backend\API\InvoiceController;
use App\Http\Controllers\Backend\API\ImageBlurHashController;

use App\Http\Controllers\Backend\API\SettingController as APISettingController;
use Modules\Frontend\Http\Controllers\PayPerViewPaymentController;
use Modules\Frontend\Http\Controllers\QueryOptimizeController;

use Modules\User\Http\Controllers\API\UserController;
use Modules\Entertainment\Http\Controllers\API\EntertainmentsController;
use Modules\Entertainment\Http\Controllers\API\PlaybackSessionController;
use Modules\LiveTV\Http\Controllers\API\LiveTVsController;
use App\Http\Controllers\TvAuthController;
use App\Http\Controllers\Backend\SettingController;
use App\Http\Controllers\Auth\WebQrLoginController;
use Modules\CastCrew\Http\Controllers\API\CastCrewController;
use Modules\Frontend\Http\Controllers\Auth\OTPController;
use App\Http\Controllers\API\ShortDramaConfigController;
use App\Http\Controllers\API\WebPaymentApiController;
use App\Http\Controllers\API\PageApiController;
use App\Http\Controllers\API\BlogApiController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Short Drama feature config (no auth) — core route; works without Modules/ShortDrama
Route::get('/short-drama-config', [ShortDramaConfigController::class, 'index']);

// Public Blog Articles & Categories
Route::get('v3/blogs', [BlogApiController::class, 'index']);
Route::get('v3/blogs/{slug}', [BlogApiController::class, 'show']);
Route::get('v3/blog-categories', [BlogApiController::class, 'categories']);
Route::get('v3/marketing/campaigns/{slug}', [\App\Http\Controllers\API\AdminMarketingController::class, 'publicLanding']);
Route::get('v3/marketing/featured-collections', [\App\Http\Controllers\API\AdminMarketingController::class, 'publicFeaturedCollections']);
Route::get('marketing/click/{token}', [\App\Http\Controllers\API\MarketingConsentController::class, 'trackClick'])->where('token', '[A-Fa-f0-9]{64}')->name('marketing.track-click');
Route::get('marketing/open/{token}', [\App\Http\Controllers\API\MarketingConsentController::class, 'trackOpen'])->where('token', '[A-Fa-f0-9]{64}')->name('marketing.track-open');
Route::get('marketing/unsubscribe/{token}', [\App\Http\Controllers\API\MarketingConsentController::class, 'unsubscribePrompt'])->where('token', '[A-Fa-f0-9]{64}')->name('marketing.unsubscribe');
Route::post('marketing/unsubscribe/{token}', [\App\Http\Controllers\API\MarketingConsentController::class, 'unsubscribe'])->where('token', '[A-Fa-f0-9]{64}');

Route::get('v3/branding', [APISettingController::class, 'branding']);
Route::get('v3/homepage-config', [\App\Http\Controllers\API\AdminMarketingController::class, 'publicHomepageConfig']);

// Public Global SEO Settings
Route::get('v3/seo-settings', [\Modules\SEO\Http\Controllers\SEOController::class, 'getSeoSettingsApi']);
Route::post('v3/analytics/anonymous-identity', [\App\Http\Controllers\API\AnalyticsIngestionController::class, 'issueAnonymousIdentity'])->middleware('throttle:30,1');
Route::post('v3/analytics/events', [\App\Http\Controllers\API\VisitorAnalyticsController::class, 'store'])->middleware('throttle:120,1');
Route::post('v3/analytics/events/batch', [\App\Http\Controllers\API\AnalyticsIngestionController::class, 'storeBatch'])->middleware('throttle:120,1');

// Provider-signed callbacks are verified by their dedicated controller handlers.
// SSLCOMMERZ is the only active payment provider. Historical provider ledger
// entries remain readable through finance APIs, but no legacy webhook may
// create or mutate new purchase entitlements.
Route::post('webhooks/bunny-stream', \App\Http\Controllers\API\BunnyStreamWebhookController::class)->middleware('throttle:120,1');


Route::get('/optimize', [QueryOptimizeController::class, 'optimize'])
    ->middleware(['auth:sanctum', 'explicit.permission:admin.access', 'explicit.permission:settings.security.manage', 'throttle:1,60,db-maintenance'])
    ->name('optimize');

Route::middleware(['auth:sanctum', 'checkApiDevice'])->get('/user', function (Request $request) {
    return $request->user();
});

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('me/marketing-consents', [\App\Http\Controllers\API\MarketingConsentController::class, 'show']);
    Route::put('me/marketing-consents', [\App\Http\Controllers\API\MarketingConsentController::class, 'update']);
    Route::get('me/privacy-requests', [\App\Http\Controllers\API\PrivacyRequestController::class, 'index']);
    Route::post('me/privacy-requests', [\App\Http\Controllers\API\PrivacyRequestController::class, 'store'])->middleware('throttle:5,60');
    Route::get('me/privacy-requests/{requestId}/export', [\App\Http\Controllers\API\PrivacyRequestController::class, 'customerExport'])->whereUuid('requestId');
});

Route::controller(AuthController::class)->group(function () {
    Route::post('register', 'register');
    Route::post('login', 'login');
    Route::post('social-login', 'socialLogin');
    Route::post('forgot-password', 'forgotPassword');
    Route::get('csrf-token', 'getCsrfToken');
});

Route::post('check-mobile-exists', [OTPController::class, 'checkMobileExists'])->name('api.check.mobile.exists');

Route::prefix('admin')->group(function () {
    Route::post('login', [\App\Http\Controllers\API\AdminApiController::class, 'login'])->middleware('throttle:5,1');
    Route::post('invitations/accept', [\App\Http\Controllers\API\AdminInvitationController::class, 'accept'])->middleware('throttle:5,1');
    Route::middleware(['auth:sanctum', 'explicit.permission:admin.access'])->group(function () {
        Route::get('approvals/inbox', [\App\Http\Controllers\API\AdminApprovalInboxController::class, 'index']);
        Route::get('approvals/reviewers', [\App\Http\Controllers\API\AdminApprovalInboxController::class, 'reviewers']);
        Route::get('approvals/{domain}/{subject}/assignment-history', [\App\Http\Controllers\API\AdminApprovalInboxController::class, 'assignmentHistory'])->where('subject', '[A-Za-z0-9-]+');
        Route::put('approvals/{domain}/{subject}/assignment', [\App\Http\Controllers\API\AdminApprovalInboxController::class, 'assign'])->where('subject', '[A-Za-z0-9-]+');
        Route::get('cms/faqs', [\App\Http\Controllers\API\AdminCmsFaqController::class, 'faqs'])->middleware('explicit.permission:cms.faqs.view');
        Route::get('cms/faqs/revisions', [\App\Http\Controllers\API\AdminCmsFaqController::class, 'revisions'])->middleware('explicit.permission:cms.faqs.view');
        Route::post('cms/faqs/revisions', [\App\Http\Controllers\API\AdminCmsFaqController::class, 'createRevision'])->middleware('explicit.permission:cms.faqs.manage');
        Route::patch('cms/faqs/revisions/{revision}', [\App\Http\Controllers\API\AdminCmsFaqController::class, 'updateRevision'])->whereUuid('revision')->middleware('explicit.permission:cms.faqs.manage');
        Route::post('cms/faqs/revisions/{revision}/submit', [\App\Http\Controllers\API\AdminCmsFaqController::class, 'submit'])->whereUuid('revision')->middleware('explicit.permission:cms.faqs.manage');
        Route::post('cms/faqs/revisions/{revision}/approve', [\App\Http\Controllers\API\AdminCmsFaqController::class, 'approve'])->whereUuid('revision')->middleware('explicit.permission:cms.faqs.approve');
        Route::post('cms/faqs/revisions/{revision}/reject', [\App\Http\Controllers\API\AdminCmsFaqController::class, 'reject'])->whereUuid('revision')->middleware('explicit.permission:cms.faqs.approve');
        Route::post('cms/faqs/revisions/{revision}/restore', [\App\Http\Controllers\API\AdminCmsFaqController::class, 'restoreAsDraft'])->whereUuid('revision')->middleware('explicit.permission:cms.faqs.manage');
        Route::get('cms/blogs', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'index'])->middleware('explicit.permission:cms.blogs.view');
        Route::get('cms/blogs/by-slug/{slug}', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'show'])->middleware('explicit.permission:cms.blogs.view');
        Route::get('cms/blogs/revisions', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'revisions'])->middleware('explicit.permission:cms.blogs.view');
        Route::get('cms/blogs/revisions/{revision}', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'showRevision'])->whereUuid('revision')->middleware('explicit.permission:cms.blogs.view');
        Route::post('cms/blogs/revisions', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'createRevision'])->middleware('explicit.permission:cms.blogs.manage');
        Route::patch('cms/blogs/revisions/{revision}', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'updateRevision'])->whereUuid('revision')->middleware('explicit.permission:cms.blogs.manage');
        Route::post('cms/blogs/revisions/{revision}/submit', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'submit'])->whereUuid('revision')->middleware('explicit.permission:cms.blogs.manage');
        Route::post('cms/blogs/revisions/{revision}/approve', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'approve'])->whereUuid('revision')->middleware('explicit.permission:cms.blogs.approve');
        Route::post('cms/blogs/revisions/{revision}/reject', [\App\Http\Controllers\API\AdminCmsBlogController::class, 'reject'])->whereUuid('revision')->middleware('explicit.permission:cms.blogs.approve');
        Route::prefix('advertising/campaigns')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'campaigns'])->middleware('explicit.permission:advertising.campaigns.view');
            Route::get('/revisions', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'revisions'])->middleware('explicit.permission:advertising.campaigns.view');
            Route::get('/targets', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'targets'])->middleware('explicit.permission:advertising.campaigns.manage');
            Route::post('/revisions', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'createRevision'])->middleware('explicit.permission:advertising.campaigns.manage');
            Route::patch('/revisions/{revision}', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'updateRevision'])->whereUuid('revision')->middleware('explicit.permission:advertising.campaigns.manage');
            Route::post('/revisions/{revision}/submit', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'submit'])->whereUuid('revision')->middleware('explicit.permission:advertising.campaigns.manage');
            Route::post('/revisions/{revision}/approve', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'approve'])->whereUuid('revision')->middleware('explicit.permission:advertising.campaigns.approve');
            Route::post('/revisions/{revision}/reject', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'reject'])->whereUuid('revision')->middleware('explicit.permission:advertising.campaigns.approve');
            Route::post('/{campaign}/pause', [\App\Http\Controllers\API\AdminVastCampaignController::class, 'pause'])->whereUuid('campaign')->middleware('explicit.permission:advertising.campaigns.manage');
        });
        Route::get('automation/rules', [\App\Http\Controllers\API\AdminAutomationController::class, 'index'])->middleware('explicit.permission:operations.automation.view');
        Route::post('automation/rules', [\App\Http\Controllers\API\AdminAutomationController::class, 'store'])->middleware('explicit.permission:operations.automation.manage');
        Route::get('automation/rules/{rule}/versions', [\App\Http\Controllers\API\AdminAutomationController::class, 'versions'])->whereUuid('rule')->middleware('explicit.permission:operations.automation.view');
        Route::patch('automation/rules/{rule}/status', [\App\Http\Controllers\API\AdminAutomationController::class, 'setStatus'])->whereUuid('rule')->middleware('explicit.permission:operations.automation.manage');
        Route::get('automation/executions', [\App\Http\Controllers\API\AdminAutomationController::class, 'executions'])->middleware('explicit.permission:operations.automation.view');
        Route::post('automation/executions/{execution}/retry', [\App\Http\Controllers\API\AdminAutomationController::class, 'retryExecution'])->whereUuid('execution')->middleware('explicit.permission:operations.automation.manage');
        Route::get('tasks/assignees', [\App\Http\Controllers\API\AdminTaskController::class, 'assignees'])->middleware('explicit.permission:admin.tasks.assign');
        Route::get('tasks/departments', [\App\Http\Controllers\API\AdminTaskController::class, 'departments']);
        Route::get('tasks/recurring', [\App\Http\Controllers\API\AdminTaskController::class, 'recurringIndex']);
        Route::post('tasks/recurring', [\App\Http\Controllers\API\AdminTaskController::class, 'storeRecurring'])->middleware('explicit.permission:admin.tasks.create');
        Route::patch('tasks/recurring/{schedule}', [\App\Http\Controllers\API\AdminTaskController::class, 'setRecurringActive'])->middleware('explicit.permission:admin.tasks.create')->whereUuid('schedule');
        Route::get('tasks', [\App\Http\Controllers\API\AdminTaskController::class, 'index']);
        Route::post('tasks', [\App\Http\Controllers\API\AdminTaskController::class, 'store'])->middleware('explicit.permission:admin.tasks.create');
        Route::post('tasks/bulk', [\App\Http\Controllers\API\AdminTaskController::class, 'bulkUpdate']);
        Route::get('tasks/{task}', [\App\Http\Controllers\API\AdminTaskController::class, 'show'])->whereUuid('task');
        Route::patch('tasks/{task}', [\App\Http\Controllers\API\AdminTaskController::class, 'update'])->whereUuid('task');
        Route::post('tasks/{task}/comments', [\App\Http\Controllers\API\AdminTaskController::class, 'comment'])->whereUuid('task');
        Route::get('me', [\App\Http\Controllers\API\AdminApiController::class, 'me']);
        Route::post('logout', [\App\Http\Controllers\API\AdminApiController::class, 'logout']);
        Route::get('dashboard', [\App\Http\Controllers\API\AdminApiController::class, 'dashboard'])->middleware('explicit.permission:admin.dashboard.view');

        Route::prefix('settings/general')->middleware('explicit.permission:settings.general.manage')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\API\AdminGeneralSettingsController::class, 'show']);
            Route::put('/', [\App\Http\Controllers\API\AdminGeneralSettingsController::class, 'update']);
        });

        Route::prefix('cms/pages')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\API\AdminCmsPageController::class, 'pages'])->middleware('explicit.permission:cms.pages.view');
            Route::get('/revisions', [\App\Http\Controllers\API\AdminCmsPageController::class, 'revisions'])->middleware('explicit.permission:cms.pages.view');
            Route::get('/by-slug/{slug}', [\App\Http\Controllers\API\AdminCmsPageController::class, 'showPage'])->middleware('explicit.permission:cms.pages.view');
            Route::post('/revisions', [\App\Http\Controllers\API\AdminCmsPageController::class, 'createRevision'])->middleware('explicit.permission:cms.pages.manage');
            Route::patch('/revisions/{revision}', [\App\Http\Controllers\API\AdminCmsPageController::class, 'updateRevision'])->middleware('explicit.permission:cms.pages.manage');
            Route::post('/revisions/{revision}/submit', [\App\Http\Controllers\API\AdminCmsPageController::class, 'submit'])->middleware('explicit.permission:cms.pages.manage');
            Route::post('/revisions/{revision}/approve', [\App\Http\Controllers\API\AdminCmsPageController::class, 'approve'])->middleware('explicit.permission:cms.pages.approve');
            Route::post('/revisions/{revision}/reject', [\App\Http\Controllers\API\AdminCmsPageController::class, 'reject'])->middleware('explicit.permission:cms.pages.approve');
        });

        Route::prefix('customers')->middleware('explicit.permission:admin.users.view')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\API\AdminCustomerController::class, 'index']);
            Route::get('/{customer}', [\App\Http\Controllers\API\AdminCustomerController::class, 'show'])->whereNumber('customer');
            Route::patch('/{customer}', [\App\Http\Controllers\API\AdminCustomerController::class, 'update'])->whereNumber('customer')->middleware('explicit.permission:admin.users.update');
            Route::patch('/{customer}/status', [\App\Http\Controllers\API\AdminCustomerController::class, 'setStatus'])->whereNumber('customer')->middleware('explicit.permission:admin.users.suspend');
            Route::post('/{customer}/password-reset', [\App\Http\Controllers\API\AdminCustomerController::class, 'sendPasswordReset'])->whereNumber('customer')->middleware('explicit.permission:admin.users.update');
            Route::get('/{customer}/notes', [\App\Http\Controllers\API\AdminCustomerController::class, 'notes'])->whereNumber('customer');
            Route::post('/{customer}/notes', [\App\Http\Controllers\API\AdminCustomerController::class, 'addNote'])->whereNumber('customer')->middleware('explicit.permission:admin.users.update');
        });

        Route::get('notifications/counts', [\App\Http\Controllers\API\AdminNotificationsController::class, 'counts']);
        Route::get('notifications', [\App\Http\Controllers\API\AdminNotificationsController::class, 'index']);
        Route::post('notifications/mark-all-read', [\App\Http\Controllers\API\AdminNotificationsController::class, 'markAllRead']);
        Route::patch('notifications/{notification}/read', [\App\Http\Controllers\API\AdminNotificationsController::class, 'markRead']);
        Route::post('notifications/{notification}/archive', [\App\Http\Controllers\API\AdminNotificationsController::class, 'archive']);
        Route::post('notifications/{notification}/restore', [\App\Http\Controllers\API\AdminNotificationsController::class, 'restore']);
        Route::prefix('notification-templates')->middleware('explicit.permission:marketing.notifications.manage')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\API\AdminNotificationTemplateController::class, 'index']);
            Route::get('/{template}', [\App\Http\Controllers\API\AdminNotificationTemplateController::class, 'show'])->whereNumber('template');
            Route::put('/{template}', [\App\Http\Controllers\API\AdminNotificationTemplateController::class, 'update'])->whereNumber('template');
        });

        Route::get('roles', [\App\Http\Controllers\API\AdminRoleManagementController::class, 'index']);
        Route::post('roles', [\App\Http\Controllers\API\AdminRoleManagementController::class, 'store']);
        Route::get('roles/{role}', [\App\Http\Controllers\API\AdminRoleManagementController::class, 'show']);
        Route::put('roles/{role}', [\App\Http\Controllers\API\AdminRoleManagementController::class, 'update']);
        Route::delete('roles/{role}', [\App\Http\Controllers\API\AdminRoleManagementController::class, 'destroy']);
        Route::get('permissions', [\App\Http\Controllers\API\AdminPermissionController::class, 'index'])->middleware('explicit.permission:admin.permissions.view');

        Route::get('staff', [\App\Http\Controllers\API\AdminStaffController::class, 'index'])->middleware('explicit.permission:admin.staff.view');
        Route::get('departments', [\App\Http\Controllers\API\AdminDepartmentController::class, 'index']);
        Route::get('departments/staff-options', [\App\Http\Controllers\API\AdminDepartmentController::class, 'staffOptions'])->middleware('explicit.permission:admin.departments.manage');
        Route::post('departments', [\App\Http\Controllers\API\AdminDepartmentController::class, 'store'])->middleware('explicit.permission:admin.departments.manage');
        Route::get('departments/{department}', [\App\Http\Controllers\API\AdminDepartmentController::class, 'show'])->whereUuid('department');
        Route::put('departments/{department}', [\App\Http\Controllers\API\AdminDepartmentController::class, 'update'])->whereUuid('department')->middleware('explicit.permission:admin.departments.manage');
        Route::post('staff/invitations', [\App\Http\Controllers\API\AdminInvitationController::class, 'store'])->middleware('explicit.permission:admin.staff.invite');
        Route::put('staff/{user}/roles', [\App\Http\Controllers\API\AdminStaffController::class, 'updateRoles'])->middleware('explicit.permission:admin.staff.roles.update');
        Route::patch('staff/{user}/status', [\App\Http\Controllers\API\AdminStaffController::class, 'updateStatus'])->middleware('explicit.permission:admin.staff.status.update');
        Route::post('staff/{user}/sessions/revoke', [\App\Http\Controllers\API\AdminStaffController::class, 'revokeSessions'])->middleware('explicit.permission:admin.staff.sessions.revoke');
        Route::get('staff/{user}/permissions', [\App\Http\Controllers\API\AdminStaffController::class, 'effectivePermissions'])->middleware('explicit.permission:admin.staff.view');

        Route::get('audit-logs', [\App\Http\Controllers\API\AdminAuditController::class, 'index'])->middleware('explicit.permission:audit.view');
        Route::get('audit-logs/export', [\App\Http\Controllers\API\AdminAuditController::class, 'export'])->middleware('explicit.permission:audit.export');
        Route::get('ppv/operations', [\App\Http\Controllers\API\AdminPayPerViewOperationsController::class, 'index'])->middleware('explicit.permission:ppv.operations.view');
        Route::prefix('privacy/requests')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\API\PrivacyRequestController::class, 'adminIndex'])->middleware('explicit.permission:privacy.requests.view');
            Route::get('/{requestId}', [\App\Http\Controllers\API\PrivacyRequestController::class, 'show'])->whereUuid('requestId')->middleware('explicit.permission:privacy.requests.view');
            Route::post('/{requestId}/start-review', [\App\Http\Controllers\API\PrivacyRequestController::class, 'startReview'])->whereUuid('requestId')->middleware('explicit.permission:privacy.requests.manage');
            Route::post('/{requestId}/decision', [\App\Http\Controllers\API\PrivacyRequestController::class, 'decide'])->whereUuid('requestId')->middleware('explicit.permission:privacy.requests.approve');
            Route::post('/{requestId}/resolve', [\App\Http\Controllers\API\PrivacyRequestController::class, 'resolve'])->whereUuid('requestId')->middleware('explicit.permission:privacy.requests.manage');
            Route::post('/{requestId}/retry-execution', [\App\Http\Controllers\API\PrivacyRequestController::class, 'retryExecution'])->whereUuid('requestId')->middleware('explicit.permission:privacy.requests.manage');
            Route::get('/{requestId}/export', [\App\Http\Controllers\API\PrivacyRequestController::class, 'adminExport'])->whereUuid('requestId')->middleware('explicit.permission:privacy.requests.view');
        });

        Route::get('content/review-queue', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'queue']);
        Route::get('content/archives/search', [\App\Http\Controllers\API\AdminContentArchiveController::class, 'search'])->middleware('explicit.permission:content.view');
        Route::get('content/archives', [\App\Http\Controllers\API\AdminContentArchiveController::class, 'index'])->middleware('explicit.permission:content.view');
        Route::post('content/archives/{archiveId}/restore', [\App\Http\Controllers\API\AdminContentArchiveController::class, 'restore'])->whereUuid('archiveId')->middleware('explicit.permission:content.archive.restore');
        Route::post('content/archives/{contentType}/bulk', [\App\Http\Controllers\API\AdminContentArchiveController::class, 'archiveMany'])->middleware('explicit.permission:content.archive');
        Route::post('content/archives/{contentType}/{contentId}', [\App\Http\Controllers\API\AdminContentArchiveController::class, 'archive'])->middleware('explicit.permission:content.archive');
        Route::get('content/duplicates', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'findDuplicates'])->middleware('explicit.permission:content.view');
        Route::get('content/suitability/criteria', [\App\Http\Controllers\API\AdminContentSuitabilityController::class, 'criteria']);
        Route::post('content/suitability/criteria', [\App\Http\Controllers\API\AdminContentSuitabilityController::class, 'storeCriterion'])->middleware('explicit.permission:content.suitability.manage');
        Route::put('content/suitability/criteria/{criterion}', [\App\Http\Controllers\API\AdminContentSuitabilityController::class, 'updateCriterion'])->middleware('explicit.permission:content.suitability.manage');
        Route::get('content/reviews/{submission}/suitability', [\App\Http\Controllers\API\AdminContentSuitabilityController::class, 'showAssessment'])->middleware('explicit.permission:content.suitability.review');
        Route::put('content/reviews/{submission}/suitability', [\App\Http\Controllers\API\AdminContentSuitabilityController::class, 'saveAssessment'])->middleware('explicit.permission:content.suitability.review');
        Route::get('content/release-calendar', [\App\Http\Controllers\API\AdminContentReleaseCalendarController::class, 'index'])->middleware('explicit.permission:content.view');
        Route::get('content/published-search', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'searchPublishedContent'])->middleware('explicit.permission:content.submit');
        Route::post('content/{content}/submit', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'submit'])->middleware('explicit.permission:content.submit');
        Route::post('content/{contentType}/{content}/revisions', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'submitPublishedRevision'])->middleware('explicit.permission:content.submit');
        Route::post('content/reviews/{submission}/approve', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'approve'])->middleware('explicit.permission:content.approve');
        Route::post('content/reviews/{submission}/reject', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'reject'])->middleware('explicit.permission:content.reject');
        Route::post('content/reviews/{submission}/publish', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'publish'])->middleware('explicit.permission:content.publish');
        Route::get('content/reviews/{submission}/readiness', [\App\Http\Controllers\API\AdminContentWorkflowController::class, 'publicationReadiness'])->middleware('explicit.permission:content.publish');
        Route::get('videos', [\App\Http\Controllers\API\AdminVideoCatalogController::class, 'index'])->middleware('explicit.permission:content.view');
        Route::post('videos/artwork', [\App\Http\Controllers\API\AdminVideoCatalogController::class, 'uploadArtwork']);
        Route::post('videos', [\App\Http\Controllers\API\AdminVideoCatalogController::class, 'store'])->middleware('explicit.permission:content.create');
        Route::get('videos/{video}', [\App\Http\Controllers\API\AdminVideoCatalogController::class, 'show'])->middleware('explicit.permission:content.view');
        Route::patch('videos/{video}', [\App\Http\Controllers\API\AdminVideoCatalogController::class, 'update'])->middleware('explicit.permission:content.update');
        Route::delete('videos/{video}', [\App\Http\Controllers\API\AdminVideoCatalogController::class, 'destroy'])->middleware('explicit.permission:content.delete');
        Route::get('entertainments', [\App\Http\Controllers\API\AdminCatalogController::class, 'entertainments'])->middleware('explicit.permission:content.view');
        Route::post('entertainments', [\App\Http\Controllers\API\AdminCatalogController::class, 'storeEntertainment'])->middleware('explicit.permission:content.create');
        Route::get('entertainments/{entertainment}', [\App\Http\Controllers\API\AdminCatalogController::class, 'showEntertainment'])->middleware('explicit.permission:content.view');
        Route::patch('entertainments/{entertainment}', [\App\Http\Controllers\API\AdminCatalogController::class, 'updateEntertainment'])->middleware('explicit.permission:content.update');
        Route::delete('entertainments/{entertainment}', [\App\Http\Controllers\API\AdminCatalogController::class, 'destroyEntertainment'])->middleware('explicit.permission:content.delete');
        Route::get('seasons', [\App\Http\Controllers\API\AdminCatalogSeasonEpisodeController::class, 'seasons'])->middleware('explicit.permission:content.view');
        Route::post('seasons', [\App\Http\Controllers\API\AdminCatalogSeasonEpisodeController::class, 'storeSeason'])->middleware('explicit.permission:content.create');
        Route::patch('seasons/{season}', [\App\Http\Controllers\API\AdminCatalogSeasonEpisodeController::class, 'updateSeason'])->middleware('explicit.permission:content.update');
        Route::delete('seasons/{season}', [\App\Http\Controllers\API\AdminCatalogSeasonEpisodeController::class, 'destroySeason'])->middleware('explicit.permission:content.delete');
        Route::get('episodes', [\App\Http\Controllers\API\AdminCatalogSeasonEpisodeController::class, 'episodes'])->middleware('explicit.permission:content.view');
        Route::post('episodes', [\App\Http\Controllers\API\AdminCatalogSeasonEpisodeController::class, 'storeEpisode'])->middleware('explicit.permission:content.create');
        Route::patch('episodes/{episode}', [\App\Http\Controllers\API\AdminCatalogSeasonEpisodeController::class, 'updateEpisode'])->middleware('explicit.permission:content.update');
        Route::delete('episodes/{episode}', [\App\Http\Controllers\API\AdminCatalogSeasonEpisodeController::class, 'destroyEpisode'])->middleware('explicit.permission:content.delete');
        Route::get('genres', [\App\Http\Controllers\API\AdminCatalogTaxonomyController::class, 'genres'])->middleware('explicit.permission:content.view');
        Route::post('genres', [\App\Http\Controllers\API\AdminCatalogTaxonomyController::class, 'storeGenre'])->middleware('explicit.permission:content.create');
        Route::patch('genres/{genre}', [\App\Http\Controllers\API\AdminCatalogTaxonomyController::class, 'updateGenre'])->middleware('explicit.permission:content.update');
        Route::delete('genres/{genre}', [\App\Http\Controllers\API\AdminCatalogTaxonomyController::class, 'destroyGenre'])->middleware('explicit.permission:content.delete');
        Route::get('cast-crew', [\App\Http\Controllers\API\AdminCatalogTaxonomyController::class, 'castCrew'])->middleware('explicit.permission:content.view');
        Route::post('cast-crew', [\App\Http\Controllers\API\AdminCatalogTaxonomyController::class, 'storeCastCrew'])->middleware('explicit.permission:content.create');
        Route::patch('cast-crew/{castCrew}', [\App\Http\Controllers\API\AdminCatalogTaxonomyController::class, 'updateCastCrew'])->middleware('explicit.permission:content.update');
        Route::delete('cast-crew/{castCrew}', [\App\Http\Controllers\API\AdminCatalogTaxonomyController::class, 'destroyCastCrew'])->middleware('explicit.permission:content.delete');
        Route::post('catalog/import', [\App\Http\Controllers\API\AdminCatalogController::class, 'bulkImport'])->middleware('explicit.permission:content.create');
        Route::get('catalog/import-runs', [\App\Http\Controllers\API\AdminCatalogImportRunController::class, 'index'])->middleware('explicit.permission:content.view');
        Route::post('catalog/import-runs/{runId}/retry', [\App\Http\Controllers\API\AdminCatalogImportRunController::class, 'retry'])->whereUuid('runId')->middleware('explicit.permission:content.create');
        Route::get('content/{contentType}/{contentId}/license-window', [\App\Http\Controllers\API\AdminContentLicensingController::class, 'show']);
        Route::put('content/{contentType}/{contentId}/license-window', [\App\Http\Controllers\API\AdminContentLicensingController::class, 'update'])->middleware('explicit.permission:content.schedule');
        Route::get('content-rights/contracts', [\App\Http\Controllers\API\AdminContentRightsController::class, 'index'])->middleware('explicit.permission:content.view');
        Route::post('content-rights/contracts', [\App\Http\Controllers\API\AdminContentRightsController::class, 'store'])->middleware('explicit.permission:content.schedule');
        Route::put('content-rights/contracts/{contract}', [\App\Http\Controllers\API\AdminContentRightsController::class, 'update'])->whereNumber('contract')->middleware('explicit.permission:content.schedule');
        Route::post('content-rights/contracts/{contract}/deactivate', [\App\Http\Controllers\API\AdminContentRightsController::class, 'deactivate'])->whereNumber('contract')->middleware('explicit.permission:content.schedule');
        Route::post('content-rights/contracts/{contract}/replace', [\App\Http\Controllers\API\AdminContentRightsController::class, 'replace'])->whereNumber('contract')->middleware('explicit.permission:content.schedule');
        Route::post('content-rights/contracts/{contract}/document', [\App\Http\Controllers\API\AdminContentRightsController::class, 'uploadDocument'])->whereNumber('contract')->middleware('explicit.permission:content.schedule');
        Route::get('content-rights/contracts/{contract}/document', [\App\Http\Controllers\API\AdminContentRightsController::class, 'downloadDocument'])->whereNumber('contract')->middleware('explicit.permission:content.view');
        Route::prefix('content-acquisitions')->group(function (): void {
            Route::get('licensors', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'licensors'])->middleware('explicit.permission:licensing.acquisition.view');
            Route::post('licensors', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'storeLicensor'])->middleware('explicit.permission:licensing.acquisition.manage');
            Route::put('licensors/{licensor}', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'updateLicensor'])->middleware('explicit.permission:licensing.acquisition.manage');
            Route::get('opportunities', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'opportunities'])->middleware('explicit.permission:licensing.acquisition.view');
            Route::post('opportunities', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'storeOpportunity'])->middleware('explicit.permission:licensing.acquisition.manage');
            Route::put('opportunities/{opportunity}', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'updateOpportunity'])->middleware('explicit.permission:licensing.acquisition.manage');
            Route::post('opportunities/{opportunity}/submit', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'submitOpportunity'])->middleware('explicit.permission:licensing.acquisition.manage');
            Route::post('opportunities/{opportunity}/decision', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'decideOpportunity'])->middleware('explicit.permission:licensing.acquisition.approve');
            Route::get('opportunities/{opportunity}/negotiations', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'negotiationHistory'])->middleware('explicit.permission:licensing.acquisition.view');
            Route::post('opportunities/{opportunity}/negotiations', [\App\Http\Controllers\API\AdminContentAcquisitionController::class, 'recordNegotiation'])->middleware('explicit.permission:licensing.acquisition.manage');
        });

        Route::prefix('partners')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\API\AdminPartnerController::class, 'index']);
            Route::get('/{partner}', [\App\Http\Controllers\API\AdminPartnerController::class, 'show'])->whereUuid('partner');
            Route::post('/', [\App\Http\Controllers\API\AdminPartnerController::class, 'store'])->middleware('explicit.permission:partners.directory.manage');
            Route::put('/{partner}', [\App\Http\Controllers\API\AdminPartnerController::class, 'update'])->whereUuid('partner')->middleware('explicit.permission:partners.directory.manage');
            Route::post('/{partner}/submit', [\App\Http\Controllers\API\AdminPartnerController::class, 'submit'])->whereUuid('partner')->middleware('explicit.permission:partners.directory.manage');
            Route::post('/{partner}/decision', [\App\Http\Controllers\API\AdminPartnerController::class, 'decide'])->whereUuid('partner')->middleware('explicit.permission:partners.directory.approve');
        });
        Route::get('live-tv/operations/categories', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'categories'])->middleware('explicit.permission:operations.livetv.view');
        Route::get('live-tv/operations/channels', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'channels'])->middleware('explicit.permission:operations.livetv.view');
        Route::get('live-tv/operations/channels/{channel}/probe-history', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'probeHistory'])->whereUuid('channel')->middleware('explicit.permission:operations.livetv.view');
        Route::post('live-tv/operations/channels', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'storeChannel']);
        Route::put('live-tv/operations/channels/{channel}', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'updateChannel']);
        Route::delete('live-tv/operations/channels/{channel}', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'destroyChannel']);
        Route::post('live-tv/operations/channels/{channel}/probe', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'probeChannel'])->middleware('explicit.permission:operations.livetv.view');
        Route::get('live-tv/operations/schedules', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'schedules'])->middleware('explicit.permission:operations.livetv.view');
        Route::post('live-tv/operations/schedules', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'createSchedule'])->middleware('explicit.permission:operations.livetv.schedule.manage');
        Route::put('live-tv/operations/schedules/{schedule}', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'updateSchedule'])->whereNumber('schedule')->middleware('explicit.permission:operations.livetv.schedule.manage');
        Route::patch('live-tv/operations/schedules/{schedule}/status', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'transitionSchedule'])->whereNumber('schedule')->middleware('explicit.permission:operations.livetv.schedule.manage');
        Route::patch('live-tv/operations/channels/{channel}/status', [\App\Http\Controllers\API\AdminLiveTvOperationsController::class, 'updateChannelStatus'])->middleware('explicit.permission:operations.livetv.takedown');

        Route::get('media/overview', [\App\Http\Controllers\API\AdminOperationsController::class, 'media'])->middleware('explicit.permission:media.view');
        Route::get('media/storage', [\App\Http\Controllers\API\AdminMediaController::class, 'storage'])->middleware('explicit.permission:media.storage.view');
        Route::get('media/saved-searches', [\App\Http\Controllers\API\AdminMediaSavedSearchController::class, 'index'])->middleware('explicit.permission:media.view');
        Route::post('media/saved-searches', [\App\Http\Controllers\API\AdminMediaSavedSearchController::class, 'store'])->middleware('explicit.permission:media.view');
        Route::put('media/saved-searches/{savedSearchId}/sharing', [\App\Http\Controllers\API\AdminMediaSavedSearchController::class, 'updateSharing'])->whereUuid('savedSearchId')->middleware('explicit.permission:media.saved_searches.share');
        Route::delete('media/saved-searches/{savedSearchId}', [\App\Http\Controllers\API\AdminMediaSavedSearchController::class, 'destroy'])->whereUuid('savedSearchId')->middleware('explicit.permission:media.view');
        Route::get('media/assets', [\App\Http\Controllers\API\AdminMediaController::class, 'index'])->middleware('explicit.permission:media.view');
        Route::get('media/archived', [\App\Http\Controllers\API\AdminMediaController::class, 'archived'])->middleware('explicit.permission:media.view');
        Route::get('media/content-options', [\App\Http\Controllers\API\AdminMediaController::class, 'contentOptions'])->middleware('explicit.permission:content.view');
        Route::get('media/assets/{asset}/preview', [\App\Http\Controllers\API\AdminMediaArtworkController::class, 'preview'])->middleware('explicit.permission:media.preview');
        Route::get('media/assets/{asset}', [\App\Http\Controllers\API\AdminMediaController::class, 'show']);
        Route::patch('media/assets/{asset}', [\App\Http\Controllers\API\AdminMediaController::class, 'update'])->middleware('explicit.permission:media.update');
        Route::get('media/assets/{asset}/versions', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'versions'])->middleware('explicit.permission:media.view');
        Route::post('media/assets/{asset}/versions/activate', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'activateVersion'])->middleware('explicit.permission:media.version.activate');
        Route::post('media/assets/{asset}/versions/{version}/rollback', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'rollbackVersion'])->middleware('explicit.permission:media.version.rollback');
        Route::get('media/assets/{asset}/quality', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'quality'])->middleware('explicit.permission:media.view');
        Route::post('media/assets/{asset}/refresh-provider', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'refreshProvider'])->middleware('explicit.permission:media.processing.manage');
        Route::get('media/provider-status', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'providerStatus'])->middleware('explicit.permission:media.view');
        Route::post('media/assets/{asset}/quality/review', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'reviewQuality'])->middleware('explicit.permission:media.quality.review');
        Route::get('media/processing-jobs', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'processingJobs'])->middleware('explicit.permission:media.view');
        Route::post('media/processing-jobs/{job}/cancel', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'cancelProcessingJob'])->middleware('explicit.permission:media.processing.manage');
        Route::post('media/assets/{asset}/restore', [\App\Http\Controllers\API\AdminMediaController::class, 'restore'])->middleware('explicit.permission:media.archive.restore');
        Route::put('media/assets/{asset}/content', [\App\Http\Controllers\API\AdminMediaController::class, 'attachToContent']);
        Route::get('media/upload-batches', [\App\Http\Controllers\API\AdminMediaUploadBatchController::class, 'index']);
        Route::post('media/upload-batches', [\App\Http\Controllers\API\AdminMediaUploadBatchController::class, 'store'])->middleware(['explicit.permission:media.upload', 'throttle:10,1']);
        Route::get('media/upload-batches/{batch}', [\App\Http\Controllers\API\AdminMediaUploadBatchController::class, 'show'])->whereUuid('batch');
        Route::post('media/upload-batches/{batch}/items/{item}/cancel', [\App\Http\Controllers\API\AdminMediaUploadBatchController::class, 'cancelItem'])->whereUuid('batch')->whereUuid('item')->middleware('explicit.permission:media.upload');
        Route::post('media/upload-batches/{batch}/items/{item}/fail', [\App\Http\Controllers\API\AdminMediaUploadBatchController::class, 'failItem'])->whereUuid('batch')->whereUuid('item')->middleware('explicit.permission:media.upload');
        Route::post('media/uploads', [\App\Http\Controllers\API\AdminMediaUploadController::class, 'beginUpload'])->middleware(['explicit.permission:media.upload', 'throttle:20,1']);
        Route::delete('media/uploads/{session}', [\App\Http\Controllers\API\AdminMediaUploadController::class, 'cancelUpload'])->middleware('explicit.permission:media.upload');
        Route::put('media/uploads/{session}/chunks/{index}', [\App\Http\Controllers\API\AdminMediaUploadController::class, 'uploadChunk'])->whereNumber('index')->middleware(['explicit.permission:media.upload', 'throttle:120,1']);
        Route::post('media/uploads/{session}/complete', [\App\Http\Controllers\API\AdminMediaUploadController::class, 'completeUpload'])->middleware(['explicit.permission:media.upload', 'throttle:5,1']);
        Route::post('media/assets/{asset}/retry', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'retry'])->middleware(['explicit.permission:media.transcode.retry', 'throttle:5,1']);
        Route::delete('media/assets/{asset}', [\App\Http\Controllers\API\AdminMediaController::class, 'destroy'])->middleware('explicit.permission:media.delete');
        Route::post('media/assets/{asset}/tracks', [\App\Http\Controllers\API\AdminMediaArtworkController::class, 'addTrack'])->middleware('throttle:20,1');
        Route::delete('media/assets/{asset}/tracks/{track}', [\App\Http\Controllers\API\AdminMediaArtworkController::class, 'deleteTrack'])->whereNumber('track');
        Route::get('media/drm', [\App\Http\Controllers\API\AdminMediaController::class, 'drmConfiguration'])->middleware('explicit.permission:media.drm.configure');
        Route::put('media/drm/configuration', [\App\Http\Controllers\API\AdminDrmController::class, 'updateConfiguration'])->middleware('explicit.permission:media.drm.configure');
        Route::get('media/assets/{asset}/history', [\App\Http\Controllers\API\AdminMediaController::class, 'history'])->middleware('explicit.permission:media.view');
        Route::get('media/assets/{asset}/renditions', [\App\Http\Controllers\API\AdminMediaController::class, 'renditions'])->middleware('explicit.permission:media.view');
        Route::post('media/assets/{asset}/propose-replacement', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'proposeReplacement'])->middleware('explicit.permission:media.version.activate');
        Route::get('media/replacement-requests', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'replacementRequests'])->middleware('explicit.permission:media.quality.review');
        Route::post('media/replacement-requests/{replacement}/approve', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'approveReplacement'])->whereNumber('replacement')->middleware('explicit.permission:media.quality.review');
        Route::post('media/replacement-requests/{replacement}/reject', [\App\Http\Controllers\API\AdminMediaQualityController::class, 'rejectReplacement'])->whereNumber('replacement')->middleware('explicit.permission:media.quality.review');
        Route::get('media/artwork', [\App\Http\Controllers\API\AdminMediaArtworkController::class, 'artworkIndex'])->middleware('explicit.permission:media.view');
        Route::post('media/artwork', [\App\Http\Controllers\API\AdminMediaArtworkController::class, 'uploadArtwork'])->middleware(['explicit.permission:media.upload', 'throttle:20,1']);
        Route::patch('media/processing-jobs/{job}/priority', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'updateJobPriority'])->middleware('explicit.permission:media.processing.manage');
        Route::get('media/analytics', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'analytics'])->middleware('explicit.permission:media.view');
        Route::get('media/orphans', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'orphans'])->middleware('explicit.permission:media.storage.view');
        Route::post('media/orphans/clean', [\App\Http\Controllers\API\AdminMediaProcessingController::class, 'cleanOrphans'])->middleware('explicit.permission:media.delete');
        Route::post('media/assets/{asset}/multipart/complete', [\App\Http\Controllers\API\AdminMediaStorageController::class, 'completeMultipartUpload'])->middleware('explicit.permission:media.upload');
        Route::post('media/multipart/begin', [\App\Http\Controllers\API\AdminMediaStorageController::class, 'beginMultipartUpload'])->middleware(['explicit.permission:media.upload', 'throttle:20,1']);
        Route::post('media/assets/{asset}/multipart/abort', [\App\Http\Controllers\API\AdminMediaStorageController::class, 'abortMultipartUpload'])->middleware('explicit.permission:media.upload');
        Route::post('media/provider-status/probe', [\App\Http\Controllers\API\AdminMediaStorageController::class, 'probeProvider'])->middleware('explicit.permission:media.view');
        Route::get('subscriptions/overview', [\App\Http\Controllers\API\AdminOperationsController::class, 'subscriptions'])->middleware('explicit.permission:subscriptions.view');
        Route::get('subscriptions/plans', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'index'])->middleware('explicit.permission:subscriptions.view');
        Route::get('subscriptions/pricing-options', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'pricingOptions'])->middleware('explicit.permission:subscriptions.view');
        Route::post('subscriptions/plans', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'store'])->middleware('explicit.permission:subscriptions.plans.create');
        Route::put('subscriptions/plans/{plan}', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'update'])->middleware('explicit.permission:subscriptions.plans.update');
        Route::post('subscriptions/plans/{plan}/archive', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'archive'])->middleware('explicit.permission:subscriptions.plans.archive');
        Route::get('subscriptions/subscribers', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'subscribers'])->middleware('explicit.permission:subscriptions.subscribers.view');
        Route::get('subscriptions/subscribers/{subscription}', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'subscriberDetail'])->whereNumber('subscription')->middleware('explicit.permission:subscriptions.subscribers.view');
        Route::post('subscriptions/subscribers/{subscription}/cancel-at-period-end', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'cancelAtPeriodEnd'])->whereNumber('subscription')->middleware('explicit.permission:subscriptions.plans.update');
        Route::get('subscriptions/adjustments', [\App\Http\Controllers\API\AdminSubscriptionOpsController::class, 'adjustments'])->middleware('explicit.permission:subscriptions.adjustments.view');
        Route::post('subscriptions/adjustments', [\App\Http\Controllers\API\AdminSubscriptionOpsController::class, 'requestAdjustment'])->middleware('explicit.permission:subscriptions.adjustments.manage');
        Route::post('subscriptions/adjustments/{adjustment}/review', [\App\Http\Controllers\API\AdminSubscriptionOpsController::class, 'reviewAdjustment'])->middleware('explicit.permission:subscriptions.adjustments.approve');
        Route::post('subscriptions/adjustments/{adjustment}/revoke', [\App\Http\Controllers\API\AdminSubscriptionOpsController::class, 'revokeAdjustment'])->middleware('explicit.permission:subscriptions.adjustments.approve');
        Route::post('subscriptions/reconcile/{customer}', [\App\Http\Controllers\API\AdminSubscriptionOpsController::class, 'reconcileCustomer'])->whereNumber('customer')->middleware('explicit.permission:subscriptions.adjustments.manage');
        Route::post('ppv/rentals/{ppvId}/extend', [\App\Http\Controllers\API\AdminSubscriptionOpsController::class, 'extendPpvRental'])->whereNumber('ppvId')->middleware('explicit.permission:ppv.operations.view');
        Route::get('ppv/revenue-report', [\App\Http\Controllers\API\AdminSubscriptionOpsController::class, 'ppvRevenueReport'])->middleware('explicit.permission:ppv.operations.view');
        Route::get('security/governance/overview', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'overview'])->middleware('explicit.permission:security.governance.view');
        Route::post('security/mfa/enroll', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'enrollMfa'])->middleware('throttle:10,1');
        Route::post('security/mfa/confirm', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'confirmMfa'])->middleware('throttle:10,1');
        Route::post('security/mfa/verify', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'verifyMfaSession'])->middleware('throttle:10,1');
        Route::post('security/governance/mfa/{staffId}/reset', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'resetStaffMfa'])->whereNumber('staffId')->middleware('explicit.permission:security.governance.approve');
        Route::put('security/governance/mfa-policy', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'updateMfaPolicy'])->middleware('explicit.permission:security.governance.manage');
        Route::delete('security/governance/sessions/{tokenId}', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'revokeStaffSession'])->whereNumber('tokenId')->middleware('explicit.permission:security.governance.manage');
        Route::post('security/governance/temporary-permissions', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'requestTemporaryPermission'])->middleware('explicit.permission:security.governance.manage');
        Route::post('security/governance/temporary-permissions/{grant}/approve', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'approveTemporaryPermission'])->middleware('explicit.permission:security.governance.approve');
        Route::post('security/governance/temporary-permissions/{grant}/revoke', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'revokeTemporaryPermission'])->middleware('explicit.permission:security.governance.approve');
        Route::post('security/governance/delegations', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'storeDelegation'])->middleware('explicit.permission:security.governance.manage');
        Route::post('security/governance/delegations/{delegation}/revoke', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'revokeDelegation'])->middleware('explicit.permission:security.governance.manage');
        Route::post('security/governance/access-reviews', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'recordAccessReview'])->middleware('explicit.permission:security.governance.approve');
        Route::post('security/governance/access-reviews/{review}/verify-remediation', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'verifyAccessReviewRemediation'])->middleware('explicit.permission:security.governance.approve');
        Route::get('security/governance/access-review-subjects', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'accessReviewSubjects']);
        Route::get('security/governance/access-review-campaigns', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'accessReviewCampaigns']);
        Route::get('security/governance/access-review-assignments', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'assignedAccessReviewItems'])->middleware('explicit.permission:security.governance.approve');
        Route::post('security/governance/access-review-campaigns', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'createAccessReviewCampaign'])->middleware('explicit.permission:security.governance.manage');
        Route::get('security/governance/access-review-campaigns/{campaignId}/items', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'accessReviewCampaignItems'])->middleware('explicit.permission:security.governance.manage');
        Route::post('security/governance/access-review-campaigns/{campaignId}/items/{itemId}/reassign', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'reassignAccessReviewCampaignItem'])->middleware('explicit.permission:security.governance.manage');
        Route::post('security/governance/access-review-campaigns/{campaignId}/items/{itemId}/waive', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'waiveAccessReviewCampaignItem'])->middleware('explicit.permission:security.governance.manage');
        Route::post('security/governance/access-review-campaigns/{campaignId}/items/{itemId}/waive/approve', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'approveAccessReviewCampaignItemWaiver'])->middleware('explicit.permission:security.governance.approve');
        Route::post('security/governance/cases', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'storeSecurityCase'])->middleware('explicit.permission:security.governance.manage');
        Route::get('security/governance/cases', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'securityCases'])->middleware('explicit.permission:security.governance.view');
        Route::post('security/governance/cases/{caseId}/resolve', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'resolveSecurityCase'])->middleware('explicit.permission:security.governance.approve');
        Route::get('security/governance/cases/{caseId}/events', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'securityCaseEvents'])->middleware('explicit.permission:security.governance.view');
        Route::post('security/governance/cases/{caseId}/events', [\App\Http\Controllers\API\AdminSecurityGovernanceController::class, 'addSecurityCaseNote'])->middleware('explicit.permission:security.governance.manage');
        Route::get('advertising/ops/overview', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'overview'])->middleware('explicit.permission:advertising.campaigns.view');
        Route::post('advertising/ops/agencies', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'storeAgency'])->middleware('explicit.permission:advertising.campaigns.manage');
        Route::post('advertising/ops/advertisers', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'storeAdvertiser'])->middleware('explicit.permission:advertising.campaigns.manage');
        Route::post('advertising/ops/display-campaigns', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'storeDisplayCampaign'])->middleware('explicit.permission:advertising.campaigns.manage');
        Route::post('advertising/ops/display-campaigns/{campaign}/approve', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'approveDisplayCampaign'])->middleware('explicit.permission:advertising.campaigns.approve');
        Route::get('advertising/ops/display-campaigns/{campaign}/metrics', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'campaignMetrics'])->middleware('explicit.permission:advertising.campaigns.view');
        Route::post('advertising/ops/invoices', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'storeInvoice'])->middleware('explicit.permission:advertising.campaigns.manage');
        Route::post('advertising/ops/invoices/{invoice}/mark-paid', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'markInvoicePaid'])->middleware('explicit.permission:advertising.campaigns.approve');
        Route::post('advertising/ops/experiments/{experiment}/approve', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'approveExperiment'])->middleware('explicit.permission:advertising.campaigns.approve');
        Route::post('marketing/experiments', [\App\Http\Controllers\API\AdminAdvertisingOpsController::class, 'storeExperiment'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::get('executive/overview', [\App\Http\Controllers\API\AdminExecutiveController::class, 'overview'])->middleware('explicit.permission:analytics.revenue.view');
        Route::post('executive/targets', [\App\Http\Controllers\API\AdminExecutiveController::class, 'saveTarget'])->middleware('explicit.permission:finance.budgets.manage');
        Route::get('enterprise/ops/overview', [\App\Http\Controllers\API\AdminEnterpriseOpsController::class, 'overview'])->middleware('explicit.permission:settings.general.manage');
        Route::post('enterprise/ops/transcode-profiles', [\App\Http\Controllers\API\AdminEnterpriseOpsController::class, 'saveTranscodeProfile'])->middleware('explicit.permission:media.processing.manage');
        Route::post('enterprise/ops/alert-thresholds', [\App\Http\Controllers\API\AdminEnterpriseOpsController::class, 'saveAlertThreshold'])->middleware('explicit.permission:operations.health.view');
        Route::post('enterprise/ops/feature-flags', [\App\Http\Controllers\API\AdminEnterpriseOpsController::class, 'saveFeatureFlag'])->middleware('explicit.permission:settings.general.manage');
        Route::put('enterprise/ops/platform-settings', [\App\Http\Controllers\API\AdminEnterpriseOpsController::class, 'savePlatformSettings'])->middleware('explicit.permission:settings.general.manage');
        Route::post('enterprise/ops/translations', [\App\Http\Controllers\API\AdminEnterpriseOpsController::class, 'saveTranslation'])->middleware('explicit.permission:settings.general.manage');
        Route::post('enterprise/ops/approval-policies', [\App\Http\Controllers\API\AdminEnterpriseOpsController::class, 'saveApprovalPolicy'])->middleware('explicit.permission:admin.roles.manage');
        Route::post('enterprise/ops/recurring-tasks', [\App\Http\Controllers\API\AdminEnterpriseOpsController::class, 'storeRecurringTask'])->middleware('explicit.permission:admin.tasks.create');
        Route::get('subscriptions/trial-policies', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'trialPolicies'])->middleware('explicit.permission:subscriptions.view');
        Route::post('subscriptions/trial-policies', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'storeTrialPolicy'])->middleware('explicit.permission:subscriptions.trials.manage');
        Route::put('subscriptions/trial-policies/{policy}', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'updateTrialPolicy'])->whereNumber('policy')->middleware('explicit.permission:subscriptions.trials.manage');
        Route::get('subscriptions/performance', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'performance'])->middleware('explicit.permission:subscriptions.view');
        Route::post('subscriptions/entitlement-simulation', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'simulate'])->middleware('explicit.permission:subscriptions.view');
        Route::get('subscriptions/coupons', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'coupons'])->middleware('explicit.permission:subscriptions.coupons.manage');
        Route::post('subscriptions/coupons', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'storeCoupon'])->middleware('explicit.permission:subscriptions.coupons.manage');
        Route::put('subscriptions/coupons/{coupon}', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'updateCoupon'])->middleware('explicit.permission:subscriptions.coupons.manage');
        Route::post('subscriptions/coupons/{coupon}/archive', [\App\Http\Controllers\API\AdminSubscriptionController::class, 'archiveCoupon'])->middleware('explicit.permission:subscriptions.coupons.manage');
        Route::get('finance/overview', [\App\Http\Controllers\API\AdminOperationsController::class, 'finance'])->middleware('explicit.permission:finance.payments.view');
        Route::get('finance/expenses/summary', [\App\Http\Controllers\API\AdminFinanceExpenseController::class, 'summary'])->middleware('explicit.permission:finance.expenses.view');
        Route::get('finance/expenses', [\App\Http\Controllers\API\AdminFinanceExpenseController::class, 'index'])->middleware('explicit.permission:finance.expenses.view');
        Route::post('finance/expenses', [\App\Http\Controllers\API\AdminFinanceExpenseController::class, 'store'])->middleware('explicit.permission:finance.expenses.manage');
        Route::post('finance/expenses/{claim}/review', [\App\Http\Controllers\API\AdminFinanceExpenseController::class, 'review'])->middleware('explicit.permission:finance.expenses.approve');
        Route::post('finance/expenses/{claim}/mark-paid', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'markExpensePaid'])->middleware('explicit.permission:finance.expenses.approve');
        Route::get('finance/accounting/overview', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'overview'])->middleware('explicit.permission:finance.accounting.view');
        Route::post('finance/accounting/periods', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'transitionPeriod'])->middleware('explicit.permission:finance.accounting.approve');
        Route::get('finance/accounting/tax-rules', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'taxRules'])->middleware('explicit.permission:finance.accounting.view');
        Route::post('finance/accounting/tax-rules', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'saveTaxRule'])->middleware('explicit.permission:finance.accounting.manage');
        Route::get('finance/accounting/settlements', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'settlements'])->middleware('explicit.permission:finance.accounting.view');
        Route::post('finance/accounting/settlements/import', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'importSettlement'])->middleware('explicit.permission:finance.accounting.manage');
        Route::post('finance/accounting/settlements/{batch}/post-gl', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'postSettlement'])->middleware('explicit.permission:finance.accounting.approve');
        Route::get('finance/accounting/gl', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'glEntries'])->middleware('explicit.permission:finance.accounting.view');
        Route::post('finance/accounting/gl', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'postGlJournal'])->middleware('explicit.permission:finance.accounting.manage');
        Route::get('finance/accounting/documents', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'documents'])->middleware('explicit.permission:finance.accounting.view');
        Route::post('finance/accounting/documents', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'storeDocument'])->middleware('explicit.permission:finance.accounting.manage');
        Route::post('finance/accounting/documents/{doc}/review', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'reviewDocument'])->middleware('explicit.permission:finance.accounting.approve');
        Route::post('finance/accounting/documents/{doc}/settle', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'settleDocument'])->middleware('explicit.permission:finance.accounting.approve');
        Route::get('finance/accounting/adjustments', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'adjustments'])->middleware('explicit.permission:finance.accounting.view');
        Route::post('finance/accounting/adjustments', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'storeAdjustment'])->middleware('explicit.permission:finance.accounting.manage');
        Route::post('finance/accounting/adjustments/{adjustment}/review', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'reviewAdjustment'])->middleware('explicit.permission:finance.accounting.approve');
        Route::get('finance/accounting/policies', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'policies'])->middleware('explicit.permission:finance.accounting.view');
        Route::post('finance/accounting/policies', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'savePolicy'])->middleware('explicit.permission:finance.accounting.manage');
        Route::get('finance/accounting/reconciliation-report', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'reconciliationReport'])->middleware('explicit.permission:finance.accounting.view');
        Route::get('finance/accounting/export', [\App\Http\Controllers\API\AdminFinanceAccountingController::class, 'exportGl'])->middleware('explicit.permission:finance.accounting.view');
        Route::get('finance/royalties/rules', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'rules'])->middleware('explicit.permission:finance.royalties.view');
        Route::post('finance/royalties/rules', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'storeRule'])->middleware('explicit.permission:finance.royalties.manage');
        Route::post('finance/royalties/rules/{rule}/approve', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'approveRule'])->middleware('explicit.permission:finance.royalties.approve');
        Route::get('finance/royalties/statements', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'statements'])->middleware('explicit.permission:finance.royalties.view');
        Route::post('finance/royalties/statements', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'generateStatement'])->middleware('explicit.permission:finance.royalties.manage');
        Route::post('finance/royalties/statements/{statement}/decision', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'approveAndSettleStatement'])->middleware('explicit.permission:finance.royalties.approve');
        Route::post('finance/royalties/statements/{statement}/adjustments', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'addAdjustment'])->middleware('explicit.permission:finance.royalties.manage');
        Route::get('finance/royalties/disputes', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'disputes'])->middleware('explicit.permission:finance.royalties.view');
        Route::post('finance/royalties/disputes', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'storeDispute'])->middleware('explicit.permission:finance.royalties.manage');
        Route::post('finance/royalties/disputes/{dispute}/resolve', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'resolveDispute'])->middleware('explicit.permission:finance.royalties.approve');
        Route::get('finance/royalties/acquisitions/{opportunity}/commercials', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'getAcquisitionCommercials'])->middleware('explicit.permission:finance.royalties.view');
        Route::post('finance/royalties/acquisitions/{opportunity}/obligations/{obligation}/fulfill', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'fulfillAcquisitionObligation'])->middleware('explicit.permission:finance.royalties.manage');
        Route::get('finance/royalties/partners/{partner}/commissions', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'listPartnerCommissions'])->middleware('explicit.permission:finance.royalties.view');
        Route::post('finance/royalties/partners/{partner}/commissions', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'storePartnerCommission'])->middleware('explicit.permission:finance.royalties.manage');
        Route::post('finance/royalties/commissions/{commission}/approve', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'approvePartnerCommission'])->middleware('explicit.permission:finance.royalties.approve');
        Route::get('finance/royalties/partners/{partner}/financial-summary', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'partnerFinancialSummary'])->middleware('explicit.permission:finance.royalties.view');
        Route::post('content/acquisition/opportunities/{opportunity}/commercials', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'saveAcquisitionCommercials'])->middleware('explicit.permission:licensing.acquisition.manage');
        Route::post('content/acquisition/opportunities/{opportunity}/commercials/approve', [\App\Http\Controllers\API\AdminRoyaltyController::class, 'approveAcquisitionCommercials'])->middleware('explicit.permission:licensing.acquisition.approve');
        Route::get('finance/budgets', [\App\Http\Controllers\API\AdminFinanceBudgetController::class, 'index'])->middleware('explicit.permission:finance.budgets.view');
        Route::post('finance/budgets', [\App\Http\Controllers\API\AdminFinanceBudgetController::class, 'store'])->middleware('explicit.permission:finance.budgets.manage');
        Route::post('finance/budgets/{version}/review', [\App\Http\Controllers\API\AdminFinanceBudgetController::class, 'review'])->middleware('explicit.permission:finance.budgets.approve');
        Route::get('finance/dashboard', [\App\Http\Controllers\API\AdminFinanceController::class, 'overview'])->middleware('explicit.permission:finance.payments.view');
        Route::get('finance/payments', [\App\Http\Controllers\API\AdminFinanceController::class, 'payments'])->middleware('explicit.permission:finance.payments.view');
        Route::get('finance/payments/export', [\App\Http\Controllers\API\AdminFinanceController::class, 'export'])->middleware('explicit.permission:finance.reports.export');
        Route::get('finance/payments/{payment}/invoice', [\App\Http\Controllers\API\AdminFinanceController::class, 'invoice'])->middleware('explicit.permission:finance.invoices.view');
        Route::post('finance/payments/{payment}/reconcile', [\App\Http\Controllers\API\AdminFinanceController::class, 'reconcilePayment'])->middleware('explicit.permission:finance.reconciliation.view');
        Route::post('finance/payments/{payment}/recover', [\App\Http\Controllers\API\AdminFinanceGatewayController::class, 'recoverPayment'])->middleware('explicit.permission:finance.reconciliation.view');
        Route::post('finance/payments/{payment}/risk-review', [\App\Http\Controllers\API\AdminFinanceGatewayController::class, 'riskReview'])->middleware('explicit.permission:finance.refunds.approve');
        Route::get('finance/payments/{payment}', [\App\Http\Controllers\API\AdminFinanceController::class, 'paymentDetail'])->middleware('explicit.permission:finance.payments.view');
        Route::get('finance/refunds', [\App\Http\Controllers\API\AdminFinanceRefundController::class, 'refunds'])->middleware('explicit.permission:finance.payments.view');
        Route::post('finance/refunds', [\App\Http\Controllers\API\AdminFinanceRefundController::class, 'requestRefund'])->middleware('explicit.permission:finance.refunds.request');
        Route::post('finance/refunds/{refund}/review', [\App\Http\Controllers\API\AdminFinanceRefundController::class, 'reviewRefund'])->middleware('explicit.permission:finance.refunds.approve');
        Route::post('finance/refunds/{refund}/execute', [\App\Http\Controllers\API\AdminFinanceRefundController::class, 'executeRefund'])->middleware('explicit.permission:finance.refunds.approve');
        Route::get('finance/disputes', [\App\Http\Controllers\API\AdminFinanceController::class, 'disputes'])->middleware('explicit.permission:finance.payments.view');
        Route::get('finance/failed-events', [\App\Http\Controllers\API\AdminFinanceController::class, 'failedProviderEvents'])->middleware('explicit.permission:finance.payments.view');
        Route::get('finance/reconciliation', [\App\Http\Controllers\API\AdminFinanceController::class, 'reconciliation'])->middleware('explicit.permission:finance.reconciliation.view');
        Route::post('finance/reconciliation/batch', [\App\Http\Controllers\API\AdminFinanceController::class, 'batchReconcile'])->middleware('explicit.permission:finance.reconciliation.view');
        Route::get('finance/reconciliation/history', [\App\Http\Controllers\API\AdminFinanceController::class, 'reconciliationHistory'])->middleware('explicit.permission:finance.reconciliation.view');
        Route::get('finance/reports', [\App\Http\Controllers\API\AdminFinanceController::class, 'report'])->middleware('explicit.permission:finance.reconciliation.view');
        Route::get('finance/sslcommerz/settings', [\App\Http\Controllers\API\AdminFinanceGatewayController::class, 'sslcommerzSettings'])->middleware('explicit.permission:finance.payments.view');
        Route::put('finance/sslcommerz/settings', [\App\Http\Controllers\API\AdminFinanceGatewayController::class, 'updateSslcommerzSettings'])->middleware('explicit.permission:settings.integrations.manage');
        Route::get('settings/integrations', [\App\Http\Controllers\API\AdminIntegrationSettingsController::class, 'show'])->middleware('explicit.permission:settings.integrations.manage');
        Route::put('settings/integrations', [\App\Http\Controllers\API\AdminIntegrationSettingsController::class, 'update'])->middleware('explicit.permission:settings.integrations.manage');
        Route::get('finance/refunds/{refund}/status', [\App\Http\Controllers\API\AdminFinanceRefundController::class, 'refundStatus'])->whereNumber('refund')->middleware('explicit.permission:finance.payments.view');
        Route::get('marketing/overview', [\App\Http\Controllers\API\AdminOperationsController::class, 'marketing'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::get('marketing/dashboard', [\App\Http\Controllers\API\AdminMarketingController::class, 'overview'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::get('marketing/campaigns', [\App\Http\Controllers\API\AdminMarketingController::class, 'campaigns'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::post('marketing/campaigns', [\App\Http\Controllers\API\AdminMarketingController::class, 'createCampaign'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::put('marketing/campaigns/{campaign}', [\App\Http\Controllers\API\AdminMarketingController::class, 'updateCampaign'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::post('marketing/campaigns/{campaign}/submit', [\App\Http\Controllers\API\AdminMarketingController::class, 'submitForApproval'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::post('marketing/campaigns/{campaign}/approve', [\App\Http\Controllers\API\AdminMarketingController::class, 'approveCampaign'])->middleware('explicit.permission:marketing.campaigns.approve');
        Route::post('marketing/campaigns/{campaign}/reject', [\App\Http\Controllers\API\AdminMarketingController::class, 'rejectCampaign'])->middleware('explicit.permission:marketing.campaigns.approve');
        Route::post('marketing/campaigns/{campaign}/schedule', [\App\Http\Controllers\API\AdminMarketingController::class, 'scheduleCampaign'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::post('marketing/campaigns/{campaign}/pause', [\App\Http\Controllers\API\AdminMarketingController::class, 'pauseCampaign'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::get('marketing/campaigns/{campaign}/analytics', [\App\Http\Controllers\API\AdminMarketingController::class, 'analytics'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::get('marketing/segments', [\App\Http\Controllers\API\AdminMarketingController::class, 'segments'])->middleware('explicit.permission:marketing.campaigns.manage');
        Route::get('marketing/banners', [\App\Http\Controllers\API\AdminMarketingController::class, 'banners'])->middleware('explicit.permission:marketing.banners.manage');
        Route::get('marketing/banners/content-types', [\App\Http\Controllers\API\AdminMarketingController::class, 'bannerContentTypes'])->middleware('explicit.permission:marketing.banners.manage');
        Route::post('marketing/banners/artwork', [\App\Http\Controllers\API\AdminMarketingController::class, 'uploadBannerArtwork'])->middleware(['explicit.permission:marketing.banners.manage', 'throttle:20,1']);
        Route::get('marketing/homepage', [\App\Http\Controllers\API\AdminMarketingController::class, 'homepageConfig'])->middleware('explicit.permission:marketing.banners.manage');
        Route::get('marketing/homepage/catalog', [\App\Http\Controllers\API\AdminMarketingController::class, 'homepageCatalog'])->middleware('explicit.permission:marketing.banners.manage');
        Route::put('marketing/homepage', [\App\Http\Controllers\API\AdminMarketingController::class, 'updateHomepageConfig'])->middleware('explicit.permission:marketing.banners.manage');
        Route::post('marketing/homepage/draft', [\App\Http\Controllers\API\AdminMarketingController::class, 'saveHomepageDraft'])->middleware('explicit.permission:marketing.banners.manage');
        Route::post('marketing/homepage/preview', [\App\Http\Controllers\API\AdminMarketingController::class, 'previewHomepage'])->middleware('explicit.permission:marketing.banners.manage');
        Route::post('marketing/homepage/schedule', [\App\Http\Controllers\API\AdminMarketingController::class, 'scheduleHomepage'])->middleware('explicit.permission:marketing.banners.manage');
        Route::get('marketing/homepage/revisions', [\App\Http\Controllers\API\AdminMarketingController::class, 'homepageRevisions'])->middleware('explicit.permission:marketing.banners.manage');
        Route::post('marketing/homepage/revisions/{revision}/rollback', [\App\Http\Controllers\API\AdminMarketingController::class, 'rollbackHomepageRevision'])->whereUuid('revision')->middleware('explicit.permission:marketing.banners.manage');
        Route::post('marketing/banners', [\App\Http\Controllers\API\AdminMarketingController::class, 'saveBanner'])->middleware('explicit.permission:marketing.banners.manage');
        Route::put('marketing/banners/{banner}', [\App\Http\Controllers\API\AdminMarketingController::class, 'saveBanner'])->middleware('explicit.permission:marketing.banners.manage');
        Route::delete('marketing/banners/{banner}', [\App\Http\Controllers\API\AdminMarketingController::class, 'deleteBanner'])->middleware('explicit.permission:marketing.banners.manage');
        Route::get('analytics/overview', [\App\Http\Controllers\API\AdminAnalyticsController::class, 'dashboard']);
        Route::get('analytics/realtime', [\App\Http\Controllers\API\AdminAnalyticsController::class, 'realtime']);
        Route::get('analytics/export', [\App\Http\Controllers\API\AdminAnalyticsController::class, 'exportCsv'])->middleware('explicit.permission:analytics.export');
        Route::get('analytics/reports', [\App\Http\Controllers\API\AdminAnalyticsController::class, 'reports'])->middleware('explicit.permission:analytics.export');
        Route::post('analytics/reports', [\App\Http\Controllers\API\AdminAnalyticsController::class, 'scheduleReport'])->middleware('explicit.permission:analytics.export');
        Route::post('analytics/reports/{report}/cancel', [\App\Http\Controllers\API\AdminAnalyticsController::class, 'cancelReport'])->whereNumber('report')->middleware('explicit.permission:analytics.export');
        Route::get('analytics/reports/{report}', [\App\Http\Controllers\API\AdminAnalyticsController::class, 'report'])->whereNumber('report')->middleware('explicit.permission:analytics.export');
        Route::get('analytics/reports/{run}/download', [\App\Http\Controllers\API\AdminAnalyticsController::class, 'downloadReportRun'])->whereNumber('run')->middleware('explicit.permission:analytics.export');
        Route::prefix('analytics/hub')->group(function (): void {
            Route::get('metric-definitions', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'metricDefinitions']);
            Route::get('content', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'content'])->middleware('explicit.permission:analytics.content.view');
            Route::get('content/search', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'contentSearch'])->middleware('explicit.permission:analytics.content.view');
            Route::get('content/preview-position', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'previewPosition'])->middleware('explicit.permission:analytics.content.view');
            Route::get('content/retention', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'retention'])->middleware('explicit.permission:analytics.content.view');
            Route::get('content/series/{entertainment}/progression', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'seriesProgression'])->middleware('explicit.permission:analytics.content.view');
            Route::get('content/profitability', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'profitability'])->middleware('explicit.permission:analytics.revenue.view');
            Route::post('content/costs', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'storeCost'])->middleware('explicit.permission:finance.budgets.manage');
            Route::get('attribution-policies', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'attributionPolicies'])->middleware('explicit.permission:analytics.revenue.view');
            Route::put('attribution-policies/{policyKey}', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'saveAttributionPolicy'])->middleware('explicit.permission:finance.budgets.manage');
            Route::get('revenue', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'revenue'])->middleware('explicit.permission:analytics.revenue.view');
            Route::get('subscribers', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'subscribers'])->middleware('explicit.permission:analytics.subscriptions.view');
            Route::get('audience', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'audience'])->middleware('explicit.permission:analytics.audience.view');
            Route::get('streaming', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'streaming'])->middleware('explicit.permission:analytics.playback.view');
            Route::get('commercial', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'commercial'])->middleware('explicit.permission:finance.royalties.view');
            Route::get('domain-summary', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'domainSummary']);
            Route::get('entity', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'entityAnalytics']);
            Route::get('custom-dashboards', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'dashboards']);
            Route::get('custom-dashboards/metric-widget', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'metricWidget']);
            Route::post('custom-dashboards', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'storeDashboard']);
            Route::put('custom-dashboards/{dashboard}', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'updateDashboard'])->whereUuid('dashboard');
            Route::delete('custom-dashboards/{dashboard}', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'deleteDashboard'])->whereUuid('dashboard');
            Route::get('alerts', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'alerts'])->middleware('explicit.permission:operations.health.view');
            Route::post('alerts/rules', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'storeAlertRule'])->middleware('explicit.permission:operations.incidents.manage');
            Route::post('alerts/events/{event}/decide', [\App\Http\Controllers\API\AdminEnterpriseAnalyticsController::class, 'decideAlertEvent'])->whereUuid('event')->middleware('explicit.permission:operations.incidents.manage');
        });
        Route::get('operations/overview', [\App\Http\Controllers\API\AdminOperationsController::class, 'operations'])->middleware('explicit.permission:operations.health.view');
        Route::prefix('operations')->group(function (): void {
            Route::get('health', [\App\Http\Controllers\API\AdminTechnicalOperationsController::class, 'health'])->middleware('explicit.permission:operations.health.view');
            Route::get('playback', [\App\Http\Controllers\API\AdminTechnicalOperationsController::class, 'playback'])->middleware('explicit.permission:analytics.playback.view');
            Route::get('logs', [\App\Http\Controllers\API\AdminTechnicalOperationsController::class, 'logs'])->middleware('explicit.permission:operations.logs.view');
            Route::get('jobs', [\App\Http\Controllers\API\AdminTechnicalOperationsController::class, 'jobs'])->middleware('explicit.permission:operations.jobs.view');
            Route::post('jobs/{job}/retry', [\App\Http\Controllers\API\AdminTechnicalOperationsController::class, 'retryJob'])->middleware('explicit.permission:operations.jobs.retry');
            Route::get('incidents', [\App\Http\Controllers\API\AdminTechnicalOperationsController::class, 'incidents'])->middleware('explicit.permission:operations.incidents.manage');
            Route::post('incidents', [\App\Http\Controllers\API\AdminTechnicalOperationsController::class, 'createIncident'])->middleware('explicit.permission:operations.incidents.manage');
            Route::patch('incidents/{incident}', [\App\Http\Controllers\API\AdminTechnicalOperationsController::class, 'updateIncident'])->whereNumber('incident')->middleware('explicit.permission:operations.incidents.manage');
        });

        Route::prefix('support')->group(function (): void {
            Route::get('overview', [\App\Http\Controllers\API\AdminSupportController::class, 'overview'])->middleware('explicit.permission:support.tickets.manage');
            Route::get('response-templates', [\App\Http\Controllers\API\AdminSupportResponseTemplateController::class, 'index'])->middleware('explicit.permission:support.templates.view');
            Route::post('response-templates', [\App\Http\Controllers\API\AdminSupportResponseTemplateController::class, 'store'])->middleware('explicit.permission:support.templates.manage');
            Route::put('response-templates/{template}', [\App\Http\Controllers\API\AdminSupportResponseTemplateController::class, 'update'])->middleware('explicit.permission:support.templates.manage');
            Route::get('sla-policies', [\App\Http\Controllers\API\AdminSupportController::class, 'slaPolicies'])->middleware('explicit.permission:support.sla.manage');
            Route::put('sla-policies/{category}/{priority}', [\App\Http\Controllers\API\AdminSupportController::class, 'saveSlaPolicy'])->middleware('explicit.permission:support.sla.manage');
            Route::get('customers', [\App\Http\Controllers\API\AdminSupportController::class, 'customers'])->middleware('explicit.permission:support.accounts.view');
            Route::get('customers/{customer}', [\App\Http\Controllers\API\AdminSupportController::class, 'customer'])->whereNumber('customer')->middleware('explicit.permission:support.accounts.view');
            Route::get('customers/{customer}/payments', [\App\Http\Controllers\API\AdminSupportController::class, 'payments'])->whereNumber('customer')->middleware('explicit.permission:support.payments.view');
            Route::get('customers/{customer}/devices', [\App\Http\Controllers\API\AdminSupportController::class, 'devices'])->whereNumber('customer')->middleware('explicit.permission:support.devices.view');
            Route::get('customers/{customer}/playback', [\App\Http\Controllers\API\AdminSupportController::class, 'playback'])->whereNumber('customer')->middleware('explicit.permission:support.playback.view');
            Route::post('customers/{customer}/playback-sessions/{session}/revoke', [\App\Http\Controllers\API\AdminSupportController::class, 'revokePlaybackSession'])->whereNumber(['customer', 'session'])->middleware('explicit.permission:support.sessions.revoke');
            Route::post('customers/{customer}/devices/{device}/revoke', [\App\Http\Controllers\API\AdminSupportController::class, 'revokeDeviceSession'])->whereNumber(['customer', 'device'])->middleware('explicit.permission:support.sessions.revoke');
            Route::get('tickets', [\App\Http\Controllers\API\AdminSupportController::class, 'tickets'])->middleware('explicit.permission:support.tickets.manage');
            Route::get('assignees', [\App\Http\Controllers\API\AdminSupportController::class, 'assignees'])->middleware('explicit.permission:support.tickets.manage');
            Route::post('tickets', [\App\Http\Controllers\API\AdminSupportController::class, 'createTicket'])->middleware('explicit.permission:support.tickets.manage');
            Route::get('tickets/{ticket}', [\App\Http\Controllers\API\AdminSupportController::class, 'showTicket'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::patch('tickets/{ticket}', [\App\Http\Controllers\API\AdminSupportController::class, 'updateTicket'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::post('tickets/{ticket}/notes', [\App\Http\Controllers\API\AdminSupportController::class, 'addNote'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::post('tickets/{ticket}/first-response', [\App\Http\Controllers\API\AdminSupportController::class, 'logFirstResponse'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::post('tickets/{ticket}/escalate', [\App\Http\Controllers\API\AdminSupportController::class, 'escalate'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::post('tickets/{ticket}/reply', [\App\Http\Controllers\API\AdminSupportController::class, 'reply'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::get('tickets/{ticket}/attachments', [\App\Http\Controllers\API\AdminSupportController::class, 'attachments'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::post('tickets/{ticket}/attachments', [\App\Http\Controllers\API\AdminSupportController::class, 'uploadAttachment'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::get('tickets/{ticket}/attachments/{attachment}/download', [\App\Http\Controllers\API\AdminSupportController::class, 'downloadAttachment'])->whereNumber('ticket')->whereUuid('attachment')->middleware('explicit.permission:support.tickets.manage');
            Route::post('tickets/{ticket}/attachments/{attachment}/quarantine', [\App\Http\Controllers\API\AdminSupportController::class, 'quarantineAttachment'])->whereNumber('ticket')->whereUuid('attachment')->middleware('explicit.permission:support.tickets.manage');
            Route::get('tickets/{ticket}/survey', [\App\Http\Controllers\API\AdminSupportController::class, 'survey'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::post('tickets/{ticket}/survey', [\App\Http\Controllers\API\AdminSupportController::class, 'submitSurvey'])->whereNumber('ticket')->middleware('explicit.permission:support.tickets.manage');
            Route::post('sla/escalate-breached', [\App\Http\Controllers\API\AdminSupportController::class, 'escalateBreachedSla'])->middleware('explicit.permission:support.sla.manage');
        });
    });
});

Route::get('admin/media/assets/{asset}/preview/{file}', [\App\Http\Controllers\API\AdminMediaArtworkController::class, 'previewFile'])
    ->where('file', '.*')->middleware('signed')->name('admin.media.preview.file');

Route::post('/store-access-token', [SettingController::class, 'storeToken']);
Route::post('/token-revoke', [SettingController::class, 'revokeToken']);
Route::get('get-tranding-data', [DashboardController::class, 'getTrandingData']);
Route::get('v3/image-blurhash', [ImageBlurHashController::class, 'show'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:300,1');

Route::get('v2/dashboard-detail-data', [DashboardController::class, 'DashboardDetailDataV2']);
Route::get('v2/dashboard-detail', [DashboardController::class, 'DashboardDetailV2']);
Route::get('v2/episode-details', [EntertainmentsController::class, 'episodeDetailsV2']);
Route::get('v2/livetv-dashboard', [LiveTVsController::class, 'liveTvDashboardV2']);
Route::get('v2/tvshow-details', [EntertainmentsController::class, 'tvshowDetailsV2']);
Route::get('v2/movie-details', [EntertainmentsController::class, 'movieDetailsV2']);

Route::get('v2/pay-per-view-list', [DashboardController::class, 'getPayPerViewUnlockedContent']);

// Episode / TV Show helpers
Route::get('tvshows/{tvshow}/plan-level', function ($tvshowId) {
    $tvshow = \Modules\Entertainment\Models\Entertainment::with('plan')->find($tvshowId);
    if (!$tvshow || !$tvshow->plan) {
        return response()->json(['level' => null]);
    }
    return response()->json(['level' => (int) $tvshow->plan->level]);
});

Route::middleware(['auth:sanctum', 'checkApiDevice', 'throttle:api'])->group(function () {
    Route::get('logout', [AuthController::class, 'logout']);
    Route::get('user-detail', [AuthController::class, 'userDetails']);
    Route::post('/web-qr-scan', [WebQrLoginController::class, 'scan'])->name('api.web-qr.scan');

    Route::apiResource('setting', SettingController::class);
    Route::apiResource('notification', NotificationsController::class);

    Route::get('notification-list', [NotificationsController::class, 'notificationList']);
    Route::get('notification-count', [NotificationsController::class, 'notificationCount']);
    Route::post('notification-mark-all-read', [NotificationsController::class, 'markAllAsRead']);
    Route::post('notification/{id}/mark-read', [NotificationsController::class, 'markAsRead']);


    Route::get('gallery-list', [DashboardController::class, 'globalGallery']);
    Route::get('search-list', [DashboardController::class, 'searchList']);
    Route::post('update-profile', [AuthController::class, 'updateProfile']);

    Route::post('change-password', [AuthController::class, 'changePassword']);
    Route::post('delete-account', [AuthController::class, 'deleteAccount']);

    Route::get('unlocked-content', [PayPerViewPaymentController::class, 'allUnlockVideos']);

    Route::get('download-invoice/{id}', [InvoiceController::class, 'download']);
    Route::get('download-payment-invoice/{paymentId}', [InvoiceController::class, 'downloadPaymentInvoice']);
    Route::get('pay-per-view-invoice/{id}', [InvoiceController::class, 'downloadPayPerViewInvoice']);



    ### v2 api`s

    Route::get('v2/profile-details', [UserController::class, 'profileDetailsV2']);

    Route::post('/change-pin', [AuthController::class, 'changePin'])->name('change-pin');

    Route::get('/send-otp', [AuthController::class, 'sendOtp'])->name('send-otp')->middleware('throttle:1,1'); // 1 request per minute
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->name('verify-otp')->middleware('throttle:5,1'); // 5 attempts per minute
    
    Route::post('/verify-pin', [AuthController::class, 'verifyPin'])->name('verify-pin');

    Route::post('/update-parental-lock', [AuthController::class, 'changeParentalLock'])->name('update-parental-lock');
    Route::post('/tv/confrim-session', [TvAuthController::class, 'confirmSession'])->name('confirmSession');

});

Route::prefix('v3')->middleware(['throttle:api'])->group(function () {
    Route::match(['get', 'post'], 'payments/sslcommerz/success', [\App\Http\Controllers\API\SslcommerzCallbackController::class, 'success']);
    Route::match(['get', 'post'], 'payments/sslcommerz/fail', [\App\Http\Controllers\API\SslcommerzCallbackController::class, 'fail']);
    Route::match(['get', 'post'], 'payments/sslcommerz/cancel', [\App\Http\Controllers\API\SslcommerzCallbackController::class, 'cancel']);
    Route::get('/payment-methods', [APISettingController::class, 'getPaymentMethods'])->name('payment.methods');
    Route::get('app-configuration', [APISettingController::class, 'appConfiguratonV3']);
    Route::get('platform-runtime', [\App\Http\Controllers\API\PublicExperienceController::class, 'runtimeConfig']);
    Route::get('ads/display', [\App\Http\Controllers\API\PublicExperienceController::class, 'activeDisplayAds']);
    Route::post('ads/events', [\App\Http\Controllers\API\PublicExperienceController::class, 'trackAdEvent'])->middleware('throttle:120,1');
    Route::get('homepage/experiment', [\App\Http\Controllers\API\PublicExperienceController::class, 'homepageExperiment']);
    Route::get('content-details', [EntertainmentsController::class, 'contentDetailsV3']);
    Route::get('dashboard-detail', [DashboardController::class, 'DashboardDetailV3']);
    Route::get('dashboard-detail-data', [DashboardController::class, 'DashboardDetailDataV3']);
    Route::get('livetv-dashboard', [LiveTVsController::class, 'liveTvDashboardV3']);
    Route::get('pay-per-view-list', [DashboardController::class, 'getPayPerViewUnlockedContentV3']);
    Route::get('banner-data', [DashboardController::class, 'getEntertainmentDataV3']);
    Route::get('cast-details', [CastCrewController::class, 'castCrewDetailsV3'])->name('api.cast_crew_details_v3');

    // Web & Client Subscription / Pricing APIs
    Route::get('subscription/plans', [WebPaymentApiController::class, 'getPlans']);
    Route::post('subscription/calculate-price', [WebPaymentApiController::class, 'calculateSubscriptionPrice']);
    Route::post('coupon/validate', [WebPaymentApiController::class, 'validateCoupon']);

    // Web & Client Pay-Per-View Pricing
    Route::post('pay-per-view/calculate-price', [WebPaymentApiController::class, 'calculatePayPerViewPrice']);

    // Pages & Policies (Terms, Privacy, About)
    Route::get('faqs', [\App\Http\Controllers\API\PublicFaqController::class, 'index']);
    Route::get('pages/{slug}', [PageApiController::class, 'getPageDetails']);
});
Route::prefix('v3')->middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('profile-details', [UserController::class, 'profileDetailsV3'])->name('api.v3.profile-details');
    Route::get('rented-content-list', [PayPerViewPaymentController::class, 'allUnlockVideosV3']);
    Route::post('delete-notification', [NotificationsController::class, 'deleteNotification']);

    // Authenticated User Subscription Management & Checkout
    Route::get('user/subscription', [WebPaymentApiController::class, 'getUserSubscription']);
    Route::get('user/billing-history', [WebPaymentApiController::class, 'getBillingHistory']);
    Route::post('subscription/cancel', [WebPaymentApiController::class, 'cancelSubscription']);
    Route::post('subscription/process-payment', [WebPaymentApiController::class, 'processSubscriptionPayment']);
    Route::get('subscription/trial-eligibility', [WebPaymentApiController::class, 'getTrialEligibility']);
    Route::post('subscription/trial-enrollment', [WebPaymentApiController::class, 'createTrialEnrollment']);
    Route::post('subscription/verify-payment', [WebPaymentApiController::class, 'verifySubscriptionPayment']);
    Route::post('mobile/payment-intent', [WebPaymentApiController::class, 'createMobilePaymentIntent']);
    Route::post('mobile/verify-payment-intent', [WebPaymentApiController::class, 'verifyMobilePaymentIntent']);
    Route::get('payments/sslcommerz/status/{tranId}', [\App\Http\Controllers\API\SslcommerzCallbackController::class, 'transactionStatus']);

    // Authenticated Pay-Per-View Checkout & Verification
    Route::post('pay-per-view/process-payment', [WebPaymentApiController::class, 'processPayPerViewPayment']);
    Route::post('pay-per-view/verify-payment', [WebPaymentApiController::class, 'verifyPayPerViewPayment']);

    // Playback URLs are returned only after Laravel verifies profile ownership and entitlement.
    Route::post('playback/details', [PlaybackSessionController::class, 'playbackDetails'])->middleware('throttle:30,1');
    Route::post('playback/drm-license', [\App\Http\Controllers\API\AdminDrmController::class, 'issueLicense'])->middleware('throttle:60,1');
    Route::post('playback/diagnostics', [\App\Http\Controllers\API\PlaybackDiagnosticsController::class, 'store'])->middleware('throttle:30,1');
    Route::post('playback/sessions/{sessionId}/heartbeat', [PlaybackSessionController::class, 'heartbeatPlayback'])->whereUuid('sessionId')->middleware('throttle:120,1');
    Route::post('playback/sessions/{sessionId}/end', [PlaybackSessionController::class, 'endPlayback'])->whereUuid('sessionId')->middleware('throttle:30,1');
});


Route::post('webhooks/sslcommerz/ipn', [\App\Http\Controllers\API\SslcommerzCallbackController::class, 'ipn'])->middleware('throttle:60,1');
Route::get('app-configuration', [APISettingController::class, 'appConfiguraton']);
Route::get('v3/playback/media/{assetId}/{file}', [Modules\Entertainment\Http\Controllers\API\PlaybackMediaController::class, 'show'])
    ->where('file', '.*')->middleware('signed')->name('playback.media');
Route::get('v3/playback/bunny-manifest/{assetId}', [Modules\Entertainment\Http\Controllers\API\PlaybackMediaController::class, 'bunnyManifest'])
    ->middleware('signed')->name('playback.bunny-manifest');

Route::prefix('tv')->group(function () {
    Route::get('/initiate-session', [TvAuthController::class, 'initiateSession']);
    Route::post('/check-session', [TvAuthController::class, 'checkSession']);
});


/*
| Short Drama add-on installer — registered in the main app so it works when
| the ShortDrama module is not yet installed or enabled.
*/
Route::prefix('admin/short-drama/installer')->middleware(['auth:sanctum', 'throttle:api', 'can:manage-short-drama-admin'])->group(function () {
    Route::get('status', [App\Http\Controllers\API\Admin\ShortDramaPluginInstallerController::class, 'status']);
    Route::post('install', [App\Http\Controllers\API\Admin\ShortDramaPluginInstallerController::class, 'install']);
    Route::delete('uninstall', [App\Http\Controllers\API\Admin\ShortDramaPluginInstallerController::class, 'uninstall']);
});
