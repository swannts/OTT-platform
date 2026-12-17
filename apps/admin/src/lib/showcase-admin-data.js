import { PERMISSIONS } from 'src/features/rbac/permissions';

export function isAdminShowcaseMode() {
  return process.env.NEXT_PUBLIC_SHOWCASE_MODE === 'true' || process.env.NEXT_PUBLIC_SHOWCASE_MODE === '1';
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

const CUSTOMERS = [
  { id: 101, name: 'Tariq Rahman', email: 'tariq.rahman@tihd.tv', mobile: '+8801711000101', plan: 'Standard Monthly VIP', status: 'active', joined_at: '2026-10-12' },
  { id: 102, name: 'Fatima Begum', email: 'fatima.begum@tihd.tv', mobile: '+8801711000102', plan: 'Basic Monthly', status: 'active', joined_at: '2026-11-03' },
  { id: 103, name: 'Mahmudul Hasan', email: 'mahmudul.h@tihd.tv', mobile: '+8801711000103', plan: 'Standard Monthly VIP', status: 'active', joined_at: '2026-11-19' },
  { id: 104, name: 'Nusrat Jahan', email: 'nusrat.j@tihd.tv', mobile: '+8801711000104', plan: 'Free Tier', status: 'active', joined_at: '2026-12-01' },
];

const PLANS = [
  { id: 1, name: 'Free Tier', price: 0, currency: 'BDT', duration: 'month', duration_value: 1, status: 'active', active_subscribers: 3440 },
  { id: 2, name: 'Basic Monthly', price: 199, currency: 'BDT', duration: 'month', duration_value: 1, status: 'active', active_subscribers: 540 },
  { id: 3, name: 'Standard Monthly VIP', price: 399, currency: 'BDT', duration: 'month', duration_value: 1, status: 'active', active_subscribers: 940 },
];

const LIVE_CHANNELS = [
  { id: 'live-1', name: 'Makkah Live', category: 'Sacred Broadcasts', status: 'online', health: 'healthy', bitrate_kbps: 4500, viewers: 142 },
  { id: 'live-2', name: 'Madinah Live', category: 'Sacred Broadcasts', status: 'online', health: 'healthy', bitrate_kbps: 4500, viewers: 98 },
  { id: 'live-3', name: 'Quran Recitation TV', category: 'Knowledge & Quran', status: 'online', health: 'healthy', bitrate_kbps: 3200, viewers: 44 },
];

const TASKS = [
  { id: 'task-1', title: 'Review Bangla subtitles for Baghdad: City of Peace', department: 'content', priority: 'high', status: 'in_progress', assignee: 'Nusrat Jahan', due_date: '2026-12-18' },
  { id: 'task-2', title: 'Reconcile December SSLCOMMERZ payout batch', department: 'finance', priority: 'high', status: 'pending', assignee: 'Tariq Rahman', due_date: '2026-12-20' },
  { id: 'task-3', title: 'Approve Q1 Ramadan trailer banner artwork', department: 'marketing', priority: 'medium', status: 'completed', assignee: 'Tariq Rahman', due_date: '2026-12-15' },
];

// These fixtures are deliberately static: showcase actions are simulated and
// never create or modify application database records.
const SHOWCASE_REVIEW_QUEUE = [
  { id: 'review-301', submission_id: 'sub-301', content_id: 'movie-1', title: 'The Golden Age of Al-Andalus', title_bn: 'আল-আন্দালুসের স্বর্ণযুগ', content_type: 'movie', revision_number: 2, submitted_by: 'Nusrat Jahan', submitted_at: '2026-12-15T09:30:00Z', status: 'in_review', review_details: 'Updated Bangla subtitles and artwork', poster_url: '/showcase/poster-7.svg', checklist_complete: true },
  { id: 'review-302', submission_id: 'sub-302', content_id: 'series-2', title: 'Voices of Bengal', title_bn: 'বাংলার কণ্ঠ', content_type: 'tvshow', revision_number: 1, submitted_by: 'Mahmudul Hasan', submitted_at: '2026-12-14T15:10:00Z', status: 'pending', review_details: 'Initial catalog submission', poster_url: '/showcase/poster-8.svg', checklist_complete: false },
];

const SHOWCASE_MEDIA_ASSETS = [
  { id: 201, display_name: 'The Golden Age of Al-Andalus — master', original_name: 'andalus-master-1080p.mp4', provider: 'Local', processing_provider: 'local', status: 'ready', processing_status: 'completed', quality_status: 'approved', duration_seconds: 5520, size_bytes: 1499463680, resolution: '1920x1080', codec: 'H.264', content_id: 'movie-1', content_title: 'The Golden Age of Al-Andalus', created_at: '2026-12-10T10:15:00Z' },
  { id: 202, display_name: 'Voices of Bengal — episode 1', original_name: 'voices-of-bengal-ep01.mp4', provider: 'Local', processing_provider: 'local', status: 'processing', processing_status: 'processing', quality_status: 'awaiting_review', duration_seconds: 2640, size_bytes: 824180736, resolution: '1920x1080', codec: 'H.264', content_id: 'series-2', content_title: 'Voices of Bengal', created_at: '2026-12-12T08:45:00Z' },
  { id: 203, display_name: 'Quran Stories — source upload', original_name: 'quran-stories-source.mp4', provider: 'Local', processing_provider: 'local', status: 'failed', processing_status: 'failed', quality_status: 'not_reviewed', duration_seconds: 3180, size_bytes: 512884224, resolution: '1280x720', codec: 'H.264', content_id: null, content_title: null, created_at: '2026-12-13T12:20:00Z' },
];

const SHOWCASE_TICKETS = [
  { id: 'ticket-701', ticket_number: 'SUP-2026-0701', subject: 'Unable to restore my subscription', customer_name: 'Fatima Begum', customer_email: 'fatima.begum@tihd.tv', category: 'billing', priority: 'high', status: 'open', assigned_to: 'Nusrat Jahan', created_at: '2026-12-15T11:20:00Z' },
  { id: 'ticket-702', ticket_number: 'SUP-2026-0702', subject: 'Bangla subtitles are out of sync', customer_name: 'Mahmudul Hasan', customer_email: 'mahmudul.h@tihd.tv', category: 'playback', priority: 'normal', status: 'in_progress', assigned_to: 'Tariq Rahman', created_at: '2026-12-14T17:05:00Z' },
];

function showcaseList(data, path, extra = {}) {
  const query = new URLSearchParams(path.split('?')[1] || '');
  const page = Math.max(1, Number(query.get('page') || 1));
  const perPage = Math.max(1, Math.min(100, Number(query.get('per_page') || 25)));
  const search = (query.get('search') || query.get('q') || '').trim().toLowerCase();
  const filtered = search
    ? data.filter((item) => JSON.stringify(item).toLowerCase().includes(search))
    : data;
  const start = (page - 1) * perPage;
  return {
    data: filtered.slice(start, start + perPage),
    meta: { current_page: page, last_page: Math.max(1, Math.ceil(filtered.length / perPage)), total: filtered.length, per_page: perPage },
    ...extra,
  };
}

function showcaseItem(data, id) {
  return data.find((item) => String(item.id) === String(id)) || data[0] || null;
}

export function getShowcaseAdminResponse(path, method = 'GET') {
  const cleanPath = path.split('?')[0].replace(/\/+$/, '');

  if (method !== 'GET' && method !== 'HEAD') {
    return { status: true, message: 'Showcase action simulated successfully. No database records were changed.', data: { showcase: true } };
  }

  if (cleanPath === '/api/admin/dashboard') {
    return {
      viewers: 4920,
      movies: 24,
      series: 8,
      videos: 18,
      channels: 6,
      subscribers: 1480,
      trialSubscribers: 118,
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

  if (cleanPath === '/api/admin/notifications/counts') {
    return { data: { approvals: 4, tasks: 2, alerts: 1, total: 7 } };
  }

  if (cleanPath === '/api/admin/analytics/overview') return { data: { audience: { active_accounts: 4920, new_subscribers: 194 }, subscriptions: { new_subscribers: 194, mrr_by_currency: [{ currency: 'BDT', mrr: 482460 }] }, content: { watch_hours: 18642 }, revenue: { paid_payment_count: 2841 }, playback: { startup_failures: 18 }, trend: DAYS.slice(-7).map((date, i) => ({ date, viewers: 3900 + i * 95, revenue_minor: 3200000 + i * 145000 })) } };
  if (cleanPath === '/api/admin/analytics/hub/content/search') return { data: CATALOG_ITEMS.map((item) => ({ id: item.id, title: item.title, content_type: item.type.toLowerCase(), views: item.views, status: 'published' })) };
  if (cleanPath === '/api/admin/analytics/hub/attribution-policies') return { data: [{ key: 'first_touch', name: 'First-touch attribution', window_days: 30, enabled: true }, { key: 'last_touch', name: 'Last-touch attribution', window_days: 7, enabled: true }] };
  if (cleanPath === '/api/admin/analytics/hub/custom-dashboards/metric-widget') return { data: { label: 'Monthly recurring revenue', value: 482460, currency: 'BDT', trend_pct: 8.4, series: DAYS.slice(-7).map((date, i) => ({ date, value: 420000 + i * 8900 })) } };
  if (cleanPath === '/api/admin/analytics/hub/entity') return { data: { entity_type: 'movie', entity_id: 'movie-1', title: CATALOG_ITEMS[0].title, qualified_views: 18420, unique_viewers: 13262, watch_hours: 10745, completion_rate_pct: 78.4, daily_trend: DAYS.slice(-7).map((metric_date, i) => ({ metric_date, qualified_views: 1100 + i * 45 })) } };
  if (/^\/api\/admin\/analytics\/reports\/[^/]+$/.test(cleanPath)) return { data: { id: cleanPath.split('/').at(-1), title: 'Monthly BDT Revenue & Settlement Report', period: '2026-12', format: 'CSV', status: 'ready', created_at: '2026-12-16T02:00:00Z', summary: { gross_minor: 65550000, refunds_minor: 980000, net_minor: 64570000, currency: 'BDT' } } };

  if (cleanPath === '/api/admin/tasks') return showcaseList(TASKS, path, { summary: { total: 3, overdue: 0, due_soon: 2 } });
  if (/^\/api\/admin\/tasks\/task-[^/]+$/.test(cleanPath)) return { data: showcaseItem(TASKS, cleanPath.split('/').at(-1)) };
  if (cleanPath === '/api/admin/tasks/assignees' || cleanPath === '/api/admin/staff/invitations') return { data: [{ id: 1, name: 'Tariq Rahman', email: 'admin@tihd.tv' }, { id: 2, name: 'Nusrat Jahan', email: 'editor@tihd.tv' }] };
  if (cleanPath === '/api/admin/tasks/departments') return { data: [{ id: 1, name: 'Content & Editorial', slug: 'content' }, { id: 2, name: 'Finance & Royalties', slug: 'finance' }, { id: 3, name: 'Marketing & Growth', slug: 'marketing' }] };
  if (cleanPath === '/api/admin/tasks/recurring') return showcaseList([{ id: 'rec-1', title: 'Daily media processing health check', cadence: 'daily', department: 'media', is_active: true, next_run_at: '2026-12-17T08:00:00Z' }, { id: 'rec-2', title: 'Monthly royalty reconciliation', cadence: 'monthly', department: 'finance', is_active: true, next_run_at: '2027-01-01T08:00:00Z' }], path);
  if (/^\/api\/admin\/cms\/(blogs|faqs|pages)\/by-slug\/[^/]+$/.test(cleanPath)) {
    const slug = decodeURIComponent(cleanPath.split('/').at(-1));
    const kind = cleanPath.split('/')[4];
    return { data: { id: `${kind}-1`, slug, title: slug.replaceAll('-', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase()), name: slug.replaceAll('-', ' '), status: 'published', body: 'Showcase editorial content for the NOOR Islamic Cinema demonstration.', locale: 'en', updated_at: '2026-12-15T10:00:00Z' } };
  }
  if (/^\/api\/admin\/cms\/(blogs|faqs|pages)\/revisions\/[^/]+$/.test(cleanPath)) return { data: { id: cleanPath.split('/').at(-1), title: 'Ramadan viewing guide', revision_number: 2, status: 'pending_review', content: 'A curated guide to family-friendly viewing during Ramadan.', created_by: 'Nusrat Jahan', created_at: '2026-12-15T12:00:00Z' } };
  if (/^\/api\/admin\/automation\/rules$/.test(cleanPath)) return showcaseList([{ id: 'rule-1', name: 'Expire unpaid PPV holds', trigger: 'payment.pending_timeout', status: 'active', last_run_at: '2026-12-16T05:00:00Z', success_rate_pct: 99.8 }, { id: 'rule-2', name: 'Daily Asia/Dhaka analytics rollup', trigger: 'schedule.daily', status: 'active', last_run_at: '2026-12-16T04:00:00Z', success_rate_pct: 100 }], path);
  if (cleanPath === '/api/admin/automation/executions') return showcaseList([{ id: 'run-101', rule_id: 'rule-1', rule_name: 'Expire unpaid PPV holds', status: 'completed', started_at: '2026-12-16T05:00:00Z', duration_ms: 842 }, { id: 'run-100', rule_id: 'rule-2', rule_name: 'Daily Asia/Dhaka analytics rollup', status: 'completed', started_at: '2026-12-16T04:00:00Z', duration_ms: 2610 }], path);
  if (/^\/api\/admin\/automation\/rules\/[^/]+\/versions$/.test(cleanPath)) return { data: [{ id: 'rule-ver-2', version: 2, status: 'active', created_by: 'Tariq Rahman', created_at: '2026-12-10T08:00:00Z' }, { id: 'rule-ver-1', version: 1, status: 'superseded', created_by: 'Tariq Rahman', created_at: '2026-11-20T08:00:00Z' }] };
  if (/^\/api\/admin\/marketing\/campaigns\/[^/]+\/analytics$/.test(cleanPath)) return { data: { impressions: 142000, clicks: 8200, conversions: 2980, reach: 118000, click_through_rate_pct: 5.77, conversion_rate_pct: 2.1, daily: DAYS.slice(-7).map((date, i) => ({ date, impressions: 18000 + i * 800, clicks: 900 + i * 35 })) } };
  if (/^\/api\/admin\/support\/tickets\/[^/]+$/.test(cleanPath)) return { data: { ...SHOWCASE_TICKETS[0], description: 'The customer needs help restoring access after a recent payment.', messages: [{ id: 'msg-1', author: 'Fatima Begum', body: 'My subscription payment completed but access is still locked.', created_at: '2026-12-15T11:20:00Z' }], attachments: [], sla_due_at: '2026-12-15T12:00:00Z' } };
  if (/^\/api\/admin\/support\/tickets\/[^/]+\/(attachments|survey)$/.test(cleanPath)) return { data: cleanPath.endsWith('/attachments') ? [] : { score: null, response: null } };
  if (/^\/api\/admin\/roles\/[^/]+$/.test(cleanPath)) return { data: { id: 2, name: 'Content Reviewer', slug: 'content_reviewer', permissions: ['content.review.view', 'content.review.approve', 'content.suitability.manage'], users_count: 2, is_system: false } };
  if (/^\/api\/admin\/departments\/[^/]+$/.test(cleanPath)) return { data: { id: 1, name: 'Content & Editorial', slug: 'content', description: 'Catalog, editorial review, localization and release operations.', staff: [{ id: 2, name: 'Nusrat Jahan', email: 'editor@tihd.tv', role: 'Content Reviewer' }] } };
  if (/^\/api\/admin\/staff\/[^/]+\/permissions$/.test(cleanPath)) return { data: { staff_id: cleanPath.split('/')[4], direct_permissions: [], inherited_permissions: ['content.review.view', 'content.review.approve', 'content.suitability.manage'] } };
  if (/^\/api\/admin\/partners\/[^/]+$/.test(cleanPath)) return { data: { id: 1, name: 'Crescent Studios BD', type: 'Content Licensor', status: 'active', revenue_share_pct: 25, contact_name: 'Amina Chowdhury', contact_email: 'rights@crescent.example', active_contracts: 3, pending_statements: 1 } };

  // Editorial review and rights management pages.
  if (cleanPath === '/api/admin/approvals/inbox' || cleanPath === '/api/admin/content/review-queue' || cleanPath === '/api/admin/content/reviews') {
    return showcaseList(SHOWCASE_REVIEW_QUEUE, path, { summary: { pending: 2, in_review: 1, approved: 0 } });
  }
  if (cleanPath === '/api/admin/approvals/reviewers') {
    return showcaseList([
      { id: 2, name: 'Nusrat Jahan', email: 'editor@tihd.tv', role: 'Content Reviewer', availability: 'available', active_assignments: 1 },
      { id: 3, name: 'Mahmudul Hasan', email: 'reviewer@tihd.tv', role: 'Content Reviewer', availability: 'available', active_assignments: 0 },
    ], path);
  }
  if (cleanPath === '/api/admin/content/duplicates') {
    return showcaseList([{ id: 'dup-1', title: 'Voices of Bengal', matching_title: 'Voices of Bengal — Season 1', match_type: 'normalized_title', confidence: 0.94, status: 'needs_review' }], path);
  }
  if (cleanPath === '/api/admin/content/suitability/criteria') {
    return showcaseList([
      { id: 1, key: 'violence', name: 'Violence', name_bn: 'সহিংসতা', description: 'Record observed context for editorial review.', active: true, sort_order: 1 },
      { id: 2, key: 'frightening_content', name: 'Frightening content', name_bn: 'ভীতিকর বিষয়বস্তু', description: 'Identify scenes that may be frightening to younger viewers.', active: true, sort_order: 2 },
      { id: 3, key: 'strong_language', name: 'Strong language', name_bn: 'কঠোর ভাষা', description: 'Record strong or inappropriate language.', active: true, sort_order: 3 },
      { id: 4, key: 'sexual_content', name: 'Sexual content', name_bn: 'যৌন বিষয়বস্তু', description: 'Record any sexual themes or references.', active: true, sort_order: 4 },
      { id: 5, key: 'substance_use', name: 'Substance use', name_bn: 'মাদক ব্যবহার', description: 'Record depictions of alcohol, tobacco, or drugs.', active: true, sort_order: 5 },
    ], path);
  }
  if (cleanPath === '/api/admin/content/published-search' || cleanPath === '/api/admin/content/archives/search') {
    return showcaseList(CATALOG_ITEMS.filter((item) => item.status === 'Published').map((item) => ({ id: item.id, content_id: item.id, title: item.title, title_bn: item.title_bn || '', content_type: item.type.toLowerCase(), release_date: item.release_date, status: 'published' })), path);
  }
  if (cleanPath === '/api/admin/content/archives') {
    return showcaseList([
      { id: 'archive-41', content_id: 'movie-4', title: 'Garden of Ethics', content_type: 'movie', archived_by: 'Tariq Rahman', archived_at: '2026-12-05T11:00:00Z', reason: 'Rights window rotation', status: 'archived' },
      { id: 'archive-42', content_id: 'movie-2', title: 'Pioneers of Science', content_type: 'movie', archived_by: 'Nusrat Jahan', archived_at: '2026-11-28T14:30:00Z', reason: 'Metadata refresh before relaunch', status: 'archived' },
    ], path);
  }
  if (cleanPath === '/api/admin/content/release-calendar') {
    return { data: CATALOG_ITEMS.map((item) => ({ id: item.id, title: item.title, content_type: item.type.toLowerCase(), release_date: item.release_date, release_status: 'published', access: item.access })) };
  }
  if (/^\/api\/admin\/content\/reviews\/[^/]+\/readiness$/.test(cleanPath)) {
    return { data: { ready: true, checks: [
      { key: 'review_approval', label: 'Review approval', status: 'ready' },
      { key: 'content_snapshot', label: 'Approved content snapshot', status: 'ready' },
      { key: 'revision_integrity', label: 'Proposed revision integrity', status: 'ready' },
      { key: 'artwork', label: 'Title, type, and artwork', status: 'ready' },
      { key: 'playback_source', label: 'Playback source', status: 'ready' },
      { key: 'media_processing', label: 'Media processing', status: 'ready' },
      { key: 'media_quality', label: 'Media quality review', status: 'ready' },
    ] } };
  }
  if (/^\/api\/admin\/content\/reviews\/[^/]+\/suitability$/.test(cleanPath)) {
    return { data: { id: 301, title: 'The Golden Age of Al-Andalus', revision_number: 2, assessment: SHOWCASE_REVIEW_QUEUE[0], criteria: [
      { criterion_id: 1, key: 'violence', observed_level: 'none', evidence: '' },
      { criterion_id: 2, key: 'frightening_content', observed_level: 'none', evidence: '' },
      { criterion_id: 3, key: 'strong_language', observed_level: 'none', evidence: '' },
      { criterion_id: 4, key: 'sexual_content', observed_level: 'none', evidence: '' },
      { criterion_id: 5, key: 'substance_use', observed_level: 'none', evidence: '' },
    ] } };
  }
  if (cleanPath === '/api/admin/content-rights/contracts' || cleanPath.includes('/content-rights/contracts')) {
    return showcaseList([{ id: 1, contract_reference: 'LIC-TIHD-2026-01', title: 'Al-Andalus Historical Collection', licensor_name: 'Crescent Studios BD', territory: 'BD, MY, SG', rights_start_date: '2026-01-01', rights_end_date: '2027-01-31', status: 'active', document_attached: true }], path);
  }
  if (cleanPath === '/api/admin/content-acquisitions/licensors') {
    return showcaseList([{ id: 11, name: 'Crescent Studios BD', country: 'Bangladesh', contact_name: 'Amina Chowdhury', email: 'rights@crescent.example', status: 'active' }, { id: 12, name: 'Al-Noor Media House', country: 'Bangladesh', contact_name: 'Omar Farooq', email: 'content@alnoor.example', status: 'active' }], path);
  }
  if (cleanPath === '/api/admin/content-acquisitions/opportunities') {
    return showcaseList([{ id: 'opp-1', title: 'Stories of the Prophets', licensor_name: 'Crescent Studios BD', content_type: 'documentary_series', territory: 'Bangladesh', proposed_minimum_guarantee_minor: 12000000, currency: 'BDT', status: 'negotiation' }, { id: 'opp-2', title: 'Journeys of Muslim Scholars', licensor_name: 'Al-Noor Media House', content_type: 'documentary', territory: 'Bangladesh', proposed_minimum_guarantee_minor: 6500000, currency: 'BDT', status: 'submitted' }], path);
  }
  if (/^\/api\/admin\/content-acquisitions\/opportunities\/[^/]+\/negotiations$/.test(cleanPath)) return { data: [{ id: 'neg-1', opportunity_id: cleanPath.split('/')[5], negotiation_type: 'minimum_guarantee', amount_minor: 11000000, currency: 'BDT', notes: 'Licensor offered a lower minimum guarantee for a Bangladesh-first window.', created_by: 'Tariq Rahman', created_at: '2026-12-14T09:00:00Z' }] };
  if (/^\/api\/admin\/content\/[^/]+\/[^/]+\/license-window$/.test(cleanPath)) return { data: { territory: 'BD', starts_at: '2026-01-01', ends_at: '2027-01-31', status: 'active', contract_reference: 'LIC-TIHD-2026-01', restrictions: [] } };

  // Media library: each tab gets a response with the shape its screen consumes.
  if (cleanPath === '/api/admin/media/overview') {
    return { data: { total_assets: 112, ready: 104, uploaded: 3, queued: 2, processing: 2, failed: 1, awaiting_qc: 4, archived: 5, active_jobs: 2, failed_jobs: 1, storage_bytes: 521334128640, recent_failures: [{ id: 'job-99', asset_name: 'Quran Stories — source upload', error_code: 'transcode_timeout', created_at: '2026-12-13T12:40:00Z' }], recent_uploads: SHOWCASE_MEDIA_ASSETS.slice(0, 2) } };
  }
  if (cleanPath === '/api/admin/media/assets' || cleanPath === '/api/admin/media/assets/search') {
    return showcaseList(SHOWCASE_MEDIA_ASSETS, path, { filters: { statuses: ['uploaded', 'processing', 'ready', 'failed', 'archived'], providers: ['Local', 'Bunny Stream'] } });
  }
  if (/^\/api\/admin\/media\/assets\/[^/]+$/.test(cleanPath)) {
    const id = cleanPath.split('/').at(-1);
    const asset = showcaseItem(SHOWCASE_MEDIA_ASSETS, id);
    return { data: { ...asset, uploaded_by: { id: 1, name: 'Tariq Rahman', email: 'admin@tihd.tv' }, renditions: [{ id: 'rend-201-1080', format: 'HLS', profile: '1080p', resolution: '1920x1080', bitrate_kbps: 4500, status: 'ready', playlist_url: '/showcase/media/andalus/master.m3u8' }, { id: 'rend-201-720', format: 'HLS', profile: '720p', resolution: '1280x720', bitrate_kbps: 2400, status: 'ready', playlist_url: '/showcase/media/andalus/master.m3u8' }], tracks: [{ id: 'track-1', language: 'en', type: 'subtitles', label: 'English', status: 'ready' }, { id: 'track-2', language: 'bn', type: 'subtitles', label: 'বাংলা', status: 'ready' }] } };
  }
  if (/^\/api\/admin\/media\/assets\/[^/]+\/preview$/.test(cleanPath)) {
    return { data: { asset_id: cleanPath.split('/')[5], playable: true, stream_type: 'hls', preview_url: '/showcase/media/andalus/master.m3u8', expires_at: '2027-01-01T00:00:00Z', poster_url: '/showcase/poster-7.svg' } };
  }
  if (/^\/api\/admin\/media\/assets\/[^/]+\/(versions|renditions|history|quality)$/.test(cleanPath)) {
    const section = cleanPath.split('/').at(-1);
    const data = section === 'versions'
      ? [{ id: 'ver-201-2', version: 2, status: 'active', created_at: '2026-12-12T08:00:00Z', note: 'Approved 1080p transcode' }, { id: 'ver-201-1', version: 1, status: 'superseded', created_at: '2026-12-10T12:00:00Z', note: 'Initial transcode' }]
      : section === 'renditions'
        ? [{ id: 'rend-201-1080', format: 'HLS', profile: '1080p', resolution: '1920x1080', bitrate_kbps: 4500, status: 'ready' }, { id: 'rend-201-720', format: 'HLS', profile: '720p', resolution: '1280x720', bitrate_kbps: 2400, status: 'ready' }, { id: 'rend-201-480', format: 'HLS', profile: '480p', resolution: '854x480', bitrate_kbps: 1200, status: 'ready' }]
          : section === 'quality'
            ? { status: 'approved', reviewed_by: 'Nusrat Jahan', reviewed_at: '2026-12-12T09:15:00Z', checks: [{ name: 'Resolution', value: '1920x1080', status: 'pass' }, { name: 'Video bitrate', value: '4.5 Mbps', status: 'pass' }, { name: 'Audio', value: 'AAC stereo', status: 'pass' }, { name: 'Black frames', value: 'None detected', status: 'pass' }] }
            : [{ id: 'event-1', action: 'transcode.completed', actor: 'Media worker', created_at: '2026-12-10T12:00:00Z' }, { id: 'event-2', action: 'quality.approved', actor: 'Nusrat Jahan', created_at: '2026-12-12T09:15:00Z' }];
    return { data };
  }
  if (cleanPath === '/api/admin/media/processing-jobs') {
    return showcaseList([{ id: 'job-101', asset_id: 201, asset_name: SHOWCASE_MEDIA_ASSETS[0].display_name, job_type: 'transcode', status: 'completed', stage: 'package', progress: 100, priority: 100, attempts: 1, max_attempts: 3, worker: 'media-worker-1', created_at: '2026-12-10T10:20:00Z' }, { id: 'job-103', asset_id: 203, asset_name: SHOWCASE_MEDIA_ASSETS[2].display_name, job_type: 'transcode', status: 'failed', stage: 'probe', progress: 0, priority: 100, attempts: 3, max_attempts: 3, worker: 'media-worker-2', failure_code: 'probe_failed', failure_message: 'Could not read the uploaded media header.', created_at: '2026-12-13T12:30:00Z' }], path);
  }
  if (cleanPath === '/api/admin/media/storage') return { data: { total_bytes: 521334128640, used_bytes: 418759311360, available_bytes: 102574817280, provider: 'Local', locations: [{ name: 'Original source', bytes: 284668231680 }, { name: 'HLS renditions', bytes: 134091079680 }] } };
  if (cleanPath === '/api/admin/media/archived') return showcaseList([SHOWCASE_MEDIA_ASSETS[2], { id: 199, display_name: 'Legacy Ramadan trailer', status: 'archived', original_name: 'ramadan-trailer-2025.mp4', archived_at: '2026-11-30T12:00:00Z' }], path);
  if (cleanPath === '/api/admin/media/content-options') return showcaseList(CATALOG_ITEMS.map((item) => ({ id: item.id, title: item.title, content_type: item.type.toLowerCase() })), path);
  if (cleanPath === '/api/admin/media/saved-searches') return showcaseList([{ id: 1, name: 'Failed transcodes', filters: { status: 'failed' }, is_shared: true, created_by: 'Tariq Rahman' }, { id: 2, name: 'Awaiting QC', filters: { quality_status: 'awaiting_review' }, is_shared: false, created_by: 'Nusrat Jahan' }], path);
  if (cleanPath === '/api/admin/media/upload-batches') return showcaseList([{ id: 'batch-31', status: 'completed', item_count: 2, completed_count: 2, failed_count: 0, created_at: '2026-12-10T10:00:00Z' }, { id: 'batch-32', status: 'completed_with_errors', item_count: 1, completed_count: 0, failed_count: 1, created_at: '2026-12-13T12:15:00Z' }], path);
  if (cleanPath === '/api/admin/media/provider-status') return { data: [{ provider: 'Local', status: 'healthy', checked_at: '2026-12-16T05:00:00Z' }, { provider: 'Bunny Stream', status: 'configured', checked_at: '2026-12-16T05:00:00Z' }] };
  if (cleanPath === '/api/admin/media/artwork') return showcaseList(CATALOG_ITEMS.map((item, index) => ({ id: `art-${index + 1}`, content_id: item.id, title: item.title, type: 'poster', url: `/showcase/poster-${(index % 6) + 7}.svg`, status: 'ready' })), path);
  if (cleanPath === '/api/admin/media/replacement-requests') return showcaseList([{ id: 'replace-1', asset_id: 201, current_asset: 'andalus-master-1080p.mp4', proposed_asset: 'andalus-master-v2.mp4', reason: 'Corrected Bangla subtitle timing', status: 'pending', submitted_by: 'Nusrat Jahan', created_at: '2026-12-15T12:00:00Z' }], path);
  if (cleanPath === '/api/admin/media/analytics') return { data: { totals: { assets: 112, ready: 104, failed: 1, storage_bytes: 521334128640 }, daily_uploads: DAYS.slice(-7).map((date, i) => ({ date, uploads: 3 + i % 4, processed: 2 + i % 4 })), processing_success_rate: 98.7 } };
  if (cleanPath === '/api/admin/media/orphans') return showcaseList([{ id: 'orphan-1', path: 'tmp/legacy-preview-120.mp4', size_bytes: 182452224, detected_at: '2026-12-11T04:00:00Z' }], path);

  // Common dashboards and operational lists.
  if (cleanPath === '/api/admin/operations/overview' || cleanPath === '/api/admin/operations/health') return { data: { api: 'healthy', database: 'healthy', queue: 'healthy', media_worker: 'healthy', streaming: 'healthy', incidents_open: 1, jobs_failed_24h: 1, checked_at: '2026-12-16T05:45:00Z' } };
  if (cleanPath === '/api/admin/operations/jobs' || cleanPath === '/api/admin/operations/logs' || cleanPath === '/api/admin/operations/playback') return showcaseList([{ id: 'op-701', type: 'transcode', service: 'media-worker', message: 'HLS package generated successfully', status: 'completed', created_at: '2026-12-16T04:40:00Z' }, { id: 'op-702', type: 'playback', service: 'playback-api', message: 'Preview manifest served', status: 'healthy', created_at: '2026-12-16T04:35:00Z' }], path);
  if (cleanPath === '/api/admin/operations/incidents') return showcaseList([{ id: 'inc-19', title: 'Elevated startup latency in SEA region', severity: 'low', status: 'monitoring', owner: 'Tariq Rahman', created_at: '2026-12-15T18:20:00Z' }], path);
  if (cleanPath === '/api/admin/live-tv/operations/categories') return { data: [{ id: 1, name: 'Sacred Broadcasts', channels_count: 2 }, { id: 2, name: 'Quran & Learning', channels_count: 1 }] };
  if (cleanPath === '/api/admin/live-tv/operations/channels') return showcaseList(LIVE_CHANNELS.map((channel) => ({ ...channel, stream_url: 'https://demo.example/live/channel/index.m3u8', last_probe_at: '2026-12-16T05:00:00Z' })), path);
  if (cleanPath === '/api/admin/live-tv/operations/schedules') return showcaseList([{ id: 'sched-1', channel_id: 'live-1', channel_name: 'Makkah Live', title: 'Live Haram Broadcast', starts_at: '2026-12-16T18:00:00Z', ends_at: '2026-12-16T19:00:00Z', status: 'scheduled' }, { id: 'sched-2', channel_id: 'live-3', channel_name: 'Quran Recitation TV', title: 'Evening Recitation', starts_at: '2026-12-16T19:00:00Z', ends_at: '2026-12-16T20:00:00Z', status: 'scheduled' }], path);

  // Partners, subscribers, support, CMS, and finance have distinct fixtures.
  if (cleanPath === '/api/admin/partners') return showcaseList([{ id: 1, name: 'Crescent Studios BD', type: 'Content Licensor', status: 'active', revenue_share_pct: 25, contact_email: 'rights@crescent.example' }, { id: 2, name: 'Al-Noor Media House', type: 'Production Partner', status: 'active', revenue_share_pct: 20, contact_email: 'content@alnoor.example' }], path);
  if (cleanPath === '/api/admin/customers') return showcaseList(CUSTOMERS.map((customer) => ({ ...customer, country: 'Bangladesh', email_verified: true, lifetime_value_minor: 124500, currency: 'BDT' })), path, { overview: { total_customers: 4920, active_customers: 4810, vip_subscribers: 1480, new_this_month: 326 } });
  if (/^\/api\/admin\/customers\/[^/]+$/.test(cleanPath)) {
    const customerId = cleanPath.split('/').at(-1);
    const customer = showcaseItem(CUSTOMERS, customerId) || CUSTOMERS[0];
    return { data: { ...customer, country: 'Bangladesh', email_verified: true, mobile_verified: true, created_at: customer.joined_at, lifetime_value_minor: 124500, currency: 'BDT', devices_count: 2, playback_sessions_count: 18, payments_count: 7, notes_count: 1 } };
  }
  if (/^\/api\/admin\/customers\/[^/]+\/notes$/.test(cleanPath)) return { data: [{ id: 'note-1', body: 'Prefers Bangla subtitles when available.', created_by: 'Nusrat Jahan', created_at: '2026-12-12T09:00:00Z' }] };
  if (cleanPath === '/api/admin/marketing/dashboard' || cleanPath === '/api/admin/marketing/overview') return { data: { active_campaigns: 3, scheduled_campaigns: 2, total_reach: 284000, click_through_rate_pct: 4.8, conversion_rate_pct: 2.1, campaigns: [{ id: 'mkt-1', name: 'Ramadan Family Viewing', channel: 'push', status: 'active', reach: 142000 }, { id: 'mkt-2', name: 'Bangla Documentary Week', channel: 'email', status: 'scheduled', reach: 86000 }] } };
  if (cleanPath === '/api/admin/marketing/campaigns') return showcaseList([{ id: 'mkt-1', name: 'Ramadan Family Viewing', campaign_type: 'retention', channel: 'push', audience: 'Active subscribers', status: 'active', starts_at: '2026-12-01T00:00:00Z', ends_at: '2027-01-01T00:00:00Z', reach: 142000 }, { id: 'mkt-2', name: 'Bangla Documentary Week', campaign_type: 'acquisition', channel: 'email', audience: 'Bangla content viewers', status: 'scheduled', starts_at: '2026-12-20T00:00:00Z', ends_at: '2026-12-27T00:00:00Z', reach: 86000 }], path);
  if (cleanPath === '/api/admin/marketing/segments') return { data: [{ id: 1, name: 'Active VIP subscribers', members: 1480, rule_summary: 'Active paid plan' }, { id: 2, name: 'Bangla documentary viewers', members: 12400, rule_summary: 'Watched Bangla documentaries in the last 30 days' }] };
  if (cleanPath === '/api/admin/marketing/banners') return showcaseList([{ id: 1, title: 'Ramadan Family Collection', placement: 'homepage_hero', status: 'published', starts_at: '2026-12-01', ends_at: '2027-01-01', image_url: '/showcase/poster-9.svg' }, { id: 2, title: 'New Bangla Documentaries', placement: 'home_featured', status: 'scheduled', starts_at: '2026-12-20', ends_at: '2027-01-10', image_url: '/showcase/poster-10.svg' }], path);
  if (cleanPath === '/api/admin/marketing/banners/content-types') return { data: { content_types: ['movie', 'series', 'documentary', 'live_channel'] } };
  if (cleanPath === '/api/admin/marketing/homepage') return { data: { revision: 12, status: 'published', sections: [{ id: 'hero', title: 'Featured for your family', type: 'hero', content_ids: ['movie-1', 'series-1'] }, { id: 'new-releases', title: 'New releases', type: 'carousel', content_ids: ['movie-5', 'movie-2'] }, { id: 'quran-learning', title: 'Quran & learning', type: 'carousel', content_ids: ['movie-3'] }] } };
  if (cleanPath === '/api/admin/marketing/homepage/catalog') return showcaseList(CATALOG_ITEMS.map((item) => ({ id: item.id, title: item.title, content_type: item.type.toLowerCase(), poster_url: `/showcase/poster-${Number(item.id.split('-').at(-1)) + 6}.svg`, status: 'published' })), path);
  if (cleanPath === '/api/admin/marketing/homepage/revisions') return showcaseList([{ id: 12, revision: 12, status: 'published', updated_by: 'Tariq Rahman', created_at: '2026-12-15T16:00:00Z' }, { id: 11, revision: 11, status: 'superseded', updated_by: 'Nusrat Jahan', created_at: '2026-12-10T10:00:00Z' }], path);
  if (cleanPath === '/api/admin/marketing/experiments') return showcaseList([{ id: 'exp-1', name: 'Hero artwork test', hypothesis: 'Editorial photography improves title opens', variants: 2, status: 'running', start_date: '2026-12-10', confidence_pct: 82 }, { id: 'exp-2', name: 'Subscribe button copy', hypothesis: 'Bangla copy improves plan conversion', variants: 2, status: 'draft', start_date: null, confidence_pct: null }], path);
  if (cleanPath === '/api/admin/advertising/campaigns') return showcaseList([{ id: 1, name: 'Ramadan Family Banking', advertiser: 'Islami Bank PLC', placement: 'pre_roll', status: 'active', starts_at: '2026-12-01', ends_at: '2027-01-01', budget_minor: 3500000, currency: 'BDT' }, { id: 2, name: 'Halal Lifestyle Expo', advertiser: 'Dhaka Trade Center', placement: 'home_banner', status: 'pending_review', starts_at: '2026-12-18', ends_at: '2026-12-25', budget_minor: 2000000, currency: 'BDT' }], path);
  if (cleanPath === '/api/admin/advertising/campaigns/revisions') return showcaseList([{ id: 'ad-rev-1', campaign_id: 2, campaign_name: 'Halal Lifestyle Expo', revision_number: 1, status: 'pending_review', submitted_by: 'Tariq Rahman', submitted_at: '2026-12-15T14:00:00Z' }], path);
  if (cleanPath === '/api/admin/advertising/campaigns/targets') return { data: { placements: ['pre_roll', 'mid_roll', 'home_banner', 'sponsored_collection'], formats: ['video', 'image', 'native'], audiences: ['all_adults', 'subscribers', 'free_tier'] } };
  if (cleanPath === '/api/admin/advertising/ops/overview') return { data: { agencies: 2, advertisers: 3, active_campaigns: 2, pending_approvals: 1, outstanding_invoices_minor: 800000, currency: 'BDT' } };
  if (cleanPath === '/api/admin/advertising/ops/display-campaigns/1/metrics') return { data: { impressions: 142000, completed_views: 118400, clicks: 8200, completion_rate_pct: 83.4, spend_minor: 2800000, currency: 'BDT', daily: DAYS.slice(-7).map((date, i) => ({ date, impressions: 16000 + i * 900, clicks: 850 + i * 40 })) } };
  if (cleanPath === '/api/admin/advertising/ops/agencies' || cleanPath === '/api/admin/advertising/ops/advertisers') return showcaseList([{ id: 1, name: 'Crescent Media Network', contact_name: 'Amina Chowdhury', email: 'agency@crescent.example', status: 'active' }, { id: 2, name: 'Islami Bank PLC', contact_name: 'Sajid Karim', email: 'brand@islami.example', status: 'active' }], path);
  if (cleanPath === '/api/admin/advertising/ops/display-campaigns') return showcaseList([{ id: 1, name: 'Ramadan Family Banking', advertiser: 'Islami Bank PLC', status: 'active', impressions: 142000, spend_minor: 2800000, currency: 'BDT' }], path);
  if (cleanPath === '/api/admin/advertising/ops/invoices') return showcaseList([{ id: 'inv-ad-1', advertiser: 'Islami Bank PLC', campaign: 'Ramadan Family Banking', amount_minor: 2800000, currency: 'BDT', due_date: '2026-12-30', status: 'issued' }], path);
  if (cleanPath === '/api/admin/subscriptions/overview' || cleanPath === '/api/admin/subscriptions/performance') return { data: { active_subscriptions: 1480, trial_subscriptions: 118, cancelled_subscriptions: 86, mrr_minor: 48246000, currency: 'BDT', renewal_rate_pct: 85.7, churn_rate_pct: 4.2, daily_starts: DAYS.slice(-7).map((date, i) => ({ date, paid: 14 + i * 2, trial: 5 + i })) } };
  if (cleanPath === '/api/admin/subscriptions/pricing-options') return { data: { currencies: ['BDT', 'USD'], billing_periods: ['month', 'year'], plans: PLANS } };
  if (cleanPath === '/api/admin/subscriptions/subscribers') return showcaseList(CUSTOMERS.map((customer, index) => ({ ...customer, subscription_id: `sub-${index + 1}`, plan_name: customer.plan, renewal_at: '2027-01-13', entitlement_status: 'active' })), path);
  if (/^\/api\/admin\/subscriptions\/subscribers\/[^/]+$/.test(cleanPath)) return { data: { ...CUSTOMERS[0], subscription_id: 'sub-1', plan_name: PLANS[2].name, status: 'active', started_at: '2026-12-13', renewal_at: '2027-01-13', payment_method: 'SSLCOMMERZ', entitlements: ['hd_streaming', 'all_catalog', 'two_devices'] } };
  if (cleanPath === '/api/admin/subscriptions/trial-policies') return showcaseList([{ id: 1, name: 'New member 7-day trial', duration_days: 7, eligible_plans: ['Standard Monthly VIP'], status: 'active', starts_at: '2026-01-01', ends_at: null }], path);
  if (cleanPath === '/api/admin/subscriptions/entitlement-simulation') return { data: { entitled: true, plan: 'Standard Monthly VIP', access: 'subscription', content_id: 'movie-1', reason: 'active_subscription', expires_at: '2027-01-13T00:00:00Z' } };
  if (cleanPath === '/api/admin/ppv/operations') return showcaseList([{ id: 'ppv-1', content_id: 'movie-5', title: 'Light of Cordoba', price_minor: 14900, currency: 'BDT', rental_hours: 48, purchases: 312, status: 'active' }, { id: 'ppv-2', content_id: 'movie-3', title: 'The Silk Road Caravan', price_minor: 9900, currency: 'BDT', rental_hours: 72, purchases: 218, status: 'active' }], path);
  if (cleanPath === '/api/admin/ppv/revenue-report') return { data: { currency: 'BDT', gross_minor: 7461000, refunds_minor: 124000, net_minor: 7337000, offers: [{ title: 'Light of Cordoba', purchases: 312, revenue_minor: 4648800 }, { title: 'The Silk Road Caravan', purchases: 218, revenue_minor: 2158200 }] } };
  if (cleanPath === '/api/admin/support/overview') return { data: { open_tickets: 3, overdue_tickets: 1, median_first_response_minutes: 18, satisfaction_pct: 96.2 } };
  if (cleanPath === '/api/admin/support/customers') return showcaseList(CUSTOMERS.map((customer) => ({ ...customer, open_tickets: 1, active_devices: 2, active_playback_sessions: 1 })), path);
  if (/^\/api\/admin\/support\/customers\/[^/]+$/.test(cleanPath)) return { data: { ...CUSTOMERS[0], account_status: 'active', current_plan: PLANS[2], active_devices: 2, open_tickets: 1, last_seen_at: '2026-12-16T05:15:00Z' } };
  if (/^\/api\/admin\/support\/customers\/[^/]+\/(payments|devices|playback)$/.test(cleanPath)) {
    const section = cleanPath.split('/').at(-1);
    const records = section === 'payments'
      ? [{ id: 'pay-9921', amount_minor: 39900, currency: 'BDT', gateway: 'SSLCOMMERZ', status: 'paid', paid_at: '2026-12-13T09:30:00Z' }]
      : section === 'devices'
        ? [{ id: 'dev-1', device_name: 'Chrome on Linux', device_type: 'web', last_seen_at: '2026-12-16T05:15:00Z', status: 'active' }, { id: 'dev-2', device_name: 'Android TV', device_type: 'tv', last_seen_at: '2026-12-15T18:30:00Z', status: 'active' }]
        : [{ id: 'play-1', content_title: 'The Golden Age of Al-Andalus', device_name: 'Chrome on Linux', started_at: '2026-12-16T05:10:00Z', last_heartbeat_at: '2026-12-16T05:15:00Z', status: 'playing' }];
    return { data: records };
  }
  if (/^\/api\/admin\/support\/customers\/[^/]+\/(devices\/[^/]+\/revoke|playback-sessions\/[^/]+\/revoke)$/.test(cleanPath)) return { data: { revoked: true } };
  if (cleanPath === '/api/admin/support/tickets') return showcaseList(SHOWCASE_TICKETS, path);
  if (cleanPath === '/api/admin/support/assignees') return { data: [{ id: 1, name: 'Tariq Rahman', role: 'Administrator' }, { id: 2, name: 'Nusrat Jahan', role: 'Support Agent' }] };
  if (cleanPath === '/api/admin/support/response-templates') return { data: [{ id: 1, name: 'Payment investigation', body: 'We are checking your payment with the payment provider.', status: 'active' }, { id: 2, name: 'Playback troubleshooting', body: 'Please update the app and try the video again.', status: 'active' }] };
  if (cleanPath === '/api/admin/support/sla-policies') return { data: [{ category: 'billing', priority: 'high', first_response_minutes: 30, resolution_minutes: 240 }, { category: 'playback', priority: 'normal', first_response_minutes: 60, resolution_minutes: 480 }] };
  if (cleanPath === '/api/admin/cms/blogs/revisions' || cleanPath === '/api/admin/cms/faqs/revisions' || cleanPath === '/api/admin/cms/pages/revisions') return showcaseList([{ id: 'cms-rev-1', title: 'Ramadan viewing guide', entity_type: cleanPath.split('/')[4], revision_number: 2, status: 'pending_review', submitted_by: 'Nusrat Jahan', submitted_at: '2026-12-15T12:00:00Z' }, { id: 'cms-rev-2', title: 'Family profiles and content controls', entity_type: cleanPath.split('/')[4], revision_number: 1, status: 'draft', submitted_by: 'Tariq Rahman', submitted_at: '2026-12-14T08:00:00Z' }], path);
  if (cleanPath === '/api/admin/finance/dashboard' || cleanPath === '/api/admin/finance/overview') return { data: { gross_collected_minor: 65550000, refunds_minor: 980000, net_collected_minor: 64570000, settled_net_minor: 52180000, pending_refunds: 1, active_subscriptions: 1480, currency: 'BDT', daily_collections: DAYS.slice(-7).map((date, i) => ({ date, amount_minor: 3200000 + i * 145000 })) } };
  if (cleanPath === '/api/admin/finance/payments') return showcaseList([
    { id: 'pay-9921', source: 'verified_payment', source_id: 9921, provider_reference: 'SSL-2026-9921', user_id: 101, user_name: 'Tariq Rahman', user_email: 'tariq.rahman@tihd.tv', purchase_type: 'subscription', payment_method: 'bkash', gateway: 'sslcommerz', amount: 399, currency: 'BDT', status: 'paid', created_at: '2026-12-16T04:25:00Z' },
    { id: 'pay-9920', source: 'verified_payment', source_id: 9920, provider_reference: 'SSL-2026-9920', user_id: 102, user_name: 'Fatima Begum', user_email: 'fatima.begum@tihd.tv', purchase_type: 'ppv', payment_method: 'nagad', gateway: 'sslcommerz', amount: 149, currency: 'BDT', status: 'paid', created_at: '2026-12-15T20:10:00Z' },
  ], path);
  if (cleanPath === '/api/admin/finance/refunds') return showcaseList([
    { id: 'refund-81', payment_id: 'pay-9918', payment: { gateway: 'sslcommerz', provider_reference: 'SSL-2026-9918' }, requester: { full_name: 'Mahmudul Hasan', email: 'mahmudul@tihd.tv' }, amount_minor: 14900, currency: 'BDT', reason: 'Duplicate PPV purchase', status: 'pending', requested_at: '2026-12-15T13:40:00Z' },
  ], path);
  if (cleanPath === '/api/admin/finance/disputes') return showcaseList([
    { id: 'dispute-11', gateway: 'sslcommerz', provider_dispute_id: 'DSP-2026-11', provider_reference: 'SSL-2026-9841', amount_minor: 39900, currency: 'BDT', reason: 'Customer does not recognize transaction', status: 'evidence_due', evidence_due_at: '2026-12-20T18:00:00Z' },
  ], path);
  if (cleanPath === '/api/admin/finance/failed-events') return { data: [{ id: 'evt-77', event_type: 'payment.captured', gateway_reference: 'SSLC-2026-88211', attempts: 2, status: 'retry_pending', created_at: '2026-12-15T10:00:00Z' }] };
  if (cleanPath === '/api/admin/finance/reconciliation') return { data: { last_run_at: '2026-12-16T02:00:00Z', status: 'completed', matched: 1284, unmatched: 2, difference_minor: 15000, batches: [{ id: 'rec-31', gateway: 'SSLCOMMERZ', period: '2026-12-15', matched: 1284, unmatched: 2, status: 'completed' }] } };
  if (cleanPath === '/api/admin/finance/reconciliation/history') return { data: [{ id: 'rec-31', gateway: 'SSLCOMMERZ', period: '2026-12-15', matched: 1284, unmatched: 2, difference_minor: 15000, status: 'completed', completed_at: '2026-12-16T02:00:00Z' }, { id: 'rec-30', gateway: 'SSLCOMMERZ', period: '2026-12-14', matched: 1198, unmatched: 0, difference_minor: 0, status: 'completed', completed_at: '2026-12-15T02:00:00Z' }] };
  if (cleanPath === '/api/admin/finance/reports' || cleanPath === '/api/admin/finance/accounting/reconciliation-report') return { data: { period: '2026-12', currency: 'BDT', revenue_minor: 65550000, expense_minor: 14200000, net_minor: 51350000, breakdown: [{ account: 'Subscription revenue', amount_minor: 52400000 }, { account: 'Pay-per-view', amount_minor: 8350000 }, { account: 'Advertising', amount_minor: 4800000 }] } };
  if (cleanPath === '/api/admin/finance/accounting/overview') return { data: { open_period: '2026-12', periods: [{ period: '2026-12', status: 'open' }, { period: '2026-11', status: 'closed' }], assets_minor: 89500000, liabilities_minor: 24100000, equity_minor: 65400000, unposted_entries: 2 } };
  if (cleanPath === '/api/admin/finance/accounting/gl') return showcaseList([{ id: 'GL-2026-1201', entry_date: '2026-12-16', account_code: '4000', account: 'Subscription Revenue', debit_minor: 0, credit_minor: 3990000, currency: 'BDT', status: 'posted' }, { id: 'GL-2026-1202', entry_date: '2026-12-15', account_code: '5100', account: 'Payment Gateway Fees', debit_minor: 184000, credit_minor: 0, currency: 'BDT', status: 'posted' }], path);
  if (cleanPath === '/api/admin/finance/accounting/documents') return showcaseList([{ id: 'doc-1', reference: 'INV-CDN-2026-12', document_type: 'vendor_invoice', vendor: 'Cloud CDN Services', amount_minor: 8400000, currency: 'BDT', status: 'pending_review', due_date: '2026-12-30' }], path);
  if (cleanPath === '/api/admin/finance/accounting/adjustments') return showcaseList([{ id: 'adj-fin-1', adjustment_type: 'gateway_fee_correction', reference: 'SSLC-DEC-15', amount_minor: 15000, currency: 'BDT', status: 'pending_review', reason: 'Settlement fee reconciliation' }], path);
  if (cleanPath === '/api/admin/finance/accounting/policies') return { data: [{ id: 1, key: 'refund_approval_limit', value_minor: 500000, currency: 'BDT', status: 'active' }, { id: 2, key: 'expense_dual_approval', value_minor: 1000000, currency: 'BDT', status: 'active' }] };
  if (cleanPath === '/api/admin/finance/expenses/summary') return { data: { pending: 1, approved_this_month_minor: 14200000, paid_this_month_minor: 9800000, currency: 'BDT' } };
  if (cleanPath === '/api/admin/finance/expenses') return showcaseList([{ id: 'exp-1', category: 'cloud_infrastructure', description: 'CDN & Video Transcoding Compute (Dec)', amount_minor: 8400000, currency: 'BDT', status: 'approved', submitter_name: 'Tariq Rahman', evidence_reference: 'INV-CDN-2026-12' }, { id: 'exp-2', category: 'content_localization', description: 'Bangla dubbing and subtitles', amount_minor: 5800000, currency: 'BDT', status: 'pending_review', submitter_name: 'Nusrat Jahan', evidence_reference: 'INV-SUB-2026-12' }], path);
  if (cleanPath === '/api/admin/finance/royalties/rules') return showcaseList([{ id: 1, partner_name: 'Crescent Studios BD', content_type: 'movie', revenue_share_pct: 25, minimum_guarantee_minor: 5000000, currency: 'BDT', status: 'active' }], path);
  if (cleanPath === '/api/admin/finance/royalties/statements') return showcaseList([{ id: 'stmt-2026-12-1', partner_name: 'Crescent Studios BD', period: '2026-12', eligible_revenue_minor: 18500000, royalty_minor: 4625000, currency: 'BDT', status: 'pending_review' }], path);
  if (/^\/api\/admin\/finance\/royalties\/acquisitions\/[^/]+\/commercials$/.test(cleanPath)) return { data: { opportunity_id: cleanPath.split('/')[5], minimum_guarantee_minor: 11000000, currency: 'BDT', revenue_share_pct: 25, territory: 'BD', term_months: 24, obligations: [{ id: 'obl-1', description: 'Deliver final Bangla subtitles', status: 'pending', due_date: '2026-12-28' }] } };
  if (/^\/api\/admin\/finance\/royalties\/partners\/[^/]+\/commissions$/.test(cleanPath)) return { data: [{ id: 'com-1', partner_id: cleanPath.split('/')[5], period: '2026-12', basis_minor: 18500000, rate_pct: 25, amount_minor: 4625000, currency: 'BDT', status: 'pending_approval' }] };
  if (/^\/api\/admin\/finance\/royalties\/partners\/[^/]+\/financial-summary$/.test(cleanPath)) return { data: { partner_name: 'Crescent Studios BD', currency: 'BDT', eligible_revenue_minor: 18500000, payable_minor: 4625000, paid_minor: 12400000, open_disputes: 1 } };
  if (cleanPath === '/api/admin/finance/royalties/disputes') return showcaseList([{ id: 'dsp-1', partner_name: 'Crescent Studios BD', period: '2026-11', amount_minor: 320000, currency: 'BDT', status: 'under_review', reason: 'Minimum guarantee reconciliation' }], path);

  // Access administration, privacy and configuration.
  if (cleanPath === '/api/admin/audit-logs') return showcaseList([{ id: 'aud-1', actor: 'Tariq Rahman', action: 'settings.general.updated', target: 'NOOR Islamic Cinema', ip_address: '103.145.12.10', created_at: '2026-12-16T04:40:00Z' }, { id: 'aud-2', actor: 'Nusrat Jahan', action: 'content.review.approved', target: 'The Golden Age of Al-Andalus', ip_address: '103.145.12.11', created_at: '2026-12-15T11:20:00Z' }], path);
  if (cleanPath === '/api/admin/departments/staff-options') return { data: [{ id: 1, name: 'Tariq Rahman', email: 'admin@tihd.tv' }, { id: 2, name: 'Nusrat Jahan', email: 'editor@tihd.tv' }, { id: 3, name: 'Mahmudul Hasan', email: 'reviewer@tihd.tv' }] };
  if (cleanPath === '/api/admin/roles') return showcaseList([{ id: 1, name: 'Super Admin', slug: 'super_admin', permissions_count: Object.keys(PERMISSIONS).length, users_count: 1, is_system: true }, { id: 2, name: 'Content Reviewer', slug: 'content_reviewer', permissions_count: 14, users_count: 2, is_system: false }, { id: 3, name: 'Finance Controller', slug: 'finance_controller', permissions_count: 18, users_count: 1, is_system: false }], path);
  if (cleanPath === '/api/admin/staff') return showcaseList([{ id: 1, name: 'Tariq Rahman', email: 'admin@tihd.tv', status: 'active', roles: ['Super Admin'], department: 'Platform Administration', last_login_at: '2026-12-16T05:20:00Z' }, { id: 2, name: 'Nusrat Jahan', email: 'editor@tihd.tv', status: 'active', roles: ['Content Reviewer'], department: 'Content & Editorial', last_login_at: '2026-12-16T04:55:00Z' }, { id: 3, name: 'Mahmudul Hasan', email: 'reviewer@tihd.tv', status: 'active', roles: ['Content Reviewer'], department: 'Content & Editorial', last_login_at: '2026-12-15T16:00:00Z' }], path);
  if (cleanPath === '/api/admin/privacy/requests') return showcaseList([{ id: 'priv-1', customer_email: 'viewer@tihd.tv', request_type: 'access_export', status: 'in_progress', due_at: '2026-12-20T00:00:00Z', created_at: '2026-12-10T09:00:00Z' }, { id: 'priv-2', customer_email: 'member@tihd.tv', request_type: 'account_deletion', status: 'pending_review', due_at: '2026-12-22T00:00:00Z', created_at: '2026-12-15T09:30:00Z' }], path);
  if (cleanPath === '/api/admin/security/governance/overview') return { data: { mfa_enforced: true, active_sessions: 3, temporary_permissions: 1, pending_access_reviews: 2, open_cases: 1, delegations: 0, sessions: [{ id: 'sess-1', user_name: 'Tariq Rahman', device: 'Chrome / Linux', ip_address: '103.145.12.10', expires_at: '2026-12-16T13:45:00Z' }], access_reviews: [{ id: 'ar-1', title: 'Q4 2026 Admin Access Review', status: 'in_progress', due_at: '2026-12-31' }] } };
  if (cleanPath === '/api/admin/security/governance/access-review-subjects' || cleanPath === '/api/admin/security/governance/cases' || cleanPath === '/api/admin/security/governance/access-review-campaigns' || cleanPath === '/api/admin/security/governance/access-review-assignments') return showcaseList([{ id: 'sec-1', staff_name: 'Nusrat Jahan', role: 'Content Reviewer', department: 'Content & Editorial', status: 'active', reviewer_name: 'Tariq Rahman', due_at: '2026-12-31' }], path);
  if (cleanPath === '/api/admin/notification-templates') return showcaseList([{ id: 'tpl-1', key: 'subscription_activated', name: 'VIP Subscription Activated', channel: 'email', locale: 'en', status: 'active' }, { id: 'tpl-2', key: 'payment_receipt', name: 'SSLCOMMERZ Payment Receipt', channel: 'email', locale: 'en', status: 'active' }, { id: 'tpl-3', key: 'content_release', name: 'New release announcement', channel: 'push', locale: 'bn', status: 'active' }], path);
  if (cleanPath === '/api/admin/settings/integrations') return { data: { sslcommerz: { enabled: true, configured: true, environment: 'sandbox', masked_store_id: '****demo' }, redis: { enabled: true, status: 'connected' }, meilisearch: { enabled: true, status: 'connected' }, bunny_stream: { enabled: true, status: 'configured' }, email: { enabled: true, provider: 'SMTP', status: 'configured' } } };
  if (cleanPath === '/api/admin/enterprise/ops/overview') return { data: { transcode_profiles: [{ id: 1, name: '1080p HLS', width: 1920, height: 1080, bitrate_kbps: 4500, status: 'active' }, { id: 2, name: '720p HLS', width: 1280, height: 720, bitrate_kbps: 2400, status: 'active' }], approval_policies: [{ id: 1, scope: 'content.publish', require_dual_review: true, status: 'active' }], feature_flags: [{ key: 'new_homepage', enabled: true }, { key: 'kids_profiles', enabled: true }], translations: [{ key: 'nav_home', en: 'Home', bn: 'হোম' }, { key: 'subscribe', en: 'Subscribe', bn: 'সাবস্ক্রাইব' }] } };

  // Analytics Hub & Executive
  if (cleanPath.includes('/analytics') && cleanPath.includes('/revenue')) {
    return {
      data: {
        currency: 'BDT',
        refund_total_minor: 980000,
        settled_net_minor: 52180000,
        gateway_fees_minor: 1840000,
        paid_expenses_minor: 14200000,
        recognized_revenue_minor: 56200000,
        ad_paid_revenue_minor: 4800000,
        ad_revenue: { paid_minor: 4800000, billed_minor: 5600000 },
        previous_period: { gross_growth_pct: 14.2, net_growth_pct: 12.8 },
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
          fee_minor: 125000 + i * 4000,
        })),
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/content')) {
    return {
      data: {
        window_unique_viewers: 38400,
        daily_trend: DAYS.map((metric_date, i) => ({
          metric_date,
          qualified_views: 8400 + i * 340,
          unique_viewers: 5100 + i * 210,
          total_watch_seconds: (8400 + i * 340) * 1860,
        })),
        leaderboard: CATALOG_ITEMS.map((item) => ({
          id: item.id,
          content_id: item.id,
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
        summary: {
          active_paid_unique_users: 1480,
          active_complimentary_users: 42,
          active_trial_users: 118,
          renewal_rate_pct: 85.7,
          churn_rate_pct: 4.2,
          eligible_expiries: 196,
        },
        daily_growth: DAYS.map((metric_date, i) => ({
          metric_date,
          paid_starts: 14 + (i % 5) * 3,
          governed_starts: 2 + (i % 2),
          trial_starts: 6 + (i % 4),
          renewals: 12 + (i % 4) * 2,
          churned: i % 3 === 0 ? 2 : 1,
        })),
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/audience')) {
    return {
      data: {
        daily_active: DAYS.map((metric_date, i) => ({
          metric_date,
          dau: 3900 + i * 95,
          authenticated_dau: 2650 + i * 70,
        })),
        devices: [
          { device_class: 'Web Browser', viewers: 4120 },
          { device_class: 'Android Mobile', viewers: 3480 },
          { device_class: 'Smart TV', viewers: 1420 },
          { device_class: 'iOS', viewers: 980 },
        ],
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/streaming')) {
    return {
      data: {
        total_concurrent_viewers: 642,
        infrastructure: { open_alerts: 1, open_incidents: 0 },
        active_sessions: [
          { content_type: 'Live TV', viewers: 284 },
          { content_type: 'Movies', viewers: 218 },
          { content_type: 'Series', viewers: 140 },
        ],
        qoe_events: [
          { event_code: 'playback_started', total: 14280 },
          { event_code: 'buffer_stall', total: 94 },
          { event_code: 'bitrate_switch', total: 620 },
          { event_code: 'startup_error', total: 18 },
        ],
        media_jobs: [
          { status: 'completed', total: 148 },
          { status: 'processing', total: 3 },
          { status: 'queued', total: 2 },
        ],
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/commercial')) {
    return {
      data: {
        ad_revenue_minor: 4800000,
        impressions: 248000,
        fill_rate_pct: 91.4,
        campaigns: [
          { id: 1, name: 'Ramadan Family Banking', advertiser: 'Islami Bank PLC', spend_minor: 2800000, impressions: 142000, status: 'active' },
          { id: 2, name: 'Halal Lifestyle Expo', advertiser: 'Dhaka Trade Center', spend_minor: 2000000, impressions: 106000, status: 'active' },
        ],
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/domain-summary')) {
    const q = new URLSearchParams(path.split('?')[1] || '');
    const domain = (q.get('domain') || 'catalog').toLowerCase();
    const chartDates = DAYS.slice(-7);
    const domainMap = {
      catalog: {
        kpis: [
          { label: 'Published Movies', value: 24 },
          { label: 'Published Series', value: 8 },
          { label: 'Published Episodes', value: 72 },
          { label: 'Window Unique Viewers', value: 38400 },
        ],
        charts: [
          {
            title: 'Daily Views (30d)',
            type: 'area',
            categories: chartDates,
            series: [{ name: 'Qualified Views', data: [8400, 8920, 9350, 9810, 10240, 10880, 11420] }],
          },
          {
            title: 'Top Titles by Views',
            type: 'bar',
            horizontal: true,
            categories: CATALOG_ITEMS.slice(0, 5).map((i) => i.title),
            series: [{ name: 'Views', data: CATALOG_ITEMS.slice(0, 5).map((i) => i.views) }],
          },
        ],
      },
      subscriptions: {
        kpis: [
          { label: 'Active Paid Subscribers', value: 1480 },
          { label: 'Active Trials', value: 118 },
          { label: 'Renewal Rate', value: '85.7%' },
          { label: 'Monthly Recurring Revenue', value_minor: 48246000, currency: 'BDT' },
        ],
        charts: [
          {
            title: 'Daily Subscription Starts',
            type: 'bar',
            categories: chartDates,
            series: [{ name: 'Paid Starts', data: [14, 18, 22, 16, 25, 29, 31] }],
          },
          {
            title: 'Subscribers by Plan',
            type: 'donut',
            categories: PLANS.map((p) => p.name),
            series: PLANS.map((p) => p.active_subscribers),
          },
        ],
      },
      finance: {
        kpis: [
          { label: 'Gross Collections', value_minor: 65550000, currency: 'BDT' },
          { label: 'Net Cash Collected', value_minor: 64570000, currency: 'BDT' },
          { label: 'Settled Net', value_minor: 52180000, currency: 'BDT' },
          { label: 'Pending Refunds', value: 1 },
        ],
        charts: [
          {
            title: 'Daily Revenue (BDT)',
            type: 'area',
            currency: 'BDT',
            categories: chartDates,
            series: [{ name: 'Collections', data: [42000, 44500, 46100, 48900, 51200, 53800, 56400] }],
          },
          {
            title: 'Revenue by Channel',
            type: 'donut',
            currency: 'BDT',
            categories: ['Subscriptions', 'Pay-Per-View', 'Advertising'],
            series: [524000, 83500, 48000],
          },
        ],
      },
    };
    const chosen = domainMap[domain] || {
      kpis: [
        { label: 'Active Records', value: 32 },
        { label: 'Monthly Volume', value: 148540 },
        { label: 'Pending Reviews', value: 2 },
        { label: 'Health Score', value: '99.2%' },
      ],
      charts: [
        {
          title: `${domain.charAt(0).toUpperCase() + domain.slice(1)} Activity Trend`,
          type: 'area',
          categories: chartDates,
          series: [{ name: 'Activity', data: [410, 460, 495, 530, 580, 615, 642] }],
        },
        {
          title: 'Status Breakdown',
          type: 'donut',
          categories: ['Active', 'Pending', 'Archived'],
          series: [28, 2, 2],
        },
      ],
    };
    return { data: chosen };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/custom-dashboards')) {
    return { data: [{ id: 1, name: 'BDT Revenue & Growth', widgets: [] }] };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/metric-definitions')) {
    return {
      data: [
        { key: 'gross_collected_minor', name: 'Gross Collections', unit: 'BDT', formula: 'SUM(verified_payments.amount_minor)', source: 'payments' },
        { key: 'qualified_views', name: 'Qualified Views', unit: 'COUNT', formula: 'COUNT(DISTINCT qualified_playback_sessions)', source: 'analytics_session_rollups' },
        { key: 'active_paid_subscribers', name: 'Active Paid Subscribers', unit: 'COUNT', formula: 'COUNT(DISTINCT active_paid_user_id)', source: 'subscriptions' },
      ],
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/reports')) {
    return {
      data: [
        { id: 'rep-1', title: 'Monthly BDT Revenue & Settlement Report', period: '2026-12', format: 'CSV', status: 'ready', created_at: '2026-12-16T02:00:00Z' },
        { id: 'rep-2', title: 'Top Content Engagement Summary', period: '2026-12', format: 'CSV', status: 'ready', created_at: '2026-12-15T02:00:00Z' },
      ],
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/realtime')) {
    return {
      data: {
        concurrent_viewers: 642,
        live_tv_viewers: 284,
        vod_viewers: 358,
        events_per_minute: 1840,
      },
    };
  }

  if (cleanPath.includes('/analytics') && cleanPath.includes('/alerts')) {
    return { data: [{ id: 'alert-1', severity: 'info', title: 'CDN edge latency nominal', status: 'resolved', created_at: '2026-12-16T04:00:00Z' }] };
  }

  if (cleanPath.includes('/executive')) {
    return {
      data: {
        period: '2026-12',
        window: { from: '2026-12-01', to: '2026-12-16' },
        revenue_distinction: {
          collected_gross_minor: 65550000,
          confirmed_refunds_minor: 980000,
          net_collected_minor: 64570000,
          settled_net_minor: 52180000,
          recognized_revenue_minor: 56200000,
        },
        unit_economics: {
          cac_estimate_minor: 14500,
          clv_estimate_minor: 289000,
          clv_estimate_status: 'historical_average_estimate',
          new_paid_subscribers: 194,
        },
        revenue_forecast: {
          status: 'trailing_average_estimate',
          next_period_estimate_minor: 68500000,
        },
        customer_metrics: {
          active_paid_subscribers: 1480,
          trial_subscribers: 118,
          expired_paid_subscribers: 210,
        },
        advertising_revenue: {
          issued_minor: 5600000,
          paid_minor: 4800000,
          verified_impressions: 248000,
          verified_clicks: 14200,
          verified_completions: 189400,
        },
        cohorts: [
          {
            cohort_month: '2026-10',
            subscribers: 420,
            retained_active: 365,
            months: [
              { month_offset: 0, retention_pct: 100, mature: true },
              { month_offset: 1, retention_pct: 89.2, mature: true },
              { month_offset: 2, retention_pct: 86.9, mature: true },
            ],
          },
          {
            cohort_month: '2026-11',
            subscribers: 510,
            retained_active: 448,
            months: [
              { month_offset: 0, retention_pct: 100, mature: true },
              { month_offset: 1, retention_pct: 87.8, mature: true },
            ],
          },
        ],
        content_profitability: [
          { content_type: 'movie', content_id: 'movie-1', eligible_revenue_minor: 18500000, royalty_cost_minor: 4625000, gross_margin_minor: 13875000 },
          { content_type: 'series', content_id: 'series-1', eligible_revenue_minor: 24200000, royalty_cost_minor: 6050000, gross_margin_minor: 18150000 },
        ],
        targets: [
          { department: 'content', metric_key: 'watch_hours', target_value: 2500, currency: 'COUNT' },
          { department: 'finance', metric_key: 'revenue_net_bdt', target_value: 600000, currency: 'BDT' },
          { department: 'marketing', metric_key: 'active_paid_subscribers', target_value: 1600, currency: 'COUNT' },
        ],
      },
    };
  }

  // Overview, Approvals & Tasks
  if (cleanPath.includes('/tasks')) {
    return { data: TASKS, meta: { current_page: 1, last_page: 1, total: TASKS.length } };
  }
  if (cleanPath.includes('/licensing') || cleanPath.includes('/rights')) {
    return {
      data: [
        {
          id: 1,
          contract_reference: 'LIC-TIHD-2026-01',
          content_type: 'movie',
          content_id: 'movie-1',
          licensor_name: 'Crescent Studios BD',
          rights_start_date: '2026-01-01',
          rights_end_date: '2027-01-31',
          allowed_countries: ['BD', 'MY', 'SG'],
          status: 'active',
        },
      ],
      meta: { current_page: 1, last_page: 1, total: 1 },
    };
  }
  if (cleanPath.includes('/approvals') || cleanPath.includes('/content/reviews')) {
    return {
      data: [
        { id: 'rev-1', entity_type: 'movie', title: 'Baghdad: City of Peace', submitted_by: 'Nusrat Jahan', status: 'pending', submitted_at: '2026-12-15T10:00:00Z' },
        { id: 'rev-2', entity_type: 'refund', title: 'Duplicate Charge #TXN-9921', submitted_by: 'Support Desk', status: 'pending', submitted_at: '2026-12-15T14:30:00Z' },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }

  // Content, Catalog, Live TV & CMS
  if (cleanPath.includes('/live-tv')) {
    return {
      data: LIVE_CHANNELS,
      categories: [
        { id: 1, name: 'Sacred Broadcasts', channels_count: 2 },
        { id: 2, name: 'Knowledge & Quran', channels_count: 1 },
      ],
    };
  }
  if (cleanPath.includes('/cms/blogs')) {
    return {
      data: [
        { id: 1, title: 'Inside the Making of Al-Andalus', slug: 'inside-the-golden-age-of-al-andalus', status: 'published', author_name: 'tihd.tv Editorial', created_at: '2026-12-01' },
        { id: 2, title: 'Curating Safe Halal Cinema', slug: 'curating-safe-halal-entertainment-for-families', status: 'published', author_name: 'tihd.tv Editorial', created_at: '2026-11-24' },
      ],
    };
  }
  if (cleanPath.includes('/cms/faqs')) {
    return {
      data: [
        { id: 1, question: 'How do I pay via SSLCOMMERZ?', status: 'published', order: 1 },
        { id: 2, question: 'How do Kids Profiles work?', status: 'published', order: 2 },
      ],
    };
  }
  if (cleanPath.includes('/cms/pages')) {
    return {
      data: [
        { id: 1, slug: 'about-us', name: 'About tihd.tv', status: 'published' },
        { id: 2, slug: 'terms-of-service', name: 'Terms of Service', status: 'published' },
        { id: 3, slug: 'privacy-policy', name: 'Privacy Policy', status: 'published' },
      ],
    };
  }
  if (cleanPath.includes('/entertainments') || cleanPath.includes('/catalog') || cleanPath.includes('/movies') || cleanPath.includes('/tvshows') || cleanPath.includes('/videos')) {
    if (cleanPath.includes('/import-runs')) {
      return {
        data: [
          { id: 'imp-1', entity_type: 'movies', file_name: 'tihd-ramadan-batch.csv', status: 'completed', total_rows: 12, processed_rows: 12, created_at: '2026-12-10T09:00:00Z' },
        ],
        meta: { current_page: 1, last_page: 1, total: 1 },
      };
    }
    const items = CATALOG_ITEMS.map((item) => ({
      ...item,
      type: item.type.toLowerCase(),
      movie_access: item.access.toLowerCase(),
      status: 1,
      release_status: 'published',
      duration: '01:32:00',
    }));
    const q = new URLSearchParams(path.split('?')[1] || '');
    const typeFilter = q.get('type');
    const filtered = typeFilter ? items.filter((i) => i.type === typeFilter.toLowerCase()) : items;
    return {
      data: filtered,
      meta: { current_page: 1, last_page: 1, total: filtered.length, per_page: 25 },
    };
  }
  if (cleanPath.includes('/seasons')) {
    return {
      data: [
        { id: 'season-1', name: 'Season 1', entertainment_id: 'series-1', entertainment_name: 'The Andalus Chronicles', status: 1, total_episodes: 3 },
        { id: 'season-2', name: 'Season 1', entertainment_id: 'series-2', entertainment_name: 'Voices of Bengal', status: 1, total_episodes: 2 },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }
  if (cleanPath.includes('/episodes')) {
    return {
      data: [
        { id: 'ep-1', name: 'Episode 1: Dawn of Cordoba', season_id: 'season-1', entertainment_id: 'series-1', duration: '00:44:00', access: 'paid', status: 1 },
        { id: 'ep-2', name: 'Episode 2: The House of Wisdom', season_id: 'season-1', entertainment_id: 'series-1', duration: '00:46:00', access: 'paid', status: 1 },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }
  if (cleanPath.includes('/cast-crew')) {
    return {
      data: [
        { id: 1, name: 'Mahmudul Hasan', type: 'actor', bio: 'Lead actor in historical and family dramas.' },
        { id: 2, name: 'Nusrat Jahan', type: 'actor', bio: 'Award-winning drama and documentary narrator.' },
        { id: 3, name: 'Dr. Omar Farooq', type: 'director', bio: 'Documentary and historical series director.' },
      ],
      meta: { current_page: 1, last_page: 1, total: 3 },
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

  // Media Management
  if (cleanPath.includes('/media')) {
    return {
      data: [
        { id: 'media-1', title: 'andalus-ep1-master.mp4', status: 'ready', duration: '00:44:00', resolution: '1080p', size_mb: 1420 },
        { id: 'media-2', title: 'pioneers-science-master.mp4', status: 'ready', duration: '01:28:00', resolution: '1080p', size_mb: 2840 },
      ],
      overview: { total_assets: 112, ready: 109, processing: 3, storage_gb: 486 },
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }

  // Customers & Support
  if (cleanPath.includes('/customers') || cleanPath.includes('/support')) {
    return {
      data: CUSTOMERS,
      overview: { total_customers: 4920, active_vip: 1480, open_tickets: 3 },
      meta: { current_page: 1, last_page: 1, total: CUSTOMERS.length },
    };
  }

  // Subscriptions & PPV
  if (cleanPath.includes('/plans')) {
    return { data: PLANS };
  }
  if (cleanPath.includes('/coupons')) {
    return {
      data: [
        { id: 1, code: 'RAMADAN20', discount_type: 'percent', value: 20, redemptions: 184, status: 'active' },
        { id: 2, code: 'TIHD50', discount_type: 'fixed_bdt', value: 50, redemptions: 92, status: 'active' },
      ],
    };
  }
  if (cleanPath.includes('/subscriptions/adjustments')) {
    return {
      data: [
        { id: 'adj-1', customer_name: 'Tariq Rahman', customer_email: 'tariq.rahman@tihd.tv', adjustment_type: 'credit_days', days: 7, reason: 'Goodwill extension', status: 'approved', created_at: '2026-12-12' },
      ],
      meta: { current_page: 1, last_page: 1, total: 1 },
    };
  }
  if (cleanPath.includes('/subscriptions/entitlements')) {
    return {
      data: [
        { id: 'ent-1', customer_name: 'Tariq Rahman', entitlement_type: 'subscription', plan_name: 'Standard Monthly VIP', status: 'active', expires_at: '2027-01-13' },
        { id: 'ent-2', customer_name: 'Mahmudul Hasan', entitlement_type: 'ppv', content_title: 'Light of Cordoba', status: 'active', expires_at: '2026-12-18' },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }
  if (cleanPath.includes('/subscriptions/trials')) {
    return {
      data: [
        { id: 'trl-1', customer_name: 'Fatima Begum', email: 'fatima.begum@tihd.tv', plan_name: 'Basic Monthly', status: 'active', ends_at: '2026-12-22' },
      ],
      meta: { current_page: 1, last_page: 1, total: 1 },
    };
  }
  if (cleanPath.includes('/subscriptions')) {
    return {
      data: CUSTOMERS.slice(0, 3).map((c, idx) => ({ id: idx + 1, customer: c.name, email: c.email, plan: c.plan, status: 'active', expires_at: '2027-01-13' })),
      overview: { active: 1480, trials: 118, mrr_bdt: 482460 },
      meta: { current_page: 1, last_page: 1, total: 3 },
    };
  }
  if (cleanPath.includes('/ppv')) {
    return {
      data: [
        { id: 'ppv-1', title: 'Light of Cordoba', price_bdt: 149, purchases: 312, revenue_bdt: 46488 },
        { id: 'ppv-2', title: 'Voyage of Ibn Battuta', price_bdt: 129, purchases: 218, revenue_bdt: 28122 },
      ],
    };
  }

  // Finance, Accounting, Royalties, Budgets
  if (cleanPath.includes('/budgets')) {
    return {
      data: [
        {
          id: 1,
          period: '2026-12',
          category: 'content_acquisition',
          currency: 'BDT',
          revision: 1,
          amount_minor: 25000000,
          approved_claims_minor: 14200000,
          pending_claims_minor: 1800000,
          status: 'approved',
          submitter_name: 'Tariq Rahman',
          submitted_by: 1,
        },
        {
          id: 2,
          period: '2026-12',
          category: 'marketing',
          currency: 'BDT',
          revision: 1,
          amount_minor: 12000000,
          approved_claims_minor: 6400000,
          pending_claims_minor: 950000,
          status: 'approved',
          submitter_name: 'Tariq Rahman',
          submitted_by: 1,
        },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }
  if (cleanPath.includes('/finance/accounting/tax-rules')) {
    return {
      data: [
        { id: 1, name: 'Bangladesh Digital Services VAT', country_code: 'BD', rate_pct: 15, tax_type: 'inclusive', status: 'active' },
      ],
    };
  }
  if (cleanPath.includes('/finance/accounting/settlements')) {
    return {
      data: [
        { id: 'stl-1', gateway: 'SSLCOMMERZ', settlement_date: '2026-12-15', gross_minor: 54020000, fee_minor: 1840000, net_minor: 52180000, currency: 'BDT', status: 'settled' },
      ],
      meta: { current_page: 1, last_page: 1, total: 1 },
    };
  }
  if (cleanPath.includes('/finance/accounting/ap-ar')) {
    return {
      data: [
        { id: 'ap-1', party: 'Crescent Studios BD', entry_type: 'payable', amount_minor: 4625000, currency: 'BDT', due_date: '2026-12-30', status: 'open' },
        { id: 'ar-1', party: 'Islami Bank PLC (Ads)', entry_type: 'receivable', amount_minor: 800000, currency: 'BDT', due_date: '2026-12-25', status: 'open' },
      ],
    };
  }
  if (cleanPath.includes('/finance/royalties/disputes')) {
    return {
      data: [
        { id: 'dsp-1', partner_name: 'Crescent Studios BD', period: '2026-11', amount_minor: 320000, currency: 'BDT', status: 'under_review', reason: 'Minimum guarantee reconciliation' },
      ],
    };
  }
  if (cleanPath.includes('/finance/royalties')) {
    return {
      data: [
        { id: 'roy-1', partner_name: 'Crescent Studios BD', period: '2026-12', eligible_revenue_minor: 18500000, royalty_minor: 4625000, currency: 'BDT', status: 'approved' },
        { id: 'roy-2', partner_name: 'Al-Noor Media House', period: '2026-12', eligible_revenue_minor: 12400000, royalty_minor: 2480000, currency: 'BDT', status: 'pending' },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }
  if (cleanPath.includes('/finance/expenses')) {
    return {
      data: [
        { id: 'exp-1', category: 'cloud_infrastructure', description: 'CDN & Video Transcoding Compute (Dec)', amount_minor: 8400000, currency: 'BDT', status: 'approved', evidence_reference: 'INV-CDN-2026-12' },
        { id: 'exp-2', category: 'content_localization', description: 'Bangla Dubbing & Subtitling', amount_minor: 5800000, currency: 'BDT', status: 'paid', evidence_reference: 'INV-SUB-2026-12' },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }
  if (cleanPath.includes('/finance') || cleanPath.includes('/accounting') || cleanPath.includes('/royalties') || cleanPath.includes('/expense')) {
    return {
      data: [
        { id: 'GL-2026-1201', entry_date: '2026-12-16', account: '4000 Subscription Revenue', debit_bdt: 0, credit_bdt: 39900, status: 'posted' },
        { id: 'GL-2026-1202', entry_date: '2026-12-15', account: '5100 SSLCOMMERZ Gateway Fee', debit_bdt: 998, credit_bdt: 0, status: 'posted' },
        { id: 'GL-2026-1203', entry_date: '2026-12-15', account: '4100 PPV Revenue', debit_bdt: 0, credit_bdt: 14900, status: 'posted' },
      ],
      overview: { gross_bdt: 655500, net_bdt: 645700, settled_bdt: 521800, expenses_bdt: 142000 },
      meta: { current_page: 1, last_page: 1, total: 3 },
    };
  }

  // Advertising, Marketing, Partners
  if (cleanPath.includes('/advertising') || cleanPath.includes('/marketing') || cleanPath.includes('/partners')) {
    return {
      data: [
        { id: 1, name: 'Crescent Studios BD', type: 'Content Licensor', status: 'active', revenue_share_pct: 25 },
        { id: 2, name: 'Al-Noor Media House', type: 'Production Partner', status: 'active', revenue_share_pct: 20 },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }

  // Operations, Governance, Staff, Roles, Audit
  if (cleanPath.includes('/operations')) {
    return {
      data: [
        { id: 'job-1', name: 'HLS Transcode: Baghdad Ep 1', status: 'completed', duration_sec: 42 },
        { id: 'job-2', name: 'Analytics Rollup (Asia/Dhaka)', status: 'completed', duration_sec: 3 },
      ],
      health: { api: 'healthy', worker: 'healthy', streaming: 'healthy' },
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
  if (cleanPath.includes('/audit')) {
    return {
      data: [
        { id: 'aud-1', actor: 'Tariq Rahman', action: 'settings.general.updated', target: 'tihd.tv', created_at: '2026-12-16T04:40:00Z' },
        { id: 'aud-2', actor: 'Nusrat Jahan', action: 'content.published', target: 'The Golden Age of Al-Andalus', created_at: '2026-12-15T11:20:00Z' },
      ],
      meta: { current_page: 1, last_page: 1, total: 2 },
    };
  }

  // Settings
  if (cleanPath.includes('/notification-templates')) {
    return {
      data: [
        { id: 'tpl-1', key: 'subscription_activated', name: 'VIP Subscription Activated', channel: 'email', status: 'active' },
        { id: 'tpl-2', key: 'payment_receipt', name: 'SSLCOMMERZ Payment Receipt', channel: 'email', status: 'active' },
      ],
    };
  }
  if (cleanPath.includes('/automation')) {
    return {
      data: [
        { id: 'rule-1', name: 'Auto-expire unpaid PPV holds after 30m', trigger: 'payment.pending_timeout', status: 'active', last_run_at: '2026-12-16T05:00:00Z' },
        { id: 'rule-2', name: 'Daily Asia/Dhaka analytics rollup', trigger: 'schedule.hourly', status: 'active', last_run_at: '2026-12-16T05:00:00Z' },
      ],
    };
  }
  if (cleanPath.includes('/privacy/requests')) {
    return {
      data: [
        { id: 'priv-1', customer_email: 'viewer@tihd.tv', request_type: 'access_export', status: 'completed', created_at: '2026-12-10T09:00:00Z' },
      ],
      meta: { current_page: 1, last_page: 1, total: 1 },
    };
  }
  if (cleanPath.includes('/security/governance')) {
    return {
      data: [
        { id: 'gov-1', staff_name: 'Tariq Rahman', role: 'Super Admin', ip_address: '103.145.12.10', status: 'active', last_seen_at: '2026-12-16T05:45:00Z' },
      ],
      sessions: [{ id: 'sess-1', user_name: 'Tariq Rahman', device: 'Chrome / Linux', expires_at: '2026-12-16T13:45:00Z' }],
      access_reviews: [{ id: 'ar-1', title: 'Q4 2026 Admin Access Review', status: 'completed', reviewed_at: '2026-12-01' }],
      delegations: [],
      temporary_permissions: [],
    };
  }
  if (cleanPath.includes('/departments')) {
    return {
      data: [
        { id: 1, name: 'Content & Editorial', slug: 'content', staff_count: 6 },
        { id: 2, name: 'Finance & Royalties', slug: 'finance', staff_count: 3 },
        { id: 3, name: 'Marketing & Growth', slug: 'marketing', staff_count: 4 },
      ],
    };
  }
  if (cleanPath.includes('/permissions')) {
    return {
      data: Object.values(PERMISSIONS).slice(0, 25).map((name, idx) => ({ id: idx + 1, name, category: name.split('.')[0] })),
    };
  }
  if (cleanPath.includes('/settings/integrations')) {
    return {
      data: {
        sslcommerz: { enabled: true, configured: true, store_id: 'tihdtv_live' },
        redis: { enabled: true, status: 'connected' },
        meilisearch: { enabled: true, status: 'connected' },
      },
    };
  }
  if (cleanPath.includes('/enterprise/ops')) {
    return {
      data: {
        transcode_profiles: [
          { id: 1, name: '1080p HLS', width: 1920, height: 1080, bitrate_kbps: 4500, status: 'active' },
          { id: 2, name: '720p HLS', width: 1280, height: 720, bitrate_kbps: 2400, status: 'active' },
        ],
        approval_policies: [
          { id: 1, scope: 'content.publish', require_dual_review: true, status: 'active' },
        ],
        translations: [
          { key: 'nav_home', en: 'Home', bn: 'হোম' },
          { key: 'subscribe', en: 'Subscribe', bn: 'সাবস্ক্রাইব' },
        ],
      },
    };
  }
  if (cleanPath.includes('/settings/general')) {
    if (method !== 'GET') return { status: true, message: 'Showcase settings updated.' };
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

  if (method !== 'GET') {
    return { status: true, message: 'Showcase action simulated successfully.', data: {} };
  }

  return {
    data: [],
    meta: { current_page: 1, last_page: 1, total: 0, per_page: 25 },
  };
}
