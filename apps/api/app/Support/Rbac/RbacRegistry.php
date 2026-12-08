<?php

namespace App\Support\Rbac;

/**
 * The canonical administrative permission catalog and least-privilege role map.
 * Customer subscription status and viewer profiles intentionally are not roles.
 */
final class RbacRegistry
{
    /** @return array<string, string> Permission name => human-readable description. */
    public static function permissions(): array
    {
        return [
            'admin.access' => 'Sign in to the administrative application.',
            'admin.dashboard.view' => 'View the administrative dashboard.',
            'admin.tasks.view' => 'View tasks assigned to or created by the current administrator.',
            'admin.tasks.create' => 'Create administrative tasks for self or an authorized assignee.',
            'admin.tasks.assign' => 'View and assign administrative tasks across active staff.',
            'admin.users.view' => 'View customer accounts.',
            'admin.users.create' => 'Create customer accounts.',
            'admin.users.update' => 'Update customer accounts.',
            'admin.users.suspend' => 'Suspend or reactivate customer accounts.',
            'admin.users.ban' => 'Permanently restrict customer accounts through an audited ban action.',
            'admin.staff.view' => 'View administrative staff accounts.',
            'admin.staff.invite' => 'Invite staff into the administrative platform.',
            'admin.staff.roles.update' => 'Assign and revoke staff administrative roles.',
            'admin.staff.status.update' => 'Activate or deactivate staff accounts.',
            'admin.staff.sessions.revoke' => 'Revoke staff sessions.',
            'admin.departments.view' => 'View administrative departments and their staff assignments.',
            'admin.departments.manage' => 'Create and update administrative departments and staff assignments.',
            'operations.automation.view' => 'View allowlisted operational automation rules and their execution history.',
            'operations.automation.manage' => 'Create, activate, and pause allowlisted operational automation rules.',
            'admin.roles.view' => 'View administrative roles.',
            'admin.roles.create' => 'Create administrative roles.',
            'admin.roles.update' => 'Update administrative roles.',
            'admin.roles.delete' => 'Delete eligible custom roles.',
            'admin.roles.assign' => 'Assign non-super-admin roles to staff.',
            'admin.roles.super_admin.assign' => 'Grant or revoke the Super Admin role.',
            'admin.permissions.manage' => 'Manage assignments from the recognized permission catalog.',
            'admin.permissions.view' => 'View the recognized permission catalog and role usage.',
            'content.view' => 'View catalog content.',
            'content.create' => 'Create content drafts.',
            'content.update' => 'Update content within assigned scope.',
            'content.delete' => 'Delete eligible content.',
            'content.submit' => 'Submit content for review.',
            'content.review' => 'Review submitted content.',
            'content.approve' => 'Approve submitted revisions.',
            'content.reject' => 'Reject submitted revisions.',
            'content.suitability.manage' => 'Configure editorial suitability checklist criteria.',
            'content.suitability.review' => 'Assess editorial suitability and review checklist evidence.',
            'content.publish' => 'Publish approved content.',
            'content.unpublish' => 'Unpublish catalog content.',
            'content.archive' => 'Archive published catalog content with a required reason.',
            'content.archive.restore' => 'Restore archived catalog content as an unpublished draft.',
            'content.schedule' => 'Schedule approved content.',
            'licensing.acquisition.view' => 'View licensor records and content acquisition opportunities.',
            'licensing.acquisition.manage' => 'Manage licensors and submit content acquisition opportunities for review.',
            'licensing.acquisition.approve' => 'Independently approve or reject acquisition opportunities for negotiation.',
            'partners.directory.view' => 'View commercial partner records and onboarding status.',
            'partners.directory.manage' => 'Create and edit draft commercial partner records and contacts.',
            'partners.directory.approve' => 'Independently approve or reject commercial partner onboarding.',
            'media.view' => 'View media assets and processing status.',
            'media.saved_searches.share' => 'Share saved media-library searches with authorized media staff.',
            'media.upload' => 'Upload source media.',
            'media.update' => 'Replace or update media assets through controlled workflows.',
            'media.delete' => 'Delete eligible media assets.',
            'media.transcode' => 'Start media transcoding.',
            'media.transcode.retry' => 'Retry failed media transcoding jobs.',
            'media.subtitles.manage' => 'Manage subtitle tracks.',
            'media.audio.manage' => 'Manage audio tracks.',
            'media.drm.configure' => 'Configure DRM workflows without exposing raw keys.',
            'media.preview' => 'Preview private media through short-lived asset-scoped access.',
            'media.quality.review' => 'Record manual media quality decisions.',
            'media.version.activate' => 'Activate a ready media version for eligible draft content.',
            'media.version.rollback' => 'Restore a prior valid media version for eligible draft content.',
            'media.archive.restore' => 'Restore eligible archived media assets.',
            'media.processing.manage' => 'Inspect and cancel authorized media processing jobs.',
            'media.storage.view' => 'View application-level media storage usage.',
            'subscriptions.view' => 'View plans and subscription states.',
            'subscriptions.subscribers.view' => 'View paginated subscriber records for subscription operations.',
            'subscriptions.plans.create' => 'Create subscription plans.',
            'subscriptions.plans.update' => 'Update subscription plans.',
            'subscriptions.plans.archive' => 'Archive eligible subscription plans.',
            'subscriptions.adjustments.view' => 'View subscription entitlement adjustment requests and decisions.',
            'subscriptions.adjustments.manage' => 'Submit reasoned complimentary, extension, grace-period, and reconciliation requests.',
            'subscriptions.adjustments.approve' => 'Independently approve or reject subscription entitlement adjustments.',
            'subscriptions.coupons.manage' => 'Manage subscription coupons.',
            'subscriptions.trials.manage' => 'Manage trial policies.',
            'finance.payments.view' => 'View payment records.',
            'finance.expenses.view' => 'View submitted expense claims and approval status.',
            'finance.expenses.manage' => 'Submit expense claims with invoice and evidence references.',
            'finance.expenses.approve' => 'Independently approve or reject expense claims.',
            'finance.budgets.view' => 'View finance budget allocations and claim comparisons.',
            'finance.budgets.manage' => 'Create finance budget allocations and revisions.',
            'finance.budgets.approve' => 'Independently approve or reject finance budget revisions.',
            'finance.accounting.view' => 'View general ledger, periods, settlements, tax rules, and AP/AR documents.',
            'finance.accounting.manage' => 'Import settlements, post journal entries, configure tax rules, and submit AP/AR documents.',
            'finance.accounting.approve' => 'Close/lock periods, post settlements to GL, and approve or settle AP/AR documents.',
            'finance.royalties.view' => 'View royalty rules, statements, adjustments, and partner disputes.',
            'finance.royalties.manage' => 'Create royalty rules, generate statements, and record adjustments or disputes.',
            'finance.royalties.approve' => 'Independently approve royalty rules and settle royalty statements.',
            'finance.invoices.view' => 'View invoices.',
            'finance.refunds.request' => 'Request refunds for review.',
            'finance.refunds.approve' => 'Approve refunds subject to applicable controls.',
            'finance.reconciliation.view' => 'View billing reconciliation.',
            'finance.reports.export' => 'Export authorized finance reports.',
            'marketing.banners.manage' => 'Manage homepage banners.',
            'marketing.campaigns.manage' => 'Manage featured campaigns.',
            'marketing.campaigns.approve' => 'Approve campaigns created by other marketing staff.',
            'marketing.notifications.manage' => 'Manage promotional notification templates and sends.',
            'marketing.promotions.manage' => 'Manage marketing promotions.',
            'support.accounts.view' => 'View support-authorized customer account information.',
            'support.payments.view' => 'View masked payment summaries for support investigations.',
            'support.tickets.manage' => 'Manage support tickets and internal notes.',
            'support.templates.view' => 'View approved bilingual saved support responses.',
            'support.templates.manage' => 'Manage bilingual saved support response templates.',
            'support.sla.manage' => 'Configure support response and resolution targets.',
            'support.playback.view' => 'Investigate customer playback failures.',
            'support.devices.view' => 'View registered customer devices.',
            'support.sessions.revoke' => 'Revoke customer sessions through approved workflows.',
            'analytics.audience.view' => 'View audience analytics.',
            'analytics.subscriptions.view' => 'View subscription analytics.',
            'analytics.content.view' => 'View content performance analytics.',
            'analytics.revenue.view' => 'View aggregated revenue analytics.',
            'analytics.playback.view' => 'View playback quality analytics.',
            'analytics.export' => 'Export authorized aggregate analytics.',
            'operations.health.view' => 'View service health.',
            'operations.logs.view' => 'View sanitized operational failure events.',
            'operations.jobs.view' => 'View background job status.',
            'operations.jobs.retry' => 'Retry approved background jobs.',
            'operations.incidents.manage' => 'Manage operational incidents.',
            'operations.livetv.view' => 'View live TV channel status and electronic program schedules.',
            'operations.livetv.schedule.manage' => 'Create and update live TV program schedules.',
            'operations.livetv.takedown' => 'Immediately take a live TV channel offline and restore it.',
            'settings.general.manage' => 'Manage general platform settings.',
            'settings.security.manage' => 'Manage security policies.',
            'settings.integrations.manage' => 'Manage integration configuration.',
            'cms.pages.view' => 'View public static pages and their editorial revisions.',
            'cms.pages.manage' => 'Create and edit static page drafts.',
            'cms.pages.approve' => 'Independently approve or reject static page publication revisions.',
            'cms.faqs.view' => 'View published FAQs and editorial revisions.',
            'cms.faqs.manage' => 'Create and edit FAQ editorial drafts.',
            'cms.faqs.approve' => 'Independently approve or reject FAQ publication revisions.',
            'cms.blogs.view' => 'View blog articles and editorial revisions.',
            'cms.blogs.manage' => 'Create and edit blog editorial drafts.',
            'cms.blogs.approve' => 'Independently approve or reject blog publication revisions.',
            'advertising.campaigns.view' => 'View VAST campaigns and review revisions.',
            'advertising.campaigns.manage' => 'Create VAST campaign drafts and pause live campaigns.',
            'advertising.campaigns.approve' => 'Independently approve or reject VAST campaign changes.',
            'audit.view' => 'View authorized audit records.',
            'audit.export' => 'Export authorized audit records.',
            'security.governance.view' => 'View staff MFA policy, privileged sessions, temporary permissions, delegations, access review cycles and assignments, and security cases and investigation history.',
            'security.governance.manage' => 'Request temporary permissions, create delegations and access review cycles, revoke staff sessions, open security cases, and add case investigation notes.',
            'security.governance.approve' => 'Approve temporary permissions, complete assigned access reviews, record periodic access reviews, and advance or close security cases.',
            'ppv.operations.view' => 'View pay-per-view offer configuration and aggregate rental access status.',
            'privacy.requests.view' => 'View customer privacy request records and their review history.',
            'privacy.requests.manage' => 'Assign review ownership and record independently attested request completion.',
            'privacy.requests.approve' => 'Approve or reject customer privacy requests independently from the assigned reviewer.',
        ];
    }

