export const PERMISSIONS = Object.freeze({
  ADMIN_ACCESS: 'admin.access',
  ADMIN_DASHBOARD_VIEW: 'admin.dashboard.view',
  ADMIN_DEPARTMENTS_MANAGE: 'admin.departments.manage',
  ADMIN_DEPARTMENTS_VIEW: 'admin.departments.view',
  ADMIN_PERMISSIONS_MANAGE: 'admin.permissions.manage',
  ADMIN_PERMISSIONS_VIEW: 'admin.permissions.view',
  ADMIN_ROLES_ASSIGN: 'admin.roles.assign',
  ADMIN_ROLES_CREATE: 'admin.roles.create',
  ADMIN_ROLES_DELETE: 'admin.roles.delete',
  ADMIN_ROLES_SUPER_ADMIN_ASSIGN: 'admin.roles.super_admin.assign',
  ADMIN_ROLES_UPDATE: 'admin.roles.update',
  ADMIN_ROLES_VIEW: 'admin.roles.view',
  ADMIN_STAFF_INVITE: 'admin.staff.invite',
  ADMIN_STAFF_ROLES_UPDATE: 'admin.staff.roles.update',
  ADMIN_STAFF_SESSIONS_REVOKE: 'admin.staff.sessions.revoke',
  ADMIN_STAFF_STATUS_UPDATE: 'admin.staff.status.update',
  ADMIN_STAFF_VIEW: 'admin.staff.view',
  ADMIN_TASKS_ASSIGN: 'admin.tasks.assign',
  ADMIN_TASKS_CREATE: 'admin.tasks.create',
  ADMIN_TASKS_VIEW: 'admin.tasks.view',
  ADMIN_USERS_BAN: 'admin.users.ban',
  ADMIN_USERS_CREATE: 'admin.users.create',
  ADMIN_USERS_SUSPEND: 'admin.users.suspend',
  ADMIN_USERS_UPDATE: 'admin.users.update',
  ADMIN_USERS_VIEW: 'admin.users.view',
  ADVERTISING_CAMPAIGNS_APPROVE: 'advertising.campaigns.approve',
  ADVERTISING_CAMPAIGNS_MANAGE: 'advertising.campaigns.manage',
  ADVERTISING_CAMPAIGNS_VIEW: 'advertising.campaigns.view',
  ANALYTICS_AUDIENCE_VIEW: 'analytics.audience.view',
  ANALYTICS_CONTENT_VIEW: 'analytics.content.view',
  ANALYTICS_EXPORT: 'analytics.export',
  ANALYTICS_PLAYBACK_VIEW: 'analytics.playback.view',
  ANALYTICS_REVENUE_VIEW: 'analytics.revenue.view',
  ANALYTICS_SUBSCRIPTIONS_VIEW: 'analytics.subscriptions.view',
  AUDIT_EXPORT: 'audit.export',
  AUDIT_VIEW: 'audit.view',
  CMS_BLOGS_APPROVE: 'cms.blogs.approve',
  CMS_BLOGS_MANAGE: 'cms.blogs.manage',
  CMS_BLOGS_VIEW: 'cms.blogs.view',
  CMS_FAQS_APPROVE: 'cms.faqs.approve',
  CMS_FAQS_MANAGE: 'cms.faqs.manage',
  CMS_FAQS_VIEW: 'cms.faqs.view',
  CMS_PAGES_APPROVE: 'cms.pages.approve',
  CMS_PAGES_MANAGE: 'cms.pages.manage',
  CMS_PAGES_VIEW: 'cms.pages.view',
  CONTENT_APPROVE: 'content.approve',
  CONTENT_ARCHIVE: 'content.archive',
  CONTENT_ARCHIVE_RESTORE: 'content.archive.restore',
  CONTENT_CREATE: 'content.create',
  CONTENT_DELETE: 'content.delete',
  CONTENT_PUBLISH: 'content.publish',
  CONTENT_REJECT: 'content.reject',
  CONTENT_REVIEW: 'content.review',
  CONTENT_SCHEDULE: 'content.schedule',
  CONTENT_SUBMIT: 'content.submit',
  CONTENT_SUITABILITY_MANAGE: 'content.suitability.manage',
  CONTENT_SUITABILITY_REVIEW: 'content.suitability.review',
  CONTENT_UNPUBLISH: 'content.unpublish',
  CONTENT_UPDATE: 'content.update',
  CONTENT_VIEW: 'content.view',
  FINANCE_ACCOUNTING_APPROVE: 'finance.accounting.approve',
  FINANCE_ACCOUNTING_MANAGE: 'finance.accounting.manage',
  FINANCE_ACCOUNTING_VIEW: 'finance.accounting.view',
  FINANCE_BUDGETS_APPROVE: 'finance.budgets.approve',
  FINANCE_BUDGETS_MANAGE: 'finance.budgets.manage',
  FINANCE_BUDGETS_VIEW: 'finance.budgets.view',
  FINANCE_EXPENSES_APPROVE: 'finance.expenses.approve',
  FINANCE_EXPENSES_MANAGE: 'finance.expenses.manage',
  FINANCE_EXPENSES_VIEW: 'finance.expenses.view',
  FINANCE_INVOICES_VIEW: 'finance.invoices.view',
  FINANCE_PAYMENTS_VIEW: 'finance.payments.view',
  FINANCE_RECONCILIATION_VIEW: 'finance.reconciliation.view',
  FINANCE_REFUNDS_APPROVE: 'finance.refunds.approve',
  FINANCE_REFUNDS_REQUEST: 'finance.refunds.request',
  FINANCE_REPORTS_EXPORT: 'finance.reports.export',
  FINANCE_ROYALTIES_APPROVE: 'finance.royalties.approve',
  FINANCE_ROYALTIES_MANAGE: 'finance.royalties.manage',
  FINANCE_ROYALTIES_VIEW: 'finance.royalties.view',
  LICENSING_ACQUISITION_APPROVE: 'licensing.acquisition.approve',
  LICENSING_ACQUISITION_MANAGE: 'licensing.acquisition.manage',
  LICENSING_ACQUISITION_VIEW: 'licensing.acquisition.view',
  MARKETING_BANNERS_MANAGE: 'marketing.banners.manage',
  MARKETING_CAMPAIGNS_APPROVE: 'marketing.campaigns.approve',
  MARKETING_CAMPAIGNS_MANAGE: 'marketing.campaigns.manage',
  MARKETING_NOTIFICATIONS_MANAGE: 'marketing.notifications.manage',
  MARKETING_PROMOTIONS_MANAGE: 'marketing.promotions.manage',
  MEDIA_ARCHIVE_RESTORE: 'media.archive.restore',
  MEDIA_AUDIO_MANAGE: 'media.audio.manage',
  MEDIA_DELETE: 'media.delete',
  MEDIA_DRM_CONFIGURE: 'media.drm.configure',
  MEDIA_PREVIEW: 'media.preview',
  MEDIA_PROCESSING_MANAGE: 'media.processing.manage',
  MEDIA_QUALITY_REVIEW: 'media.quality.review',
  MEDIA_SAVED_SEARCHES_SHARE: 'media.saved_searches.share',
  MEDIA_STORAGE_VIEW: 'media.storage.view',
  MEDIA_SUBTITLES_MANAGE: 'media.subtitles.manage',
  MEDIA_TRANSCODE: 'media.transcode',
  MEDIA_TRANSCODE_RETRY: 'media.transcode.retry',
  MEDIA_UPDATE: 'media.update',
  MEDIA_UPLOAD: 'media.upload',
  MEDIA_VERSION_ACTIVATE: 'media.version.activate',
  MEDIA_VERSION_ROLLBACK: 'media.version.rollback',
  MEDIA_VIEW: 'media.view',
  OPERATIONS_AUTOMATION_MANAGE: 'operations.automation.manage',
  OPERATIONS_AUTOMATION_VIEW: 'operations.automation.view',
  OPERATIONS_HEALTH_VIEW: 'operations.health.view',
  OPERATIONS_INCIDENTS_MANAGE: 'operations.incidents.manage',
  OPERATIONS_JOBS_RETRY: 'operations.jobs.retry',
  OPERATIONS_JOBS_VIEW: 'operations.jobs.view',
  OPERATIONS_LIVETV_SCHEDULE_MANAGE: 'operations.livetv.schedule.manage',
  OPERATIONS_LIVETV_TAKEDOWN: 'operations.livetv.takedown',
  OPERATIONS_LIVETV_VIEW: 'operations.livetv.view',
  OPERATIONS_LOGS_VIEW: 'operations.logs.view',
  PARTNERS_DIRECTORY_APPROVE: 'partners.directory.approve',
  PARTNERS_DIRECTORY_MANAGE: 'partners.directory.manage',
  PARTNERS_DIRECTORY_VIEW: 'partners.directory.view',
  PPV_OPERATIONS_VIEW: 'ppv.operations.view',
  PRIVACY_REQUESTS_APPROVE: 'privacy.requests.approve',
  PRIVACY_REQUESTS_MANAGE: 'privacy.requests.manage',
  PRIVACY_REQUESTS_VIEW: 'privacy.requests.view',
  SECURITY_GOVERNANCE_APPROVE: 'security.governance.approve',
  SECURITY_GOVERNANCE_MANAGE: 'security.governance.manage',
  SECURITY_GOVERNANCE_VIEW: 'security.governance.view',
  SETTINGS_GENERAL_MANAGE: 'settings.general.manage',
  SETTINGS_INTEGRATIONS_MANAGE: 'settings.integrations.manage',
  SETTINGS_SECURITY_MANAGE: 'settings.security.manage',
  SUBSCRIPTIONS_ADJUSTMENTS_APPROVE: 'subscriptions.adjustments.approve',
  SUBSCRIPTIONS_ADJUSTMENTS_MANAGE: 'subscriptions.adjustments.manage',
  SUBSCRIPTIONS_ADJUSTMENTS_VIEW: 'subscriptions.adjustments.view',
  SUBSCRIPTIONS_COUPONS_MANAGE: 'subscriptions.coupons.manage',
  SUBSCRIPTIONS_PLANS_ARCHIVE: 'subscriptions.plans.archive',
  SUBSCRIPTIONS_PLANS_CREATE: 'subscriptions.plans.create',
  SUBSCRIPTIONS_PLANS_UPDATE: 'subscriptions.plans.update',
  SUBSCRIPTIONS_SUBSCRIBERS_VIEW: 'subscriptions.subscribers.view',
  SUBSCRIPTIONS_TRIALS_MANAGE: 'subscriptions.trials.manage',
  SUBSCRIPTIONS_VIEW: 'subscriptions.view',
  SUPPORT_ACCOUNTS_VIEW: 'support.accounts.view',
  SUPPORT_DEVICES_VIEW: 'support.devices.view',
  SUPPORT_PAYMENTS_VIEW: 'support.payments.view',
  SUPPORT_PLAYBACK_VIEW: 'support.playback.view',
  SUPPORT_SESSIONS_REVOKE: 'support.sessions.revoke',
  SUPPORT_SLA_MANAGE: 'support.sla.manage',
  SUPPORT_TEMPLATES_MANAGE: 'support.templates.manage',
  SUPPORT_TEMPLATES_VIEW: 'support.templates.view',
  SUPPORT_TICKETS_MANAGE: 'support.tickets.manage',
});

