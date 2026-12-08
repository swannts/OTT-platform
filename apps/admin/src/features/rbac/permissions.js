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
    '/dashboard/access/roles': 'admin.roles.view',
    '/dashboard/access/permissions': 'admin.permissions.view',
    '/dashboard/access/staff': 'admin.staff.view',
    '/dashboard/access/audit': 'audit.view',
    '/dashboard/content/licensing': 'content.view',
    '/dashboard/content/archive': 'content.view',
    '/dashboard/content/suitability': 'content.suitability.manage',
    '/dashboard/videos': 'content.view',
    '/dashboard/media': 'media.view',
    '/dashboard/subscriptions': 'subscriptions.view',
    '/dashboard/subscriptions/adjustments': 'subscriptions.adjustments.view',
    '/dashboard/advertising/commercials': 'advertising.campaigns.view',
    '/dashboard/finance': 'finance.payments.view',
    '/dashboard/finance/expenses': 'finance.expenses.view',
    '/dashboard/finance/budgets': 'finance.budgets.view',
    '/dashboard/finance/accounting': 'finance.accounting.view',
    '/dashboard/finance/royalties': 'finance.royalties.view',
    '/dashboard/governance/security': 'security.governance.view',
    '/dashboard/analytics/executive': 'analytics.revenue.view',
    '/dashboard/settings/platform': 'settings.general.manage',
    '/dashboard/marketing': 'marketing.campaigns.manage',
    '/dashboard/support': 'support.tickets.manage',
    '/dashboard/operations/automation': 'operations.automation.view',
    '/dashboard/settings/general': 'settings.general.manage',
    '/dashboard/cms/pages': 'cms.pages.view',
    '/dashboard/cms/faqs': 'cms.faqs.view',
    '/dashboard/cms/blogs': 'cms.blogs.view',
    '/dashboard/advertising': 'advertising.campaigns.view',
  };
  return routePermissions[normalizedPath] || null;
}

export function requiredPermissionsForPath(pathname) {
  const normalizedPath = pathname.replace(/\/+$/, '') || '/';
  if (/^\/dashboard\/media\/assets\/\d+$/.test(normalizedPath)) {
    return ['media.view', 'media.preview'];
  }
  if (normalizedPath === '/dashboard/content/review') {
    return ['content.submit', 'content.review', 'content.approve', 'content.publish'];
  }
  if (normalizedPath === '/dashboard/approvals') {
    return ['content.approve', 'licensing.acquisition.approve', 'media.quality.review', 'marketing.campaigns.approve', 'finance.refunds.approve', 'finance.expenses.approve', 'finance.budgets.approve', 'partners.directory.approve', 'cms.faqs.approve', 'cms.blogs.approve', 'advertising.campaigns.approve', 'privacy.requests.approve'];
  }
  if (normalizedPath === '/dashboard/tasks') {
    return ['admin.tasks.view', 'admin.tasks.create', 'admin.tasks.assign'];
  }
  if (normalizedPath === '/dashboard/access/departments') {
    return ['admin.departments.view', 'admin.departments.manage'];
  }
  if (normalizedPath === '/dashboard/partners') {
    return ['partners.directory.view', 'partners.directory.manage', 'partners.directory.approve'];
  }
  if (normalizedPath === '/dashboard/content/acquisition') {
    return ['licensing.acquisition.view', 'licensing.acquisition.manage', 'licensing.acquisition.approve'];
  }
  if (normalizedPath === '/dashboard/operations') {
    return ['operations.health.view', 'operations.logs.view', 'operations.jobs.view', 'operations.jobs.retry', 'operations.incidents.manage', 'analytics.playback.view'];
  }
  if (normalizedPath === '/dashboard/support') {
    return ['support.accounts.view', 'support.tickets.manage'];
  }
  if (normalizedPath === '/dashboard/cms/faqs') {
    return ['cms.faqs.view', 'cms.faqs.manage', 'cms.faqs.approve'];
  }
  if (normalizedPath === '/dashboard/cms/blogs') {
    return ['cms.blogs.view', 'cms.blogs.manage', 'cms.blogs.approve'];
  }
  if (normalizedPath === '/dashboard/advertising') {
    return ['advertising.campaigns.view', 'advertising.campaigns.manage', 'advertising.campaigns.approve'];
  }
  if (normalizedPath === '/dashboard/operations/automation') {
    return ['operations.automation.view', 'operations.automation.manage'];
  }
  if (normalizedPath === '/dashboard/analytics') {
    return ['analytics.audience.view', 'analytics.subscriptions.view', 'analytics.content.view', 'analytics.revenue.view', 'analytics.playback.view'];
  }
  const required = requiredPermissionForPath(normalizedPath);
  return required ? [required] : [];
}