    /** @return array<string, list<string>> Canonical role name => permission names. */
    public static function rolePermissions(): array
    {
        $all = array_keys(self::permissions());

        $rolePermissions = [
            // Super Admin receives the catalog except the refund approval grant. Financial approvals
            // always require an explicit staff assignment and the maker-checker guard still applies.
            'super-admin' => array_values(array_diff($all, ['finance.refunds.approve'])),
            'platform_admin' => [
                'admin.access', 'admin.dashboard.view', 'admin.users.view', 'admin.users.create',
                'admin.users.update', 'admin.users.suspend', 'content.view', 'subscriptions.view',
                'admin.users.ban',
                'operations.livetv.view', 'analytics.audience.view', 'analytics.subscriptions.view', 'analytics.content.view',
                'analytics.playback.view', 'operations.health.view', 'settings.general.manage', 'audit.view',
                'admin.staff.view',
                'admin.departments.view', 'admin.departments.manage',
                'operations.automation.view', 'operations.automation.manage',
                'partners.directory.view', 'partners.directory.manage', 'partners.directory.approve',
                'admin.tasks.assign',
                'cms.pages.view', 'cms.pages.approve',
                'cms.faqs.view', 'cms.faqs.approve',
                'cms.blogs.view', 'cms.blogs.approve',
                'advertising.campaigns.view', 'advertising.campaigns.approve', 'ppv.operations.view',
                'privacy.requests.view', 'privacy.requests.manage', 'privacy.requests.approve',
                'security.governance.view', 'security.governance.manage', 'security.governance.approve',
            ],
            'content_manager' => ['admin.access', 'admin.dashboard.view', 'content.view', 'content.create', 'content.update', 'content.delete', 'content.publish', 'content.unpublish', 'content.archive', 'content.archive.restore', 'content.schedule', 'content.suitability.manage', 'licensing.acquisition.view', 'licensing.acquisition.manage', 'media.view', 'media.update'],
            'content_editor' => ['admin.access', 'admin.dashboard.view', 'content.view', 'content.create', 'content.update', 'content.submit'],
            'content_reviewer' => ['admin.access', 'admin.dashboard.view', 'content.view', 'content.review', 'content.approve', 'content.reject', 'content.suitability.review', 'licensing.acquisition.view', 'licensing.acquisition.approve'],
            'media_manager' => ['admin.access', 'admin.dashboard.view', 'content.view', 'media.view', 'media.saved_searches.share', 'media.upload', 'media.update', 'media.delete', 'media.transcode', 'media.transcode.retry', 'media.subtitles.manage', 'media.audio.manage', 'media.drm.configure', 'media.preview', 'media.quality.review', 'media.version.activate', 'media.version.rollback', 'media.archive.restore', 'media.processing.manage', 'media.storage.view'],
            'subscription_manager' => ['admin.access', 'admin.dashboard.view', 'subscriptions.view', 'subscriptions.subscribers.view', 'subscriptions.plans.create', 'subscriptions.plans.update', 'subscriptions.plans.archive', 'subscriptions.adjustments.view', 'subscriptions.adjustments.manage', 'subscriptions.coupons.manage', 'subscriptions.trials.manage', 'ppv.operations.view'],
            'finance_manager' => ['admin.access', 'admin.dashboard.view', 'subscriptions.adjustments.view', 'subscriptions.adjustments.approve', 'finance.payments.view', 'finance.expenses.view', 'finance.expenses.manage', 'finance.expenses.approve', 'finance.budgets.view', 'finance.budgets.manage', 'finance.budgets.approve', 'finance.accounting.view', 'finance.accounting.manage', 'finance.accounting.approve', 'finance.royalties.view', 'finance.royalties.manage', 'finance.royalties.approve', 'finance.invoices.view', 'finance.refunds.request', 'finance.refunds.approve', 'finance.reconciliation.view', 'finance.reports.export', 'analytics.revenue.view', 'ppv.operations.view'],
            'marketing_manager' => ['admin.access', 'admin.dashboard.view', 'content.view', 'cms.pages.view', 'cms.pages.manage', 'cms.faqs.view', 'cms.faqs.manage', 'cms.blogs.view', 'cms.blogs.manage', 'advertising.campaigns.view', 'advertising.campaigns.manage', 'marketing.banners.manage', 'marketing.campaigns.manage', 'marketing.campaigns.approve', 'marketing.notifications.manage', 'marketing.promotions.manage'],
            'customer_support' => ['admin.access', 'admin.dashboard.view', 'support.accounts.view', 'support.payments.view', 'support.tickets.manage', 'support.templates.view', 'support.playback.view', 'support.devices.view', 'support.sessions.revoke', 'subscriptions.view'],
            'analytics_manager' => ['admin.access', 'admin.dashboard.view', 'analytics.audience.view', 'analytics.subscriptions.view', 'analytics.content.view', 'analytics.revenue.view', 'analytics.playback.view', 'analytics.export'],
            'technical_operations_admin' => ['admin.access', 'admin.dashboard.view', 'operations.health.view', 'operations.logs.view', 'operations.jobs.view', 'operations.jobs.retry', 'operations.incidents.manage', 'operations.livetv.view', 'operations.livetv.schedule.manage', 'operations.livetv.takedown', 'analytics.playback.view', 'media.view', 'media.processing.manage', 'media.storage.view'],
        ];

        // Preview is read-only and uses short-lived, asset-scoped signed URLs. Every
        // administrative role can inspect media, while media mutations remain separately gated.
        foreach ($rolePermissions as &$permissions) {
            $permissions[] = 'media.preview';
            $permissions[] = 'admin.tasks.view';
            $permissions[] = 'admin.tasks.create';
        }
        unset($permissions);

        return $rolePermissions;
    }

    /** @return array<string, string> Canonical role name => display title. */
    public static function roles(): array
    {
        return [
            'super-admin' => 'Super Admin',
            'platform_admin' => 'Platform Admin',
            'content_manager' => 'Content Manager',
            'content_editor' => 'Content Editor',
            'content_reviewer' => 'Content Reviewer',
            'media_manager' => 'Media Manager',
            'subscription_manager' => 'Subscription Manager',
            'finance_manager' => 'Finance Manager',
            'marketing_manager' => 'Marketing Manager',
            'customer_support' => 'Customer Support',
            'analytics_manager' => 'Analytics Manager',
            'technical_operations_admin' => 'Technical Operations Admin',
        ];
    }
}
