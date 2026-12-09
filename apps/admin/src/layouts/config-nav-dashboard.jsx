import { PERMISSIONS } from 'src/features/rbac/permissions';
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
        permissions: [PERMISSIONS.CONTENT_APPROVE, PERMISSIONS.LICENSING_ACQUISITION_APPROVE, PERMISSIONS.MEDIA_QUALITY_REVIEW, PERMISSIONS.MARKETING_CAMPAIGNS_APPROVE, PERMISSIONS.FINANCE_REFUNDS_APPROVE, PERMISSIONS.FINANCE_EXPENSES_APPROVE, PERMISSIONS.FINANCE_BUDGETS_APPROVE, PERMISSIONS.PARTNERS_DIRECTORY_APPROVE, PERMISSIONS.CMS_FAQS_APPROVE, PERMISSIONS.CMS_BLOGS_APPROVE, PERMISSIONS.ADVERTISING_CAMPAIGNS_APPROVE],
      },
      {
        title: 'Administrative tasks',
        path: '/dashboard/tasks',
        icon: ICONS.job,
        permissions: [PERMISSIONS.ADMIN_TASKS_VIEW, PERMISSIONS.ADMIN_TASKS_CREATE, PERMISSIONS.ADMIN_TASKS_ASSIGN],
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
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Video catalog',
        path: '/dashboard/videos',
        icon: ICONS.blog,
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Content approval',
        path: '/dashboard/content/review',
        icon: ICONS.blog,
        permissions: [PERMISSIONS.CONTENT_SUBMIT, PERMISSIONS.CONTENT_REVIEW, PERMISSIONS.CONTENT_APPROVE, PERMISSIONS.CONTENT_PUBLISH],
      },
      {
        title: 'Suitability checklist',
        path: '/dashboard/content/suitability',
        icon: ICONS.label,
        permission: PERMISSIONS.CONTENT_SUITABILITY_MANAGE,
      },
      {
        title: 'Release calendar',
        path: '/dashboard/content/releases',
        icon: ICONS.calendar,
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Archived content',
        path: '/dashboard/content/archive',
        icon: ICONS.file,
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Static pages',
        path: '/dashboard/cms/pages',
        icon: ICONS.file,
        permission: PERMISSIONS.CMS_PAGES_VIEW,
      },
      {
        title: 'FAQ content',
        path: '/dashboard/cms/faqs',
        icon: ICONS.chat,
        permissions: [PERMISSIONS.CMS_FAQS_VIEW, PERMISSIONS.CMS_FAQS_MANAGE, PERMISSIONS.CMS_FAQS_APPROVE],
      },
      {
        title: 'Blog and articles',
        path: '/dashboard/cms/blogs',
        icon: ICONS.blog,
        permissions: [PERMISSIONS.CMS_BLOGS_VIEW, PERMISSIONS.CMS_BLOGS_MANAGE, PERMISSIONS.CMS_BLOGS_APPROVE],
      },
      {
        title: 'Advertising',
        path: '/dashboard/advertising',
        icon: ICONS.ecommerce,
        permissions: [PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW, PERMISSIONS.ADVERTISING_CAMPAIGNS_MANAGE, PERMISSIONS.ADVERTISING_CAMPAIGNS_APPROVE],
      },
      {
        title: 'Content licensing',
        path: '/dashboard/content/licensing',
        icon: ICONS.lock,
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Content acquisition',
        path: '/dashboard/content/acquisition',
        icon: ICONS.invoice,
        permissions: [PERMISSIONS.LICENSING_ACQUISITION_VIEW, PERMISSIONS.LICENSING_ACQUISITION_MANAGE, PERMISSIONS.LICENSING_ACQUISITION_APPROVE],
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
        permission: PERMISSIONS.MEDIA_VIEW,
      },
    ],
  },
  {
    subheader: 'Customers',
    items: [
      { title: 'Customer accounts', path: '/dashboard/customers', icon: ICONS.user, permission: PERMISSIONS.ADMIN_USERS_VIEW },
      { title: 'Customer support', path: '/dashboard/support', icon: ICONS.chat, permissions: [PERMISSIONS.SUPPORT_ACCOUNTS_VIEW, PERMISSIONS.SUPPORT_TICKETS_MANAGE] },
    ],
  },
  {
    subheader: 'Commercial partners',
    items: [
      {
        title: 'Partner directory',
        path: '/dashboard/partners',
        icon: ICONS.user,
        permissions: [PERMISSIONS.PARTNERS_DIRECTORY_VIEW, PERMISSIONS.PARTNERS_DIRECTORY_MANAGE, PERMISSIONS.PARTNERS_DIRECTORY_APPROVE],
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
        permission: PERMISSIONS.PPV_OPERATIONS_VIEW,
      },
      {
        title: 'Subscriptions',
        path: '/dashboard/subscriptions',
        icon: ICONS.invoice,
        permission: PERMISSIONS.SUBSCRIPTIONS_VIEW,
      },
      {
        title: 'Subscription adjustments',
        path: '/dashboard/subscriptions/adjustments',
        icon: ICONS.invoice,
        permission: PERMISSIONS.SUBSCRIPTIONS_ADJUSTMENTS_VIEW,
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
        permission: PERMISSIONS.FINANCE_PAYMENTS_VIEW,
      },
      {
        title: 'Expense claims',
        path: '/dashboard/finance/expenses',
        icon: ICONS.invoice,
        permission: PERMISSIONS.FINANCE_EXPENSES_VIEW,
      },
      {
        title: 'Budgets',
        path: '/dashboard/finance/budgets',
        icon: ICONS.invoice,
        permission: PERMISSIONS.FINANCE_BUDGETS_VIEW,
      },
      {
        title: 'Accounting & GL',
        path: '/dashboard/finance/accounting',
        icon: ICONS.invoice,
        permission: PERMISSIONS.FINANCE_ACCOUNTING_VIEW,
      },
      {
        title: 'Royalties & Revenue Share',
        path: '/dashboard/finance/royalties',
        icon: ICONS.invoice,
        permission: PERMISSIONS.FINANCE_ROYALTIES_VIEW,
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
        permission: PERMISSIONS.MARKETING_CAMPAIGNS_MANAGE,
      },
      {
        title: 'Notification templates',
        path: '/dashboard/notification-templates',
        icon: ICONS.mail,
        permission: PERMISSIONS.MARKETING_NOTIFICATIONS_MANAGE,
      },
      {
        title: 'Advertising & Experiments',
        path: '/dashboard/advertising/commercials',
        icon: ICONS.blog,
        permission: PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW,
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
        permissions: [PERMISSIONS.ANALYTICS_AUDIENCE_VIEW, PERMISSIONS.ANALYTICS_SUBSCRIPTIONS_VIEW, PERMISSIONS.ANALYTICS_CONTENT_VIEW, PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW],
      },
      {
        title: 'Executive BI & Targets',
        path: '/dashboard/analytics/executive',
        icon: ICONS.analytics,
        permission: PERMISSIONS.ANALYTICS_REVENUE_VIEW,
      },
      {
        title: 'Content & Retention BI',
        path: '/dashboard/analytics/content',
        icon: ICONS.analytics,
        permission: PERMISSIONS.ANALYTICS_CONTENT_VIEW,
      },
      {
        title: 'Revenue Intelligence',
        path: '/dashboard/analytics/revenue',
        icon: ICONS.analytics,
        permission: PERMISSIONS.ANALYTICS_REVENUE_VIEW,
      },
      {
        title: 'Subscriber Intelligence',
        path: '/dashboard/analytics/subscribers',
        icon: ICONS.analytics,
        permission: PERMISSIONS.ANALYTICS_SUBSCRIPTIONS_VIEW,
      },
      {
        title: 'Audience & Search BI',
        path: '/dashboard/analytics/audience',
        icon: ICONS.analytics,
        permission: PERMISSIONS.ANALYTICS_AUDIENCE_VIEW,
      },
      {
        title: 'Streaming & Infra BI',
        path: '/dashboard/analytics/streaming',
        icon: ICONS.analytics,
        permissions: [PERMISSIONS.ANALYTICS_PLAYBACK_VIEW, PERMISSIONS.OPERATIONS_HEALTH_VIEW],
      },
      {
        title: 'Commercial & Ad BI',
        path: '/dashboard/analytics/commercial',
        icon: ICONS.analytics,
        permissions: [PERMISSIONS.FINANCE_ROYALTIES_VIEW, PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW],
      },
      {
        title: 'Custom Dashboards',
        path: '/dashboard/analytics/custom-dashboards',
        icon: ICONS.analytics,
        permissions: [PERMISSIONS.ANALYTICS_AUDIENCE_VIEW, PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.ANALYTICS_CONTENT_VIEW],
      },
      {
        title: 'Metric Definitions',
        path: '/dashboard/analytics/metric-definitions',
        icon: ICONS.analytics,
        permissions: [PERMISSIONS.ANALYTICS_AUDIENCE_VIEW, PERMISSIONS.ANALYTICS_SUBSCRIPTIONS_VIEW, PERMISSIONS.ANALYTICS_CONTENT_VIEW, PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW],
      },
      {
        title: 'Analytics Alerts',
        path: '/dashboard/analytics/alerts',
        icon: ICONS.analytics,
        permission: PERMISSIONS.OPERATIONS_HEALTH_VIEW,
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
        permissions: [PERMISSIONS.OPERATIONS_HEALTH_VIEW, PERMISSIONS.OPERATIONS_LOGS_VIEW, PERMISSIONS.OPERATIONS_JOBS_VIEW, PERMISSIONS.OPERATIONS_JOBS_RETRY, PERMISSIONS.OPERATIONS_INCIDENTS_MANAGE, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW],
      },
      {
        title: 'Live TV operations',
        path: '/dashboard/live-tv',
        icon: ICONS.calendar,
        permissions: [PERMISSIONS.OPERATIONS_LIVETV_VIEW, PERMISSIONS.OPERATIONS_LIVETV_SCHEDULE_MANAGE, PERMISSIONS.OPERATIONS_LIVETV_TAKEDOWN],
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
        permissions: [PERMISSIONS.OPERATIONS_AUTOMATION_VIEW, PERMISSIONS.OPERATIONS_AUTOMATION_MANAGE],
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
        permission: PERMISSIONS.ADMIN_ROLES_VIEW,
      },
      {
        title: 'Staff',
        path: '/dashboard/access/staff',
        icon: ICONS.user,
        permission: PERMISSIONS.ADMIN_STAFF_VIEW,
      },
      {
        title: 'Departments',
        path: '/dashboard/access/departments',
        icon: ICONS.folder,
        permissions: [PERMISSIONS.ADMIN_DEPARTMENTS_VIEW, PERMISSIONS.ADMIN_DEPARTMENTS_MANAGE],
      },
      {
        title: 'Permissions',
        path: '/dashboard/access/permissions',
        icon: ICONS.parameter,
        permission: PERMISSIONS.ADMIN_PERMISSIONS_VIEW,
      },
      {
        title: 'Audit log',
        path: '/dashboard/access/audit',
        icon: ICONS.file,
        permission: PERMISSIONS.AUDIT_VIEW,
      },
      {
        title: 'Privacy requests',
        path: '/dashboard/governance/privacy-requests',
        icon: ICONS.lock,
        permissions: [PERMISSIONS.PRIVACY_REQUESTS_VIEW, PERMISSIONS.PRIVACY_REQUESTS_MANAGE, PERMISSIONS.PRIVACY_REQUESTS_APPROVE],
      },
      {
        title: 'Security & Governance',
        path: '/dashboard/governance/security',
        icon: ICONS.lock,
        permission: PERMISSIONS.SECURITY_GOVERNANCE_VIEW,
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
        permission: PERMISSIONS.SETTINGS_GENERAL_MANAGE,
      },
      {
        title: 'Platform & Ops Config',
        path: '/dashboard/settings/platform',
        icon: ICONS.parameter,
        permission: PERMISSIONS.SETTINGS_GENERAL_MANAGE,
      },
    ],
  },
];
