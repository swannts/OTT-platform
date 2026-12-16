import { PERMISSIONS } from 'src/features/rbac/permissions';

export function isAdminShowcaseMode() {
  return true;
}

export const SHOWCASE_ADMIN_USER = {
  id: 1,
  name: 'Tariq Rahman',
  email: 'admin@tihd.tv',
  user_type: 'admin',
  is_super_admin: true,
  roles: [{ id: 1, name: 'Super Admin', slug: 'super_admin' }],
  permissions: Object.values(PERMISSIONS),
};

function recentDays(count = 14) {
  const days = [];
  const base = new Date('2026-12-16T00:00:00Z');
  for (let i = count - 1; i >= 0; i -= 1) {
    const d = new Date(base);
    d.setUTCDate(base.getUTCDate() - i);
    days.push(d.toISOString().slice(0, 10));
  }
  return days;
}

const DAYS = recentDays(14);

const CATALOG_ITEMS = [
  { id: 'movie-1', title: 'The Golden Age of Al-Andalus', name: 'The Golden Age of Al-Andalus', type: 'Movie', access: 'Paid', release_date: '2026-12-01', status: 'Published', language: 'English', views: 18420 },
  { id: 'movie-2', title: 'Pioneers of Science', name: 'Pioneers of Science', type: 'Movie', access: 'Paid', release_date: '2026-11-26', status: 'Published', language: 'English', views: 14210 },
  { id: 'movie-3', title: 'The Silk Road Caravan', name: 'The Silk Road Caravan', type: 'Movie', access: 'Free', release_date: '2026-11-20', status: 'Published', language: 'Bangla', views: 22950 },
  { id: 'movie-4', title: 'Garden of Ethics', name: 'Garden of Ethics', type: 'Movie', access: 'Paid', release_date: '2026-11-15', status: 'Published', language: 'Bangla', views: 16500 },
  { id: 'movie-5', title: 'Light of Cordoba', name: 'Light of Cordoba', type: 'Movie', access: 'Pay-Per-View', release_date: '2026-12-10', status: 'Published', language: 'English', views: 9840 },
  { id: 'series-1', title: 'The Andalus Chronicles', name: 'The Andalus Chronicles', type: 'Tvshow', access: 'Paid', release_date: '2026-11-09', status: 'Published', language: 'English', views: 31200 },
  { id: 'series-2', title: 'Voices of Bengal', name: 'Voices of Bengal', type: 'Tvshow', access: 'Paid', release_date: '2026-11-05', status: 'Published', language: 'Bangla', views: 27400 },
];

