// Keep browser requests on the customer BFF so they use the configured Rust
// upstream without exposing or depending on a cross-origin API host.
const API_BASE = '/api/backend';

export interface PlatformRuntimeConfig {
  locale: 'en' | 'bn';
  maintenance_mode: boolean;
  maintenance_message: string;
  feature_flags: Record<string, boolean>;
  translations: Record<string, string>;
}

export interface HomepageExperimentAssignment {
  experiment_id: string;
  name: string;
  assigned_variant: 'variant_a' | 'variant_b';
  config: Record<string, unknown>;
}

export interface DisplayAdDelivery {
  delivery_id: string;
  id: string;
  name: string;
  format: string;
  consent_required: boolean;
}

export async function fetchPlatformRuntime(locale: 'en' | 'bn'): Promise<PlatformRuntimeConfig | null> {
  try {
    const res = await fetch(`${API_BASE}/v3/platform-runtime?locale=${locale}`, { cache: 'no-store' });
    if (!res.ok) return null;
    const json = await res.json();
    return json?.data ?? null;
  } catch {
    return null;
  }
}

export async function fetchHomepageExperiment(region = 'BD', device = 'web'): Promise<HomepageExperimentAssignment | null> {
  try {
    const res = await fetch(`${API_BASE}/v3/homepage/experiment?region=${encodeURIComponent(region)}&device=${encodeURIComponent(device)}`, { cache: 'no-store' });
    if (!res.ok) return null;
    const json = await res.json();
    return json?.data ?? null;
  } catch {
    return null;
  }
}

export async function fetchDisplayAds(consentGranted: boolean): Promise<DisplayAdDelivery[]> {
  try {
    const res = await fetch(`${API_BASE}/v3/ads/display?consent=${consentGranted ? '1' : '0'}`, { cache: 'no-store' });
    if (!res.ok) return [];
    const json = await res.json();
    return Array.isArray(json?.data) ? json.data : [];
  } catch {
    return [];
  }
}

export async function trackDisplayAdEvent(deliveryId: string, campaignId: string, eventType: 'impression' | 'completion' | 'click', consentVerified: boolean): Promise<void> {
  try {
    await fetch(`${API_BASE}/v3/ads/events`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        delivery_id: deliveryId,
        campaign_id: campaignId,
        event_type: eventType,
        consent_verified: consentVerified,
      }),
    });
  } catch {
    // Non-blocking ad telemetry
  }
}
