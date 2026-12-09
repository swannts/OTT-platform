import { paths } from 'src/routes/paths';

import { CONFIG } from 'src/config-global';

import { SvgColor } from 'src/components/svg-color';

// ----------------------------------------------------------------------

const icon = (name) => <SvgColor src={`${CONFIG.site.basePath}/assets/icons/navbar/${name}.svg`} />;

const ICONS = {
  job: icon('ic-job'),
  blog: icon('ic-blog'),
  chat: icon('ic-chat'),
  mail: icon('ic-mail'),
  user: icon('ic-user'),
  file: icon('ic-file'),
  lock: icon('ic-lock'),
  tour: icon('ic-tour'),
  order: icon('ic-order'),
  label: icon('ic-label'),
  blank: icon('ic-blank'),
  kanban: icon('ic-kanban'),
  folder: icon('ic-folder'),
  course: icon('ic-course'),
  banking: icon('ic-banking'),
  booking: icon('ic-booking'),
  invoice: icon('ic-invoice'),
  product: icon('ic-product'),
  calendar: icon('ic-calendar'),
  disabled: icon('ic-disabled'),
  external: icon('ic-external'),
  menuItem: icon('ic-menu-item'),
  ecommerce: icon('ic-ecommerce'),
  analytics: icon('ic-analytics'),
  dashboard: icon('ic-dashboard'),
  parameter: icon('ic-parameter'),
};

// ----------------------------------------------------------------------