export function getShowcaseAdminResponse(path, method = 'GET') {
  const cleanPath = path.split('?')[0];

  if (cleanPath === '/api/admin/dashboard') {
    return {
      total_users: 4920,
      total_movies: 24,
      total_tvshows: 8,
      total_videos: 18,
      total_live_channels: 6,
      active_subscribers: 1480,
      monthly_revenue_bdt: 584200,
      pending_reviews: 2,
      approvals: {
        pending_content_reviews: 2,
        pending_refunds: 1,
        pending_expense_claims: 1,
        pending_ad_approvals: 0,
      },
    };
  }

  // Analytics endpoints (matching dashboard-view.jsx & analyticsHubApi contracts)
  if (cleanPath.includes('/analytics') && cleanPath.includes('/revenue')) {
    return {
      data: {
        currency: 'BDT',
        refund_total_minor: 980000,
        paid_expenses_minor: 14200000,
        recognized_revenue_minor: 56200000,
        ad_revenue: { paid_minor: 4800000, billed_minor: 5600000 },
        series: DAYS.flatMap((bucket, i) => [
          { bucket, currency: 'BDT', purchase_type: 'subscription', gross_minor: 3100000 + i * 160000 },
          { bucket, currency: 'BDT', purchase_type: 'ppv', gross_minor: 420000 + (i % 4) * 90000 },
        ]),
        refund_series: DAYS.map((bucket, i) => ({
          bucket,
          refund_minor: i % 4 === 0 ? 180000 : 35000,
        })),
        settlement_series: DAYS.map((bucket, i) => ({
          bucket,
          net_minor: 3250000 + i * 155000,
        })),
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/content')) {
    return {
      data: {
        daily_trend: DAYS.map((bucket, i) => ({
          bucket,
          qualified_views: 8400 + i * 340,
          unique_viewers: 5100 + i * 210,
          total_watch_seconds: (8400 + i * 340) * 1860,
        })),
        leaderboard: CATALOG_ITEMS.map((item) => ({
          id: item.id,
          title: item.title,
          content_type: item.type.toLowerCase(),
          qualified_views: item.views,
          unique_viewers: Math.round(item.views * 0.72),
          total_watch_seconds: item.views * 2100,
        })),
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/subscribers')) {
    return {
      data: {
        active_paid_subscribers: 1480,
        complimentary: 42,
        trials: 118,
        eligible_expiries: 196,
        renewals: 168,
        churned: 18,
        daily_growth: DAYS.map((bucket, i) => ({
          bucket,
          new_paid: 14 + (i % 5) * 3,
          renewals: 12 + (i % 4) * 2,
          churned: i % 3 === 0 ? 2 : 1,
        })),
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/audience')) {
    return {
      data: {
        daily_active: DAYS.map((bucket, i) => ({
          bucket,
          unique_viewers: 3900 + i * 95,
          returning_viewers: 2650 + i * 70,
        })),
        devices: [
          { device_type: 'Web Browser', viewers: 4120 },
          { device_type: 'Android Mobile', viewers: 3480 },
          { device_type: 'Smart TV', viewers: 1420 },
          { device_type: 'iOS', viewers: 980 },
        ],
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/streaming')) {
    return {
      data: {
        total_concurrent_viewers: 642,
        active_sessions: [
          { content_type: 'Live TV', viewers: 284 },
          { content_type: 'Movies', viewers: 218 },
          { content_type: 'Series', viewers: 140 },
        ],
        qoe_events: [
          { metric: 'Startup Success', value: '99.2%' },
          { metric: 'Avg Startup Latency', value: '420 ms' },
          { metric: 'Rebuffer Ratio', value: '0.45%' },
        ],
        media_jobs: [
          { status: 'completed', count: 148 },
          { status: 'processing', count: 3 },
          { status: 'failed', count: 0 },
        ],
      },
    };
  }

  if (cleanPath.includes('/executive')) {
    return {
      data: {
        period: '2026-12',
        collected_net_minor: 58420000,
        settled_net_minor: 52180000,
        cac_estimate_minor: 14500,
        clv_estimate_minor: 289000,
        revenue_forecast_minor: 64500000,
        new_paid_subscribers: 194,
        targets: [
          { department: 'content', metric: 'watch_hours', target: 2500, currency: 'COUNT' },
          { department: 'finance', metric: 'revenue_net_bdt', target: 600000, currency: 'BDT' },
          { department: 'marketing', metric: 'active_paid_subscribers', target: 1600, currency: 'COUNT' },
        ],
      },
    };
  }

  // Settings
  if (cleanPath.includes('/settings/general')) {
    if (method !== 'GET') {
      return { status: true, message: 'Showcase settings updated.' };
    }
    return {
      data: {
        app_name: { label: 'Business name', value: 'tihd.tv' },
        user_app_name: { label: 'Customer-facing app name', value: 'tihd.tv' },
        helpline_number: { label: 'Support phone', value: '+880 1700-000000' },
        inquriy_email: { label: 'Contact email', value: 'support@tihd.tv' },
        short_description: { label: 'Short description', value: 'tihd.tv — Islamic series, documentaries, live sacred broadcasts, and family-safe streaming.' },
      },
    };
  }

  // Catalog / Movies / Series / Genres / Live TV
  if (cleanPath.includes('/catalog') || cleanPath.includes('/movies') || cleanPath.includes('/tvshows') || cleanPath.includes('/videos')) {
    return {
      data: CATALOG_ITEMS,
      meta: { current_page: 1, last_page: 1, total: CATALOG_ITEMS.length, per_page: 25 },
    };
  }

  if (cleanPath.includes('/genres')) {
    return {
      data: [
        { id: 1, name: 'Islamic History', name_bn: 'ইসলামের ইতিহাস', status: 1 },
        { id: 2, name: 'Documentary', name_bn: 'ডকুমেন্টারি', status: 1 },
        { id: 3, name: 'Family Drama', name_bn: 'পারিবারিক নাটক', status: 1 },
        { id: 4, name: 'Kids & Animation', name_bn: 'শিশু ও অ্যানিমেশন', status: 1 },
      ],
    };
  }

  if (cleanPath.includes('/subscriptions/plans') || cleanPath.includes('/plans')) {
    return {
      data: [
        { id: 1, name: 'Free Tier', price: 0, currency: 'BDT', duration: 'month', duration_value: 1, status: 'active' },
        { id: 2, name: 'Basic Monthly', price: 199, currency: 'BDT', duration: 'month', duration_value: 1, status: 'active' },
        { id: 3, name: 'Standard Monthly VIP', price: 399, currency: 'BDT', duration: 'month', duration_value: 1, status: 'active' },
      ],
    };
  }

  if (cleanPath.includes('/staff')) {
    return {
      data: [
        { id: 1, name: 'Tariq Rahman', email: 'admin@tihd.tv', status: 'active', roles: ['Super Admin'] },
        { id: 2, name: 'Nusrat Jahan', email: 'editor@tihd.tv', status: 'active', roles: ['Content Reviewer'] },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }

  if (cleanPath.includes('/roles')) {
    return {
      data: [
        { id: 1, name: 'Super Admin', slug: 'super_admin', permissions_count: Object.keys(PERMISSIONS).length },
        { id: 2, name: 'Content Reviewer', slug: 'content_reviewer', permissions_count: 14 },
        { id: 3, name: 'Finance Controller', slug: 'finance_controller', permissions_count: 18 },
      ],
    };
  }

  if (method !== 'GET') {
    return { status: true, message: 'Showcase action simulated successfully.', data: {} };
  }

  return {
    data: [],
    meta: { current_page: 1, last_page: 1, total: 0, per_page: 25 },
  };
}
