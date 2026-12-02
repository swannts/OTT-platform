import { api } from '@/lib/api';

export type VisitorAnalyticsEvent =
  | 'page_view'
  | 'content_view'
  | 'playback_started'
  | 'playback_progress'
  | 'playback_completed'
  | 'registration_completed'
  | 'subscription_completed';

type EventDetails = {
  path?: string;
  contentType?: string;
  contentId?: string | number;
  playbackSessionId?: string;
  progressPercent?: number;
};

const VISITOR_ID_KEY = 'noor_analytics_visitor_id';

function uuid(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function visitorId(): string {
  const saved = window.sessionStorage.getItem(VISITOR_ID_KEY);
  if (saved) return saved;
  const value = uuid();
  window.sessionStorage.setItem(VISITOR_ID_KEY, value);
  return value;
}

export function trackVisitorEvent(eventName: VisitorAnalyticsEvent, details: EventDetails = {}): void {
  if (typeof window === 'undefined') return;
  try {
    if (window.localStorage.getItem('noor_analytics_consent') !== 'granted') return;
    void api.recordVisitorAnalyticsEvent({
      event_id: uuid(),
      visitor_id: visitorId(),
      event_name: eventName,
      ...(details.path ? { path: details.path.split('?')[0].slice(0, 255) } : {}),
      ...(details.contentType ? { content_type: details.contentType === 'live' ? 'livetv' : details.contentType } : {}),
      ...(details.contentId !== undefined ? { content_id: String(details.contentId) } : {}),
      ...(details.playbackSessionId ? { playback_session_id: details.playbackSessionId } : {}),
      ...(details.progressPercent !== undefined ? { progress_percent: Math.min(100, Math.max(0, Math.round(details.progressPercent))) } : {}),
    }).catch(() => undefined);
  } catch {
    // Analytics is best-effort and must never interrupt customer navigation or playback.
  }
}
