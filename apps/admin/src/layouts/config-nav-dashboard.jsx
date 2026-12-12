import { paths } from 'src/routes/paths';

import { CONFIG } from 'src/config-global';

import { Iconify } from 'src/components/iconify';
import { SvgColor } from 'src/components/svg-color';

import { PERMISSIONS } from 'src/features/rbac/permissions';

// ----------------------------------------------------------------------

const icon = (name) => <SvgColor src={`${CONFIG.site.basePath}/assets/icons/navbar/${name}.svg`} />;

const solarIcon = (name) => <Iconify icon={`solar:${name}`} />;

const ICONS = {
  dashboard: icon('ic-dashboard'),
  folder: icon('ic-folder'),
  user: icon('ic-user'),
  // Overview
  approvals: solarIcon('inbox-in-bold-duotone'),
  tasks: solarIcon('checklist-minimalistic-bold-duotone'),
  // Content management
  videos: solarIcon('videocamera-record-bold-duotone'),
  review: solarIcon('verified-check-bold-duotone'),
  suitability: solarIcon('check-circle-bold-duotone'),
  releases: solarIcon('calendar-bold-duotone'),
  archive: solarIcon('archive-bold-duotone'),
  pages: solarIcon('document-text-bold-duotone'),
  faqs: solarIcon('chat-round-dots-bold-duotone'),
  blogs: solarIcon('pen-new-square-bold-duotone'),
  advertising: solarIcon('megaphone-bold-duotone'),
  licensing: solarIcon('diploma-verified-bold-duotone'),
  acquisition: solarIcon('hand-shake-bold-duotone'),
  // Media & Customers & Partners
  media: solarIcon('gallery-bold-duotone'),
  support: solarIcon('chat-round-dots-bold-duotone'),
  partners: solarIcon('buildings-2-bold-duotone'),
  // Subscriptions
  ppv: solarIcon('ticket-sale-bold-duotone'),
  subscriptions: solarIcon('card-recive-bold-duotone'),
  adjustments: solarIcon('tuning-2-bold-duotone'),
  // Finance
  finance: solarIcon('banknote-2-bold-duotone'),
  expenses: solarIcon('bill-list-bold-duotone'),
  budgets: solarIcon('pie-chart-2-bold-duotone'),
  accounting: solarIcon('calculator-bold-duotone'),
  royalties: solarIcon('hand-money-bold-duotone'),
  // Marketing
  marketing: solarIcon('gift-bold-duotone'),
  notifications: solarIcon('letter-bold-duotone'),
  commercials: solarIcon('presentation-graph-bold-duotone'),
  // Analytics (unique icon per item)
  analyticsOverview: solarIcon('chart-2-bold-duotone'),
  analyticsExecutive: solarIcon('target-bold-duotone'),
  analyticsContent: solarIcon('clapperboard-play-bold-duotone'),
  analyticsRevenue: solarIcon('wallet-money-bold-duotone'),
  analyticsSubscribers: solarIcon('users-group-rounded-bold-duotone'),
  analyticsAudience: solarIcon('magnifer-zoom-in-bold-duotone'),
  analyticsStreaming: solarIcon('server-square-cloud-bold-duotone'),
  analyticsCommercial: solarIcon('megaphone-bold-duotone'),
  analyticsCustom: solarIcon('widget-4-bold-duotone'),
  analyticsDefinitions: solarIcon('book-bookmark-bold-duotone'),
  analyticsAlerts: solarIcon('bell-bing-bold-duotone'),
  // Technical operations & Automation
  operations: solarIcon('server-path-bold-duotone'),
  liveTv: solarIcon('tv-bold-duotone'),
  automation: solarIcon('cpu-bolt-bold-duotone'),
  // Access and security
  roles: solarIcon('shield-user-bold-duotone'),
  staff: solarIcon('user-id-bold-duotone'),
  departments: solarIcon('buildings-2-bold-duotone'),
  permissions: solarIcon('key-bold-duotone'),
  audit: solarIcon('clipboard-list-bold-duotone'),
  privacy: solarIcon('incognito-bold-duotone'),
  security: solarIcon('shield-check-bold-duotone'),
  // Platform configuration
  generalSettings: solarIcon('settings-bold-duotone'),
  platformSettings: solarIcon('tuning-2-bold-duotone'),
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
        icon: ICONS.approvals,
        permissions: [PERMISSIONS.CONTENT_APPROVE, PERMISSIONS.LICENSING_ACQUISITION_APPROVE, PERMISSIONS.MEDIA_QUALITY_REVIEW, PERMISSIONS.MARKETING_CAMPAIGNS_APPROVE, PERMISSIONS.FINANCE_REFUNDS_APPROVE, PERMISSIONS.FINANCE_EXPENSES_APPROVE, PERMISSIONS.FINANCE_BUDGETS_APPROVE, PERMISSIONS.PARTNERS_DIRECTORY_APPROVE, PERMISSIONS.CMS_FAQS_APPROVE, PERMISSIONS.CMS_BLOGS_APPROVE, PERMISSIONS.ADVERTISING_CAMPAIGNS_APPROVE],
      },
      {
        title: 'Administrative tasks',
        path: '/dashboard/tasks',
        icon: ICONS.tasks,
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
        icon: ICONS.videos,
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Content approval',
        path: '/dashboard/content/review',
        icon: ICONS.review,
        permissions: [PERMISSIONS.CONTENT_SUBMIT, PERMISSIONS.CONTENT_REVIEW, PERMISSIONS.CONTENT_APPROVE, PERMISSIONS.CONTENT_PUBLISH],
      },
      {
        title: 'Suitability checklist',
        path: '/dashboard/content/suitability',
        icon: ICONS.suitability,
        permission: PERMISSIONS.CONTENT_SUITABILITY_MANAGE,
      },
      {
        title: 'Release calendar',
        path: '/dashboard/content/releases',
        icon: ICONS.releases,
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Archived content',
        path: '/dashboard/content/archive',
        icon: ICONS.archive,
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Static pages',
        path: '/dashboard/cms/pages',
        icon: ICONS.pages,
        permission: PERMISSIONS.CMS_PAGES_VIEW,
      },
      {
        title: 'FAQ content',
        path: '/dashboard/cms/faqs',
        icon: ICONS.faqs,
        permissions: [PERMISSIONS.CMS_FAQS_VIEW, PERMISSIONS.CMS_FAQS_MANAGE, PERMISSIONS.CMS_FAQS_APPROVE],
      },
      {
        title: 'Blog and articles',
        path: '/dashboard/cms/blogs',
        icon: ICONS.blogs,
        permissions: [PERMISSIONS.CMS_BLOGS_VIEW, PERMISSIONS.CMS_BLOGS_MANAGE, PERMISSIONS.CMS_BLOGS_APPROVE],
      },
      {
        title: 'Advertising',
        path: '/dashboard/advertising',
        icon: ICONS.advertising,
        permissions: [PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW, PERMISSIONS.ADVERTISING_CAMPAIGNS_MANAGE, PERMISSIONS.ADVERTISING_CAMPAIGNS_APPROVE],
      },
      {
        title: 'Content licensing',
        path: '/dashboard/content/licensing',
        icon: ICONS.licensing,
        permission: PERMISSIONS.CONTENT_VIEW,
      },
      {
        title: 'Content acquisition',
        path: '/dashboard/content/acquisition',
        icon: ICONS.acquisition,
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
        icon: ICONS.media,
        permission: PERMISSIONS.MEDIA_VIEW,
      },
    ],
  },
  {
    subheader: 'Customers',
    items: [
      { title: 'Customer accounts', path: '/dashboard/customers', icon: ICONS.user, permission: PERMISSIONS.ADMIN_USERS_VIEW },
      { title: 'Customer support', path: '/dashboard/support', icon: ICONS.support, permissions: [PERMISSIONS.SUPPORT_ACCOUNTS_VIEW, PERMISSIONS.SUPPORT_TICKETS_MANAGE] },
    ],
  },
  {
    subheader: 'Commercial partners',
    items: [
      {
        title: 'Partner directory',
        path: '/dashboard/partners',
        icon: ICONS.partners,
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
        icon: ICONS.ppv,
        permission: PERMISSIONS.PPV_OPERATIONS_VIEW,
      },
      {
        title: 'Subscriptions',
        path: '/dashboard/subscriptions',
        icon: ICONS.subscriptions,
        permission: PERMISSIONS.SUBSCRIPTIONS_VIEW,
      },
      {
        title: 'Subscription adjustments',
        path: '/dashboard/subscriptions/adjustments',
        icon: ICONS.adjustments,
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
        icon: ICONS.finance,
        permission: PERMISSIONS.FINANCE_PAYMENTS_VIEW,
      },
      {
        title: 'Expense claims',
        path: '/dashboard/finance/expenses',
        icon: ICONS.expenses,
        permission: PERMISSIONS.FINANCE_EXPENSES_VIEW,
      },
      {
        title: 'Budgets',
        path: '/dashboard/finance/budgets',
        icon: ICONS.budgets,
        permission: PERMISSIONS.FINANCE_BUDGETS_VIEW,
      },
      {
        title: 'Accounting & GL',
        path: '/dashboard/finance/accounting',
        icon: ICONS.accounting,
        permission: PERMISSIONS.FINANCE_ACCOUNTING_VIEW,
      },
      {
        title: 'Royalties & Revenue Share',
        path: '/dashboard/finance/royalties',
        icon: ICONS.royalties,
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
        icon: ICONS.marketing,
        permission: PERMISSIONS.MARKETING_CAMPAIGNS_MANAGE,
      },
      {
        title: 'Notification templates',
        path: '/dashboard/notification-templates',
        icon: ICONS.notifications,
        permission: PERMISSIONS.MARKETING_NOTIFICATIONS_MANAGE,
      },
      {
        title: 'Advertising & Experiments',
        path: '/dashboard/advertising/commercials',
        icon: ICONS.commercials,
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
        icon: ICONS.analyticsOverview,
        permissions: [PERMISSIONS.ANALYTICS_AUDIENCE_VIEW, PERMISSIONS.ANALYTICS_SUBSCRIPTIONS_VIEW, PERMISSIONS.ANALYTICS_CONTENT_VIEW, PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW],
      },
      {
        title: 'Executive BI & Targets',
        path: '/dashboard/analytics/executive',
        icon: ICONS.analyticsExecutive,
        permission: PERMISSIONS.ANALYTICS_REVENUE_VIEW,
      },
      {
        title: 'Content & Retention BI',
        path: '/dashboard/analytics/content',
        icon: ICONS.analyticsContent,
        permission: PERMISSIONS.ANALYTICS_CONTENT_VIEW,
      },
      {
        title: 'Revenue Intelligence',
        path: '/dashboard/analytics/revenue',
        icon: ICONS.analyticsRevenue,
        permission: PERMISSIONS.ANALYTICS_REVENUE_VIEW,
      },
      {
        title: 'Subscriber Intelligence',
        path: '/dashboard/analytics/subscribers',
        icon: ICONS.analyticsSubscribers,
        permission: PERMISSIONS.ANALYTICS_SUBSCRIPTIONS_VIEW,
      },
      {
        title: 'Audience & Search BI',
        path: '/dashboard/analytics/audience',
        icon: ICONS.analyticsAudience,
        permission: PERMISSIONS.ANALYTICS_AUDIENCE_VIEW,
      },
      {
        title: 'Streaming & Infra BI',
        path: '/dashboard/analytics/streaming',
        icon: ICONS.analyticsStreaming,
        permissions: [PERMISSIONS.ANALYTICS_PLAYBACK_VIEW, PERMISSIONS.OPERATIONS_HEALTH_VIEW],
      },
      {
        title: 'Commercial & Ad BI',
        path: '/dashboard/analytics/commercial',
        icon: ICONS.analyticsCommercial,
        permissions: [PERMISSIONS.FINANCE_ROYALTIES_VIEW, PERMISSIONS.ADVERTISING_CAMPAIGNS_VIEW],
      },
      {
        title: 'Custom Dashboards',
        path: '/dashboard/analytics/custom-dashboards',
        icon: ICONS.analyticsCustom,
        permissions: [PERMISSIONS.ANALYTICS_AUDIENCE_VIEW, PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.ANALYTICS_CONTENT_VIEW],
      },
      {
        title: 'Metric Definitions',
        path: '/dashboard/analytics/metric-definitions',
        icon: ICONS.analyticsDefinitions,
        permissions: [PERMISSIONS.ANALYTICS_AUDIENCE_VIEW, PERMISSIONS.ANALYTICS_SUBSCRIPTIONS_VIEW, PERMISSIONS.ANALYTICS_CONTENT_VIEW, PERMISSIONS.ANALYTICS_REVENUE_VIEW, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW],
      },
      {
        title: 'Analytics Alerts',
        path: '/dashboard/analytics/alerts',
        icon: ICONS.analyticsAlerts,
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
        icon: ICONS.operations,
        permissions: [PERMISSIONS.OPERATIONS_HEALTH_VIEW, PERMISSIONS.OPERATIONS_LOGS_VIEW, PERMISSIONS.OPERATIONS_JOBS_VIEW, PERMISSIONS.OPERATIONS_JOBS_RETRY, PERMISSIONS.OPERATIONS_INCIDENTS_MANAGE, PERMISSIONS.ANALYTICS_PLAYBACK_VIEW],
      },
      {
        title: 'Live TV operations',
        path: '/dashboard/live-tv',
        icon: ICONS.liveTv,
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
        icon: ICONS.automation,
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
        icon: ICONS.roles,
        permission: PERMISSIONS.ADMIN_ROLES_VIEW,
      },
      {
        title: 'Staff',
        path: '/dashboard/access/staff',
        icon: ICONS.staff,
        permission: PERMISSIONS.ADMIN_STAFF_VIEW,
      },
      {
        title: 'Departments',
        path: '/dashboard/access/departments',
        icon: ICONS.departments,
        permissions: [PERMISSIONS.ADMIN_DEPARTMENTS_VIEW, PERMISSIONS.ADMIN_DEPARTMENTS_MANAGE],
      },
      {
        title: 'Permissions',
        path: '/dashboard/access/permissions',
        icon: ICONS.permissions,
        permission: PERMISSIONS.ADMIN_PERMISSIONS_VIEW,
      },
      {
        title: 'Audit log',
        path: '/dashboard/access/audit',
        icon: ICONS.audit,
        permission: PERMISSIONS.AUDIT_VIEW,
      },
      {
        title: 'Privacy requests',
        path: '/dashboard/governance/privacy-requests',
        icon: ICONS.privacy,
        permissions: [PERMISSIONS.PRIVACY_REQUESTS_VIEW, PERMISSIONS.PRIVACY_REQUESTS_MANAGE, PERMISSIONS.PRIVACY_REQUESTS_APPROVE],
      },
      {
        title: 'Security & Governance',
        path: '/dashboard/governance/security',
        icon: ICONS.security,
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
        icon: ICONS.generalSettings,
        permission: PERMISSIONS.SETTINGS_GENERAL_MANAGE,
      },
      {
        title: 'Integrations',
        path: '/dashboard/settings/integrations',
        icon: ICONS.platformSettings,
        permission: PERMISSIONS.SETTINGS_INTEGRATIONS_MANAGE,
      },
      {
        title: 'Platform & Ops Config',
        path: '/dashboard/settings/platform',
        icon: ICONS.platformSettings,
        permission: PERMISSIONS.SETTINGS_GENERAL_MANAGE,
      },
    ],
  },
];