export function hasPermission(user, permission) {
  return Array.isArray(user?.permissions) && user.permissions.includes(permission);
}

export function hasAnyPermission(user, permissions = []) {
  return permissions.some((permission) => hasPermission(user, permission));
}

export function filterNavigationByPermissions(data, user) {
  return data
    .map((section) => {
      const items = (section.items || []).filter(
        (item) =>
          (!item.permission && !item.permissions) ||
          (item.permission && hasPermission(user, item.permission)) ||
          (item.permissions && hasAnyPermission(user, item.permissions))
      );
      return { ...section, items };
    })
    .filter((section) => section.items.length > 0);
}

export function requiredPermissionForPath(pathname) {
  const normalizedPath = pathname.replace(/\/+$/, '') || '/';
  const routePermissions = {
    '/dashboard/access/roles': PERMISSIONS.ADMIN_ROLES_VIEW,
    '/dashboard/access/permissions': PERMISSIONS.ADMIN_PERMISSIONS_VIEW,
    '/dashboard/access/staff': PERMISSIONS.ADMIN_STAFF_VIEW,
    '/dashboard/access/audit': PERMISSIONS.AUDIT_VIEW,
    '/dashboard/content/licensing': PERMISSIONS.CONTENT_VIEW,
    '/dashboard/content/archive': PERMISSIONS.CONTENT_VIEW,
    '/dashboard/content/suitability': PERMISSIONS.CONTENT_SUITABILITY_MANAGE,
    '/dashboard/videos': PERMISSIONS.CONTENT_VIEW,
    '/dashboard/media': PERMISSIONS.MEDIA_VIEW,
    '/dashboard/subscriptions': PERMISSIONS.SUBSCRIPTIONS_VIEW,
    '/dashboard/subscriptions/adjustments': PERMISSIONS.SUBSCRIPTIONS_ADJUSTMENTS_VIEW,
    '/dashboard/advertising/commercials': PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW,
    '/dashboard/finance': PERMISSIONS.FINANCE_PAYMENTS_VIEW,
    '/dashboard/finance/expenses': PERMISSIONS.FINANCE_EXPENSES_VIEW,
    '/dashboard/finance/budgets': PERMISSIONS.FINANCE_BUDGETS_VIEW,
    '/dashboard/finance/accounting': PERMISSIONS.FINANCE_ACCOUNTING_VIEW,
    '/dashboard/finance/royalties': PERMISSIONS.FINANCE_ROYALTIES_VIEW,
    '/dashboard/governance/security': PERMISSIONS.SECURITY_GOVERNANCE_VIEW,
    '/dashboard/analytics/executive': PERMISSIONS.ANALYTICS_REVENUE_VIEW,
    '/dashboard/settings/platform': PERMISSIONS.SETTINGS_GENERAL_MANAGE,
    '/dashboard/marketing': PERMISSIONS.MARKETING_CAMPAIGNS_MANAGE,
    '/dashboard/support': PERMISSIONS.SUPPORT_TICKETS_MANAGE,
    '/dashboard/operations/automation': PERMISSIONS.OPERATIONS_AUTOMATION_VIEW,
    '/dashboard/settings/general': PERMISSIONS.SETTINGS_GENERAL_MANAGE,
    '/dashboard/settings/integrations': PERMISSIONS.SETTINGS_INTEGRATIONS_MANAGE,
    '/dashboard/cms/pages': PERMISSIONS.CMS_PAGES_VIEW,
    '/dashboard/cms/faqs': PERMISSIONS.CMS_FAQS_VIEW,
    '/dashboard/cms/blogs': PERMISSIONS.CMS_BLOGS_VIEW,
    '/dashboard/advertising': PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW,
  };
  return routePermissions[normalizedPath] || null;
}