export const navData = [
  {
    subheader: 'Overview',
    items: [
      { title: 'Overview', path: paths.dashboard.root, icon: ICONS.dashboard },
      {
        title: 'Approval inbox',
        path: '/dashboard/approvals',
        icon: ICONS.invoice,
        permissions: ['content.approve', 'licensing.acquisition.approve', 'media.quality.review', 'marketing.campaigns.approve', 'finance.refunds.approve', 'finance.expenses.approve', 'finance.budgets.approve', 'partners.directory.approve', 'cms.faqs.approve', 'cms.blogs.approve', 'advertising.campaigns.approve'],
      },
      {
        title: 'Administrative tasks',
        path: '/dashboard/tasks',
        icon: ICONS.job,
        permissions: ['admin.tasks.view', 'admin.tasks.create', 'admin.tasks.assign'],
      },
    ],
  },
  {
    subheader: 'Content management',
    items: [
      {
        title: 'Catalog',
        path: '/dashboard/catalog',
        icon: ICONS.folder,
        permission: 'content.view',
      },
      {
        title: 'Video catalog',
        path: '/dashboard/videos',
        icon: ICONS.blog,
        permission: 'content.view',
      },
      {
        title: 'Content approval',
        path: '/dashboard/content/review',
        icon: ICONS.blog,
        permissions: ['content.submit', 'content.review', 'content.approve', 'content.publish'],
      },
      {
        title: 'Suitability checklist',
        path: '/dashboard/content/suitability',
        icon: ICONS.label,
        permission: 'content.suitability.manage',
      },
      {
        title: 'Release calendar',
        path: '/dashboard/content/releases',
        icon: ICONS.calendar,
        permission: 'content.view',
      },
      {
        title: 'Archived content',
        path: '/dashboard/content/archive',
        icon: ICONS.file,
        permission: 'content.view',
      },
      {
        title: 'Static pages',
        path: '/dashboard/cms/pages',
        icon: ICONS.file,
        permission: 'cms.pages.view',
      },
      {
        title: 'FAQ content',
        path: '/dashboard/cms/faqs',
        icon: ICONS.chat,
        permissions: ['cms.faqs.view', 'cms.faqs.manage', 'cms.faqs.approve'],
      },
      {
        title: 'Blog and articles',
        path: '/dashboard/cms/blogs',
        icon: ICONS.blog,
        permissions: ['cms.blogs.view', 'cms.blogs.manage', 'cms.blogs.approve'],
      },
      {
        title: 'Advertising',
        path: '/dashboard/advertising',
        icon: ICONS.ecommerce,
        permissions: ['advertising.campaigns.view', 'advertising.campaigns.manage', 'advertising.campaigns.approve'],
      },
      {
        title: 'Content licensing',
        path: '/dashboard/content/licensing',
        icon: ICONS.lock,
        permission: 'content.view',
      },
      {
        title: 'Content acquisition',
        path: '/dashboard/content/acquisition',
        icon: ICONS.invoice,
        permissions: ['licensing.acquisition.view', 'licensing.acquisition.manage', 'licensing.acquisition.approve'],
      },
    ],
  },
  {
    subheader: 'Media management',
    items: [
      {
        title: 'Media library',
        path: '/dashboard/media',
        icon: ICONS.blog,
        permission: 'media.view',
      },
    ],
  },
  {
    subheader: 'Customers',
    items: [
      { title: 'Customer accounts', path: '/dashboard/customers', icon: ICONS.user, permission: 'admin.users.view' },
      { title: 'Customer support', path: '/dashboard/support', icon: ICONS.chat, permissions: ['support.accounts.view', 'support.tickets.manage'] },
    ],
  },
  {
    subheader: 'Commercial partners',
    items: [
      {
        title: 'Partner directory',
        path: '/dashboard/partners',
        icon: ICONS.user,
        permissions: ['partners.directory.view', 'partners.directory.manage', 'partners.directory.approve'],
      },
    ],
  },
  {
    subheader: 'Subscriptions',
    items: [
      {
        title: 'Pay-per-view operations',
        path: '/dashboard/ppv',
        icon: ICONS.invoice,
        permission: 'ppv.operations.view',
      },
      {
        title: 'Subscriptions',
        path: '/dashboard/subscriptions',
        icon: ICONS.invoice,
        permission: 'subscriptions.view',
      },
      {
        title: 'Subscription adjustments',
        path: '/dashboard/subscriptions/adjustments',
        icon: ICONS.invoice,
        permission: 'subscriptions.adjustments.view',
      },
    ],
  },
  {
    subheader: 'Finance',
    items: [
      {
        title: 'Finance',
        path: '/dashboard/finance',
        icon: ICONS.invoice,
        permission: 'finance.payments.view',
      },
      {
        title: 'Expense claims',
        path: '/dashboard/finance/expenses',
        icon: ICONS.invoice,
        permission: 'finance.expenses.view',
      },
      {
        title: 'Budgets',
        path: '/dashboard/finance/budgets',
        icon: ICONS.invoice,
        permission: 'finance.budgets.view',
      },
      {
        title: 'Accounting & GL',
        path: '/dashboard/finance/accounting',
        icon: ICONS.invoice,
        permission: 'finance.accounting.view',
      },
      {
        title: 'Royalties & Revenue Share',
        path: '/dashboard/finance/royalties',
        icon: ICONS.invoice,
        permission: 'finance.royalties.view',
      },
    ],
  },
  {
    subheader: 'Marketing',
    items: [
      {
        title: 'Marketing',
        path: '/dashboard/marketing',
        icon: ICONS.blog,
        permission: 'marketing.campaigns.manage',
      },
      {
        title: 'Notification templates',
        path: '/dashboard/notification-templates',
        icon: ICONS.mail,
        permission: 'marketing.notifications.manage',
      },
      {
        title: 'Advertising & Experiments',
        path: '/dashboard/advertising/commercials',
        icon: ICONS.blog,
        permission: 'advertising.campaigns.view',
      },
    ],
  },
  {
    subheader: 'Analytics',
    items: [
      {
        title: 'Analytics & Reports',
        path: '/dashboard/analytics',
        icon: ICONS.analytics,
        permissions: ['analytics.audience.view', 'analytics.subscriptions.view', 'analytics.content.view', 'analytics.revenue.view', 'analytics.playback.view'],
      },
      {
        title: 'Executive BI & Targets',
        path: '/dashboard/analytics/executive',
        icon: ICONS.analytics,
        permission: 'analytics.revenue.view',
      },
      {
        title: 'Content & Retention BI',
        path: '/dashboard/analytics/content',
        icon: ICONS.analytics,
        permission: 'analytics.content.view',
      },
      {
        title: 'Revenue Intelligence',
        path: '/dashboard/analytics/revenue',
        icon: ICONS.analytics,
        permission: 'analytics.revenue.view',
      },
      {
        title: 'Subscriber Intelligence',
        path: '/dashboard/analytics/subscribers',
        icon: ICONS.analytics,
        permission: 'analytics.subscriptions.view',
      },
      {
        title: 'Audience & Search BI',
        path: '/dashboard/analytics/audience',
        icon: ICONS.analytics,
        permission: 'analytics.audience.view',
      },
      {
        title: 'Streaming & Infra BI',
        path: '/dashboard/analytics/streaming',
        icon: ICONS.analytics,
        permissions: ['analytics.playback.view', 'operations.health.view'],
      },
      {
        title: 'Commercial & Ad BI',
        path: '/dashboard/analytics/commercial',
        icon: ICONS.analytics,
        permissions: ['finance.royalties.view', 'advertising.campaigns.view'],
      },
      {
        title: 'Custom Dashboards',
        path: '/dashboard/analytics/custom-dashboards',
        icon: ICONS.analytics,
        permissions: ['analytics.audience.view', 'analytics.revenue.view', 'analytics.content.view'],
      },
      {
        title: 'Metric Definitions',
        path: '/dashboard/analytics/metric-definitions',
        icon: ICONS.analytics,
        permissions: ['analytics.audience.view', 'analytics.subscriptions.view', 'analytics.content.view', 'analytics.revenue.view', 'analytics.playback.view'],
      },
      {
        title: 'Analytics Alerts',
        path: '/dashboard/analytics/alerts',
        icon: ICONS.analytics,
        permission: 'operations.health.view',
      },
    ],
  },
  {
    subheader: 'Technical operations',
    items: [
      {
        title: 'Operations & reports',
        path: '/dashboard/operations',
        icon: ICONS.analytics,
        permissions: ['operations.health.view', 'operations.logs.view', 'operations.jobs.view', 'operations.jobs.retry', 'operations.incidents.manage', 'analytics.playback.view'],
      },
      {
        title: 'Live TV operations',
        path: '/dashboard/live-tv',
        icon: ICONS.calendar,
        permissions: ['operations.livetv.view', 'operations.livetv.schedule.manage', 'operations.livetv.takedown'],
      },
    ],
  },
  {
    subheader: 'Approvals and automation',
    items: [
      {
        title: 'Business rules',
        path: '/dashboard/operations/automation',
        icon: ICONS.job,
        permissions: ['operations.automation.view', 'operations.automation.manage'],
      },
    ],
  },
  {
    subheader: 'Access and security',
    items: [
      {
        title: 'Roles',
        path: '/dashboard/access/roles',
        icon: ICONS.lock,
        permission: 'admin.roles.view',
      },
      {
        title: 'Staff',
        path: '/dashboard/access/staff',
        icon: ICONS.user,
        permission: 'admin.staff.view',
      },
      {
        title: 'Departments',
        path: '/dashboard/access/departments',
        icon: ICONS.folder,
        permissions: ['admin.departments.view', 'admin.departments.manage'],
      },
      {
        title: 'Permissions',
        path: '/dashboard/access/permissions',
        icon: ICONS.parameter,
        permission: 'admin.permissions.view',
      },
      {
        title: 'Audit log',
        path: '/dashboard/access/audit',
        icon: ICONS.file,
        permission: 'audit.view',
      },
      {
        title: 'Privacy requests',
        path: '/dashboard/governance/privacy-requests',
        icon: ICONS.lock,
        permissions: ['privacy.requests.view', 'privacy.requests.manage', 'privacy.requests.approve'],
      },
      {
        title: 'Security & Governance',
        path: '/dashboard/governance/security',
        icon: ICONS.lock,
        permission: 'security.governance.view',
      },
    ],
  },
  {
    subheader: 'Platform configuration',
    items: [
      {
        title: 'General settings',
        path: '/dashboard/settings/general',
        icon: ICONS.parameter,
        permission: 'settings.general.manage',
      },
      {
        title: 'Platform & Ops Config',
        path: '/dashboard/settings/platform',
        icon: ICONS.parameter,
        permission: 'settings.general.manage',
      },
    ],
  },
];
