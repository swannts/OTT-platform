<?php

namespace App\Providers;

use App\Contracts\Repositories\AdminAuditRepositoryInterface;
use App\Contracts\Repositories\EnterpriseAnalyticsRepositoryInterface;
use App\Contracts\Services\AnalyticsIngestionServiceInterface;
use App\Contracts\Services\EnterpriseAnalyticsHubServiceInterface;
use App\Repositories\Analytics\EnterpriseAnalyticsRepository;
use App\Services\Analytics\AnalyticsIngestionService;
use App\Services\Analytics\EnterpriseAnalyticsHubService;
use App\Contracts\Repositories\AdminAuthRepositoryInterface;
use App\Contracts\Repositories\AdminCmsFaqRepositoryInterface;
use App\Contracts\Repositories\AdminCmsPageRepositoryInterface;
use App\Contracts\Repositories\AdminCustomerRepositoryInterface;
use App\Contracts\Repositories\AdminInvitationRepositoryInterface;
use App\Contracts\Repositories\AdminNotificationsRepositoryInterface;
use App\Contracts\Repositories\AdminPermissionRepositoryInterface;
use App\Contracts\Repositories\AdminRoleRepositoryInterface;
use App\Contracts\Repositories\AdminStaffRepositoryInterface;
use App\Contracts\Repositories\AdvertisingOpsRepositoryInterface;
use App\Contracts\Repositories\AnalyticsReportRepositoryInterface;
use App\Contracts\Repositories\CatalogImportRunRepositoryInterface;
use App\Contracts\Repositories\CatalogRepositoryInterface;
use App\Contracts\Repositories\ContentAcquisitionRepositoryInterface;
use App\Contracts\Repositories\ContentArchiveRepositoryInterface;
use App\Contracts\Repositories\ContentLicensingRepositoryInterface;
use App\Contracts\Repositories\ContentReleaseCalendarRepositoryInterface;
use App\Contracts\Repositories\ContentRightsRepositoryInterface;
use App\Contracts\Repositories\ContentSuitabilityRepositoryInterface;
use App\Contracts\Repositories\ContentWorkflowRepositoryInterface;
use App\Contracts\Repositories\DrmRepositoryInterface;
use App\Contracts\Repositories\EnterpriseOpsRepositoryInterface;
use App\Contracts\Repositories\ExecutiveAnalyticsRepositoryInterface;
use App\Contracts\Repositories\FinanceAccountingRepositoryInterface;
use App\Contracts\Repositories\FinanceBudgetRepositoryInterface;
use App\Contracts\Repositories\FinanceExpenseRepositoryInterface;
use App\Contracts\Repositories\FinanceRefundRepositoryInterface;
use App\Contracts\Repositories\FinanceRepositoryInterface;
use App\Contracts\Repositories\GeneralSettingsRepositoryInterface;
use App\Contracts\Repositories\LiveTvOperationsRepositoryInterface;
use App\Contracts\Repositories\MediaArtworkRepositoryInterface;
use App\Contracts\Repositories\MediaAssetRepositoryInterface;
use App\Contracts\Repositories\MediaProcessingRepositoryInterface;
use App\Contracts\Repositories\MediaQualityRepositoryInterface;
use App\Contracts\Repositories\MediaSavedSearchRepositoryInterface;
use App\Contracts\Repositories\MediaStorageRepositoryInterface;
use App\Contracts\Repositories\MediaUploadBatchRepositoryInterface;
use App\Contracts\Repositories\MediaUploadRepositoryInterface;
use App\Contracts\Repositories\NotificationTemplateRepositoryInterface;
use App\Contracts\Repositories\OperationsSummaryRepositoryInterface;
use App\Contracts\Repositories\PayPerViewOperationsRepositoryInterface;
use App\Contracts\Repositories\RoyaltyRepositoryInterface;
use App\Contracts\Repositories\SecurityGovernanceRepositoryInterface;
use App\Contracts\Repositories\SubscriptionOpsRepositoryInterface;
use App\Contracts\Repositories\SubscriptionRepositoryInterface;
use App\Contracts\Repositories\SupportRepositoryInterface;
use App\Contracts\Repositories\SupportResponseTemplateRepositoryInterface;
use App\Contracts\Repositories\MarketingRepositoryInterface;
use App\Contracts\Repositories\TechnicalOperationsRepositoryInterface;
use App\Contracts\Repositories\MarketingConsentRepositoryInterface;
use App\Contracts\Repositories\PublicBlogRepositoryInterface;
use App\Contracts\Repositories\PublicExperienceRepositoryInterface;
use App\Contracts\Repositories\VastCampaignRepositoryInterface;
use App\Contracts\Repositories\VideoCatalogRepositoryInterface;
use App\Contracts\Services\AdminApprovalInboxServiceInterface;
use App\Contracts\Services\AdminAdvertisingOpsServiceInterface;
use App\Contracts\Services\AdminAutomationServiceInterface;
use App\Contracts\Services\AdminCmsBlogServiceInterface;
use App\Contracts\Services\AdminCmsFaqServiceInterface;
use App\Contracts\Services\AdminCmsPageServiceInterface;
use App\Contracts\Services\AdminContentAcquisitionServiceInterface;
use App\Contracts\Services\AdminCustomerServiceInterface;
use App\Contracts\Services\AdminSecurityGovernanceServiceInterface;
use App\Contracts\Services\AdminContentArchiveServiceInterface;
use App\Contracts\Services\AdminContentLicensingServiceInterface;
use App\Contracts\Services\AdminContentRightsServiceInterface;
use App\Contracts\Services\AdminContentSuitabilityServiceInterface;
use App\Contracts\Services\AdminContentWorkflowServiceInterface;
use App\Contracts\Services\AdminEnterpriseOpsServiceInterface;
use App\Contracts\Services\AdminFinanceAccountingServiceInterface;
use App\Contracts\Services\AdminFinanceBudgetServiceInterface;
use App\Contracts\Services\AdminFinanceExpenseServiceInterface;
use App\Contracts\Services\AdminFinanceGatewayServiceInterface;
use App\Contracts\Services\AdminFinanceRefundServiceInterface;
use App\Contracts\Services\AdminFinanceServiceInterface;
use App\Contracts\Services\AdminLiveTvOperationsServiceInterface;
use App\Contracts\Services\AdminOperationsSummaryServiceInterface;
use App\Contracts\Services\AdminPayPerViewOperationsServiceInterface;
use App\Contracts\Services\AdminRoyaltyServiceInterface;
use App\Contracts\Services\AdminSubscriptionOpsServiceInterface;
use App\Contracts\Services\AdminSubscriptionServiceInterface;
use App\Contracts\Services\AdminSupportResponseTemplateServiceInterface;
use App\Contracts\Services\AdminSupportServiceInterface;
use App\Contracts\Services\AdminTaskServiceInterface;
use App\Contracts\Services\AdminAnalyticsOpsServiceInterface;
use App\Contracts\Services\AdminAuditServiceInterface;
use App\Contracts\Services\AdminAuthServiceInterface;
use App\Contracts\Services\AdminGeneralSettingsServiceInterface;
use App\Contracts\Services\AdminInvitationServiceInterface;
use App\Contracts\Services\AdminPermissionServiceInterface;
use App\Contracts\Services\AdminRoleManagementServiceInterface;
use App\Contracts\Services\AdminStaffServiceInterface;
use App\Contracts\Services\AdminMarketingServiceInterface;
use App\Contracts\Services\AdminMediaArtworkServiceInterface;
use App\Contracts\Services\AdminMediaAssetServiceInterface;
use App\Contracts\Services\AdminMediaProcessingServiceInterface;
use App\Contracts\Services\AdminMediaQualityServiceInterface;
use App\Contracts\Services\AdminMediaSavedSearchServiceInterface;
use App\Contracts\Services\AdminMediaStorageServiceInterface;
use App\Contracts\Services\AdminMediaUploadBatchServiceInterface;
use App\Contracts\Services\AdminMediaUploadServiceInterface;
use App\Contracts\Services\AdminNotificationsServiceInterface;
use App\Contracts\Services\AdminNotificationTemplateServiceInterface;
use App\Contracts\Services\AdminTechnicalOperationsServiceInterface;
use App\Contracts\Services\AdminVastCampaignServiceInterface;
use App\Contracts\Services\AdminVideoCatalogServiceInterface;
use App\Contracts\Services\CatalogImportRunServiceInterface;
use App\Contracts\Services\CatalogServiceInterface;
use App\Contracts\Services\ContentReleaseCalendarServiceInterface;
use App\Contracts\Services\DrmConfigurationServiceInterface;
use App\Contracts\Services\ExecutiveAnalyticsServiceInterface;
use App\Contracts\Services\MarketingConsentServiceInterface;
use App\Contracts\Services\PublicBlogServiceInterface;
use App\Contracts\Services\PublicExperienceServiceInterface;
use App\Repositories\Advertising\AdvertisingOpsRepository;
use App\Repositories\Advertising\VastCampaignRepository;
use App\Repositories\Admin\AdminAuthRepository;
use App\Repositories\Analytics\AnalyticsReportRepository;
use App\Repositories\Marketing\MarketingConsentRepository;
use App\Repositories\Marketing\MarketingRepository;
use App\Repositories\Public\PublicBlogRepository;
use App\Repositories\Public\PublicExperienceRepository;
use App\Repositories\Notifications\AdminNotificationsRepository;
use App\Repositories\Notifications\NotificationTemplateRepository;
use App\Repositories\Settings\GeneralSettingsRepository;
use App\Repositories\Cms\AdminCmsFaqRepository;
use App\Repositories\Cms\AdminCmsPageRepository;
use App\Repositories\Content\CatalogImportRunRepository;
use App\Repositories\Content\CatalogRepository;
use App\Repositories\Content\ContentAcquisitionRepository;
use App\Repositories\Content\ContentArchiveRepository;
use App\Repositories\Content\ContentLicensingRepository;
use App\Repositories\Content\ContentReleaseCalendarRepository;
use App\Repositories\Content\ContentRightsRepository;
use App\Repositories\Content\ContentSuitabilityRepository;
use App\Repositories\Content\ContentWorkflowRepository;
use App\Repositories\Content\VideoCatalogRepository;
use App\Repositories\Customers\AdminCustomerRepository;
use App\Repositories\Executive\ExecutiveAnalyticsRepository;
use App\Repositories\Finance\FinanceAccountingRepository;
use App\Repositories\Finance\FinanceBudgetRepository;
use App\Repositories\Finance\FinanceExpenseRepository;
use App\Repositories\Finance\FinanceRefundRepository;
use App\Repositories\Finance\FinanceRepository;
use App\Repositories\Finance\RoyaltyRepository;
use App\Repositories\Governance\SecurityGovernanceRepository;
use App\Repositories\Media\DrmRepository;
use App\Repositories\Media\MediaArtworkRepository;
use App\Repositories\Media\MediaAssetRepository;
use App\Repositories\Media\MediaProcessingRepository;
use App\Repositories\Media\MediaQualityRepository;
use App\Repositories\Media\MediaSavedSearchRepository;
use App\Repositories\Media\MediaStorageRepository;
use App\Repositories\Media\MediaUploadBatchRepository;
use App\Repositories\Media\MediaUploadRepository;
use App\Repositories\Operations\EnterpriseOpsRepository;
use App\Repositories\Operations\LiveTvOperationsRepository;
use App\Repositories\Operations\OperationsSummaryRepository;
use App\Repositories\Operations\TechnicalOperationsRepository;
use App\Repositories\Ppv\PayPerViewOperationsRepository;
use App\Repositories\Rbac\AdminAuditRepository;
use App\Repositories\Rbac\AdminInvitationRepository;
use App\Repositories\Rbac\AdminPermissionRepository;
use App\Repositories\Rbac\AdminRoleRepository;
use App\Repositories\Rbac\AdminStaffRepository;
use App\Repositories\Subscriptions\SubscriptionOpsRepository;
use App\Repositories\Subscriptions\SubscriptionRepository;
use App\Repositories\Support\SupportRepository;
use App\Repositories\Support\SupportResponseTemplateRepository;
use App\Services\Admin\AdminApprovalInboxService;
use App\Services\Advertising\AdminAdvertisingOpsService;
use App\Services\Advertising\AdminVastCampaignService;
use App\Services\Analytics\AdminAnalyticsOpsService;
use App\Services\Marketing\AdminMarketingService;
use App\Services\Marketing\MarketingConsentService;
use App\Services\Public\PublicBlogService;
use App\Services\Public\PublicExperienceService;
use App\Services\Media\AdminMediaArtworkService;
use App\Services\Media\AdminMediaAssetService;
use App\Services\Media\AdminMediaProcessingService;
use App\Services\Media\AdminMediaQualityService;
use App\Services\Media\AdminMediaSavedSearchService;
use App\Services\Media\AdminMediaStorageService;
use App\Services\Media\AdminMediaUploadBatchService;
use App\Services\Media\AdminMediaUploadService;
use App\Services\Notifications\AdminNotificationsService;
use App\Services\Notifications\AdminNotificationTemplateService;
use App\Services\Settings\AdminGeneralSettingsService;
use App\Services\Admin\AdminAuthService;
use App\Services\Admin\AdminAutomationService;
use App\Services\Customers\AdminCustomerService;
use App\Services\Governance\AdminSecurityGovernanceService;
use App\Services\Rbac\AdminAuditService;
use App\Services\Rbac\AdminInvitationService;
use App\Services\Rbac\AdminPermissionService;
use App\Services\Rbac\AdminRoleManagementService;
use App\Services\Rbac\AdminStaffService;
use App\Services\Admin\AdminCmsBlogService;
use App\Services\Admin\AdminCmsFaqService;
use App\Services\Admin\AdminCmsPageService;
use App\Services\Admin\AdminTaskService;
use App\Services\Content\AdminContentAcquisitionService;
use App\Services\Content\AdminContentArchiveService;
use App\Services\Content\AdminContentLicensingService;
use App\Services\Content\AdminContentRightsService;
use App\Services\Content\AdminContentSuitabilityService;
use App\Services\Content\AdminContentWorkflowService;
use App\Services\Content\AdminVideoCatalogService;
use App\Services\Content\CatalogImportRunService;
use App\Services\Content\CatalogService;
use App\Services\Content\ContentReleaseCalendarService;
use App\Services\Executive\ExecutiveAnalyticsService;
use App\Services\Finance\AdminFinanceAccountingService;
use App\Services\Finance\AdminFinanceBudgetService;
use App\Services\Finance\AdminFinanceExpenseService;
use App\Services\Finance\AdminFinanceGatewayService;
use App\Services\Finance\AdminFinanceRefundService;
use App\Services\Finance\AdminFinanceService;
use App\Services\Finance\AdminRoyaltyService;
use App\Services\Media\DrmConfigurationService;
use App\Services\Operations\AdminEnterpriseOpsService;
use App\Services\Operations\AdminLiveTvOperationsService;
use App\Services\Operations\AdminOperationsSummaryService;
use App\Services\Operations\AdminTechnicalOperationsService;
use App\Services\Ppv\AdminPayPerViewOperationsService;
use App\Services\Subscriptions\AdminSubscriptionOpsService;
use App\Services\Subscriptions\AdminSubscriptionService;
use App\Services\Support\AdminSupportResponseTemplateService;
use App\Services\Support\AdminSupportService;
use Illuminate\Support\ServiceProvider;

class RepositoryServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        ExecutiveAnalyticsRepositoryInterface::class => ExecutiveAnalyticsRepository::class,
        ExecutiveAnalyticsServiceInterface::class => ExecutiveAnalyticsService::class,
        EnterpriseAnalyticsRepositoryInterface::class => EnterpriseAnalyticsRepository::class,
        AnalyticsIngestionServiceInterface::class => AnalyticsIngestionService::class,
        EnterpriseAnalyticsHubServiceInterface::class => EnterpriseAnalyticsHubService::class,
        DrmRepositoryInterface::class => DrmRepository::class,
        DrmConfigurationServiceInterface::class => DrmConfigurationService::class,
        CatalogRepositoryInterface::class => CatalogRepository::class,
        CatalogServiceInterface::class => CatalogService::class,
        CatalogImportRunRepositoryInterface::class => CatalogImportRunRepository::class,
        CatalogImportRunServiceInterface::class => CatalogImportRunService::class,
        ContentReleaseCalendarRepositoryInterface::class => ContentReleaseCalendarRepository::class,
        ContentReleaseCalendarServiceInterface::class => ContentReleaseCalendarService::class,
        ContentArchiveRepositoryInterface::class => ContentArchiveRepository::class,
        AdminContentArchiveServiceInterface::class => AdminContentArchiveService::class,
        ContentSuitabilityRepositoryInterface::class => ContentSuitabilityRepository::class,
        AdminContentSuitabilityServiceInterface::class => AdminContentSuitabilityService::class,
        ContentRightsRepositoryInterface::class => ContentRightsRepository::class,
        AdminContentRightsServiceInterface::class => AdminContentRightsService::class,
        ContentWorkflowRepositoryInterface::class => ContentWorkflowRepository::class,
        AdminContentWorkflowServiceInterface::class => AdminContentWorkflowService::class,
        ContentLicensingRepositoryInterface::class => ContentLicensingRepository::class,
        AdminContentLicensingServiceInterface::class => AdminContentLicensingService::class,
        VideoCatalogRepositoryInterface::class => VideoCatalogRepository::class,
        AdminVideoCatalogServiceInterface::class => AdminVideoCatalogService::class,
        ContentAcquisitionRepositoryInterface::class => ContentAcquisitionRepository::class,
        AdminContentAcquisitionServiceInterface::class => AdminContentAcquisitionService::class,
        SupportResponseTemplateRepositoryInterface::class => SupportResponseTemplateRepository::class,
        AdminSupportResponseTemplateServiceInterface::class => AdminSupportResponseTemplateService::class,
        SupportRepositoryInterface::class => SupportRepository::class,
        AdminSupportServiceInterface::class => AdminSupportService::class,
        LiveTvOperationsRepositoryInterface::class => LiveTvOperationsRepository::class,
        AdminLiveTvOperationsServiceInterface::class => AdminLiveTvOperationsService::class,
        OperationsSummaryRepositoryInterface::class => OperationsSummaryRepository::class,
        AdminOperationsSummaryServiceInterface::class => AdminOperationsSummaryService::class,
        TechnicalOperationsRepositoryInterface::class => TechnicalOperationsRepository::class,
        AdminTechnicalOperationsServiceInterface::class => AdminTechnicalOperationsService::class,
        EnterpriseOpsRepositoryInterface::class => EnterpriseOpsRepository::class,
        AdminEnterpriseOpsServiceInterface::class => AdminEnterpriseOpsService::class,
        FinanceRepositoryInterface::class => FinanceRepository::class,
        AdminFinanceServiceInterface::class => AdminFinanceService::class,
        AdminFinanceGatewayServiceInterface::class => AdminFinanceGatewayService::class,
        FinanceRefundRepositoryInterface::class => FinanceRefundRepository::class,
        AdminFinanceRefundServiceInterface::class => AdminFinanceRefundService::class,
        FinanceBudgetRepositoryInterface::class => FinanceBudgetRepository::class,
        AdminFinanceBudgetServiceInterface::class => AdminFinanceBudgetService::class,
        FinanceExpenseRepositoryInterface::class => FinanceExpenseRepository::class,
        AdminFinanceExpenseServiceInterface::class => AdminFinanceExpenseService::class,
        FinanceAccountingRepositoryInterface::class => FinanceAccountingRepository::class,
        AdminFinanceAccountingServiceInterface::class => AdminFinanceAccountingService::class,
        PayPerViewOperationsRepositoryInterface::class => PayPerViewOperationsRepository::class,
        AdminPayPerViewOperationsServiceInterface::class => AdminPayPerViewOperationsService::class,
        RoyaltyRepositoryInterface::class => RoyaltyRepository::class,
        AdminRoyaltyServiceInterface::class => AdminRoyaltyService::class,
        SubscriptionOpsRepositoryInterface::class => SubscriptionOpsRepository::class,
        AdminSubscriptionOpsServiceInterface::class => AdminSubscriptionOpsService::class,
        SubscriptionRepositoryInterface::class => SubscriptionRepository::class,
        AdminSubscriptionServiceInterface::class => AdminSubscriptionService::class,
        AdvertisingOpsRepositoryInterface::class => AdvertisingOpsRepository::class,
        AdminAdvertisingOpsServiceInterface::class => AdminAdvertisingOpsService::class,
        VastCampaignRepositoryInterface::class => VastCampaignRepository::class,
        AdminVastCampaignServiceInterface::class => AdminVastCampaignService::class,
        AdminTaskServiceInterface::class => AdminTaskService::class,
        AdminAutomationServiceInterface::class => AdminAutomationService::class,
        AdminApprovalInboxServiceInterface::class => AdminApprovalInboxService::class,
        AdminCmsBlogServiceInterface::class => AdminCmsBlogService::class,
        AdminCmsFaqRepositoryInterface::class => AdminCmsFaqRepository::class,
        AdminCmsFaqServiceInterface::class => AdminCmsFaqService::class,
        AdminCmsPageRepositoryInterface::class => AdminCmsPageRepository::class,
        AdminCmsPageServiceInterface::class => AdminCmsPageService::class,
        MarketingRepositoryInterface::class => MarketingRepository::class,
        AdminMarketingServiceInterface::class => AdminMarketingService::class,
        AnalyticsReportRepositoryInterface::class => AnalyticsReportRepository::class,
        AdminAnalyticsOpsServiceInterface::class => AdminAnalyticsOpsService::class,
        GeneralSettingsRepositoryInterface::class => GeneralSettingsRepository::class,
        AdminGeneralSettingsServiceInterface::class => AdminGeneralSettingsService::class,
        AdminNotificationsRepositoryInterface::class => AdminNotificationsRepository::class,
        AdminNotificationsServiceInterface::class => AdminNotificationsService::class,
        NotificationTemplateRepositoryInterface::class => NotificationTemplateRepository::class,
        AdminNotificationTemplateServiceInterface::class => AdminNotificationTemplateService::class,
        AdminAuthRepositoryInterface::class => AdminAuthRepository::class,
        AdminAuthServiceInterface::class => AdminAuthService::class,
        MediaSavedSearchRepositoryInterface::class => MediaSavedSearchRepository::class,
        AdminMediaSavedSearchServiceInterface::class => AdminMediaSavedSearchService::class,
        MediaUploadBatchRepositoryInterface::class => MediaUploadBatchRepository::class,
        AdminMediaUploadBatchServiceInterface::class => AdminMediaUploadBatchService::class,
        MediaQualityRepositoryInterface::class => MediaQualityRepository::class,
        AdminMediaQualityServiceInterface::class => AdminMediaQualityService::class,
        MediaProcessingRepositoryInterface::class => MediaProcessingRepository::class,
        AdminMediaProcessingServiceInterface::class => AdminMediaProcessingService::class,
        MediaArtworkRepositoryInterface::class => MediaArtworkRepository::class,
        AdminMediaArtworkServiceInterface::class => AdminMediaArtworkService::class,
        MediaUploadRepositoryInterface::class => MediaUploadRepository::class,
        AdminMediaUploadServiceInterface::class => AdminMediaUploadService::class,
        MediaStorageRepositoryInterface::class => MediaStorageRepository::class,
        AdminMediaStorageServiceInterface::class => AdminMediaStorageService::class,
        MediaAssetRepositoryInterface::class => MediaAssetRepository::class,
        AdminMediaAssetServiceInterface::class => AdminMediaAssetService::class,
        AdminInvitationRepositoryInterface::class => AdminInvitationRepository::class,
        AdminInvitationServiceInterface::class => AdminInvitationService::class,
        AdminPermissionRepositoryInterface::class => AdminPermissionRepository::class,
        AdminPermissionServiceInterface::class => AdminPermissionService::class,
        AdminAuditRepositoryInterface::class => AdminAuditRepository::class,
        AdminAuditServiceInterface::class => AdminAuditService::class,
        AdminRoleRepositoryInterface::class => AdminRoleRepository::class,
        AdminRoleManagementServiceInterface::class => AdminRoleManagementService::class,
        AdminStaffRepositoryInterface::class => AdminStaffRepository::class,
        AdminStaffServiceInterface::class => AdminStaffService::class,
        AdminCustomerRepositoryInterface::class => AdminCustomerRepository::class,
        AdminCustomerServiceInterface::class => AdminCustomerService::class,
        SecurityGovernanceRepositoryInterface::class => SecurityGovernanceRepository::class,
        AdminSecurityGovernanceServiceInterface::class => AdminSecurityGovernanceService::class,
        PublicBlogRepositoryInterface::class => PublicBlogRepository::class,
        PublicBlogServiceInterface::class => PublicBlogService::class,
        MarketingConsentRepositoryInterface::class => MarketingConsentRepository::class,
        MarketingConsentServiceInterface::class => MarketingConsentService::class,
        PublicExperienceRepositoryInterface::class => PublicExperienceRepository::class,
        PublicExperienceServiceInterface::class => PublicExperienceService::class,
    ];
}
