'use client';

import { api } from './api';

export interface QueuedAnalyticsEvent {
  event_id: string;
  schema_version?: string;
  event_category: 'content' | 'playback' | 'customer' | 'search' | 'advertising' | 'operational';
  event_type: string;
  occurred_at: string;
  app_id?: 'web' | 'mobile' | 'tv' | 'admin';
  viewer_key: string;
  playback_session_id?: string | null;
  content_type?: string | null;
  content_id?: string | number | null;
  media_version?: string | null;
  device_class?: string | null;
  search_query?: string | null;
  search_results_count?: number | null;
  position_seconds?: number | null;
  sequence_number?: number | null;
  watched_seconds?: number | null;
  buffer_ms?: number | null;
  bitrate_kbps?: number | null;
  resolution?: string | null;
  metadata?: Record<string, unknown> | null;
}

const MAX_BATCH_SIZE = 25;
const FLUSH_INTERVAL_MS = 10_000;
const STORAGE_VIEWER_KEY = 'noor_analytics_viewer_key';
const STORAGE_VIEWER_EXP = 'noor_analytics_viewer_exp';
const RENEW_BEFORE_MS = 7 * 24 * 60 * 60 * 1000;

const queue: QueuedAnalyticsEvent[] = [];
const seenIds = new Set<string>();
const sessionSeq = new Map<string, number>();
let flushTimer: number | null = null;
let flushing = false;
let initialized = false;
let identityPromise: Promise<string | null> | null = null;

function isConsentDenied(): boolean {
  if (typeof window === 'undefined') return false;
  try {
    return window.localStorage.getItem('noor_analytics_consent') === 'denied';
  } catch {
    return false;
  }
}

function getStoredSignedToken(): string | null {
  if (typeof window === 'undefined') return null;
  try {
    const existing = window.localStorage.getItem(STORAGE_VIEWER_KEY);
    if (existing && (existing.startsWith('anon_v2.') || existing.startsWith('anon_v1.'))) {
      return existing;
    }
  } catch {
    // ignore storage errors
  }
  return null;
}

function isTokenExpiringSoon(): boolean {
  if (typeof window === 'undefined') return true;
  try {
    const existing = window.localStorage.getItem(STORAGE_VIEWER_KEY);
    if (!existing || !existing.startsWith('anon_v2.')) return true;
    const expIso = window.localStorage.getItem(STORAGE_VIEWER_EXP);
    if (!expIso) return true;
    const expMs = Date.parse(expIso);
    return Number.isNaN(expMs) || expMs - Date.now() < RENEW_BEFORE_MS;
  } catch {
    return true;
  }
}

export async function ensureAnonymousViewerIdentity(): Promise<string | null> {
  if (typeof window === 'undefined') return null;
  const existing = getStoredSignedToken();
  if (existing && existing.startsWith('anon_v2.') && !isTokenExpiringSoon()) {
    return existing;
  }

  if (!identityPromise) {
    identityPromise = api
      .issueAnonymousAnalyticsIdentity(existing)
      .then((res) => {
        try {
          window.localStorage.setItem(STORAGE_VIEWER_KEY, res.viewer_key);
          if (res.expires_at) {
            window.localStorage.setItem(STORAGE_VIEWER_EXP, res.expires_at);
          }
        } catch {
          // ignore storage failures
        }
        return res.viewer_key;
      })
      .catch(() => existing)
      .finally(() => {
        identityPromise = null;
      });
  }
  return identityPromise;
}

function getDeviceClass(): string {
  if (typeof window === 'undefined') return 'web';
  const w = window.innerWidth;
  if (w < 640) return 'mobile_web';
  if (w < 1024) return 'tablet_web';
  return 'desktop_web';
}

export async function flushAnalyticsQueue(): Promise<void> {
  if (flushing || queue.length === 0) return;
  flushing = true;
  try {
    const resolvedViewerKey = await ensureAnonymousViewerIdentity();
    if (!resolvedViewerKey) {
      return;
    }
    const batch = queue.splice(0, MAX_BATCH_SIZE).map((evt) => ({
      ...evt,
      viewer_key: evt.viewer_key.startsWith('anon_v2.') ? evt.viewer_key : resolvedViewerKey,
    }));
    try {
      await api.recordAnalyticsBatch(batch);
    } catch {
      if (queue.length + batch.length <= 200) {
        queue.unshift(...batch);
      }
    }
  } finally {
    flushing = false;
  }
}

function ensureLifecycleHooks(): void {
  if (initialized || typeof window === 'undefined') return;
  initialized = true;
  void ensureAnonymousViewerIdentity();
  flushTimer = window.setInterval(() => {
    void flushAnalyticsQueue();
  }, FLUSH_INTERVAL_MS);

  const onHide = () => {
    if (document.visibilityState === 'hidden') {
      void flushAnalyticsQueue();
    }
  };
  window.addEventListener('visibilitychange', onHide);
  window.addEventListener('pagehide', () => {
    void flushAnalyticsQueue();
  });
}

export function trackAnalyticsEvent(
  event: Omit<QueuedAnalyticsEvent, 'event_id' | 'occurred_at' | 'viewer_key' | 'app_id' | 'schema_version'> & {
    event_id?: string;
    occurred_at?: string;
  },
): void {
  if (typeof window === 'undefined') return;
  if (isConsentDenied() && event.event_category !== 'playback') return;
  ensureLifecycleHooks();

  const eventId = event.event_id
    || (typeof crypto !== 'undefined' && crypto.randomUUID
      ? crypto.randomUUID()
      : `${Date.now()}-${Math.random().toString(16).slice(2, 10)}-4000-8000-000000000000`);

  if (seenIds.has(eventId)) return;
  seenIds.add(eventId);
  if (seenIds.size > 500) {
    const first = seenIds.values().next().value;
    if (first) seenIds.delete(first);
  }

  let seq = event.sequence_number ?? null;
  if (seq === null && event.playback_session_id) {
    seq = (sessionSeq.get(event.playback_session_id) ?? 0) + 1;
    sessionSeq.set(event.playback_session_id, seq);
  }

  queue.push({
    ...event,
    event_id: eventId,
    schema_version: '1.0',
    app_id: 'web',
    occurred_at: event.occurred_at || new Date().toISOString(),
    viewer_key: getStoredSignedToken() || 'pending-server-identity',
    device_class: event.device_class ?? getDeviceClass(),
    sequence_number: seq,
  });

  if (queue.length >= MAX_BATCH_SIZE) {
    void flushAnalyticsQueue();
  }
}

export function stopAnalyticsFlushTimer(): void {
  if (flushTimer !== null && typeof window !== 'undefined') {
    window.clearInterval(flushTimer);
    flushTimer = null;
  }
}