export function requiredPermissionsForPath(pathname) {
  const normalizedPath = pathname.replace(/\/+$/, '') || '/';
  if (/^\/dashboard\/media\/assets\/\d+$/.test(normalizedPath)) {
    return [PERMISSIONS.MEDIA_VIEW, PERMISSIONS.MEDIA_PREVIEW];
  }
  if (normalizedPath === '/dashboard/content/review') {
    return [PERMISSIONS.CONTENT_SUBMIT, PERMISSIONS.CONTENT_REVIEW, PERMISSIONS.CONTENT_APPROVE, PERMISSIONS.CONTENT_PUBLISH];
  }
  if (normalizedPath === '/dashboard/approvals') {
    return [PERMISSIONS.CONTENT_APPROVE, PERMISSIONS.LICENSING_ACQUISITION_APPROVE, PERMISSIONS.MEDIA_QUALITY_REVIEW, PERMISSIONS.MARKETING_CAMPAIGNS_APPROVE, PERMISSIONS.FINANCE_REFUNDS_APPROVE, PERMISSIONS.FINANCE_EXPENSES_APPROVE, PERMISSIONS.FINANCE_BUDGETS_APPROVE, PERMISSIONS.PARTNERS_DIRECTORY_APPROVE, PERMISSIONS.CMS_FAQS_APPROVE, PERMISSIONS.CMS_BLOGS_APPROVE, PERMISSIONS.ADVERTISING_CAMPAIGNS_APPROVE, PERMISSIONS.PRIVACY_REQUESTS_APPROVE];
  }
  if (normalizedPath === '/dashboard/tasks') {
    return [PERMISSIONS.ADMIN_TASKS_VIEW, PERMISSIONS.ADMIN_TASKS_CREATE, PERMISSIONS.ADMIN_TASKS_ASSIGN];
  }
  if (normalizedPath === '/dashboard/access/departments') {
    return [PERMISSIONS.ADMIN_DEPARTMENTS_VIEW, PERMISSIONS.ADMIN_DEPARTMENTS_MANAGE];
  }
  if (normalizedPath === '/dashboard/partners') {
    return [PERMISSIONS.PARTNERS_DIRECTORY_VIEW, PERMISSIONS.PARTNERS_DIRECTORY_MANAGE, PERMISSIONS.PARTNERS_DIRECTORY_APPROVE];
  }
  if (normalizedPath === '/dashboard/content/acquisition') {
    return [PERMISSIONS.LICENSING_ACQUISITION_VIEW, PERMISSIONS.LICENSING_ACQUISITION_MANAGE, PERMISSIONS.LICENSING_ACQUISITION_APPROVE];
  }
  if (normalizedPath === '/dashboard/operations') {
    return [PERMISSIONS.OPERATIONS_HEALTH_VIEW, PERMISSIONS.OPERATIONS_LOGS_VIEW, PERMISSIONS.OPERATIONS_JOBS_VIEW, PERMISSIONS.OPERATIONS_JOBS_RETRY, PERMISSIONS.OPERATIONS_INCIDENTS_MANAGE, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW];
  }
  if (normalizedPath === '/dashboard/support') {
    return [PERMISSIONS.SUPPORT_ACCOUNTS_VIEW, PERMISSIONS.SUPPORT_TICKETS_MANAGE];
  }
  if (normalizedPath === '/dashboard/cms/faqs') {
    return [PERMISSIONS.CMS_FAQS_VIEW, PERMISSIONS.CMS_FAQS_MANAGE, PERMISSIONS.CMS_FAQS_APPROVE];
  }
  if (normalizedPath === '/dashboard/cms/blogs') {
    return [PERMISSIONS.CMS_BLOGS_VIEW, PERMISSIONS.CMS_BLOGS_MANAGE, PERMISSIONS.CMS_BLOGS_APPROVE];
  }
  if (normalizedPath === '/dashboard/advertising') {
    return [PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW, PERMISSIONS.ADVERTISING_CAMPAIGNS_MANAGE, PERMISSIONS.ADVERTISING_CAMPAIGNS_APPROVE];
  }
  if (normalizedPath === '/dashboard/operations/automation') {
    return [PERMISSIONS.OPERATIONS_AUTOMATION_VIEW, PERMISSIONS.OPERATIONS_AUTOMATION_MANAGE];
  }
  if (normalizedPath === '/dashboard/analytics') {
    return [PERMISSIONS.ANALYTICS_AUDIENCE_VIEW, PERMISSIONS.ANALYTICS_SUBSCRIPTIONS_VIEW, PERMISSIONS.ANALYTICS_CONTENT_VIEW, PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW];
  }
  const required = requiredPermissionForPath(normalizedPath);
  return required ? [required] : [];
}
