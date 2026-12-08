'use client';

import { useEffect, useRef, useState } from 'react';
import {
  DisplayAdDelivery,
  fetchDisplayAds,
  fetchHomepageExperiment,
  fetchPlatformRuntime,
  HomepageExperimentAssignment,
  PlatformRuntimeConfig,
  trackDisplayAdEvent,
} from '@/lib/platform-runtime';

export function RuntimeExperienceBanner({ locale }: { locale: 'en' | 'bn' }) {
  const [runtime, setRuntime] = useState<PlatformRuntimeConfig | null>(null);
  const [experiment, setExperiment] = useState<HomepageExperimentAssignment | null>(null);
  const [ads, setAds] = useState<DisplayAdDelivery[]>([]);
  const trackedRef = useRef<Set<string>>(new Set());

  useEffect(() => {
    let active = true;
    async function load() {
      const [rt, exp, adList] = await Promise.all([
        fetchPlatformRuntime(locale),
        fetchHomepageExperiment('BD', 'web'),
        fetchDisplayAds(false),
      ]);
      if (!active) return;
      setRuntime(rt);
      setExperiment(exp);
      setAds(adList);

      for (const ad of adList.slice(0, 1)) {
        if (!trackedRef.current.has(ad.delivery_id)) {
          trackedRef.current.add(ad.delivery_id);
          void trackDisplayAdEvent(ad.delivery_id, ad.id, 'impression', !ad.consent_required);
        }
      }
    }
    void load();
    return () => { active = false; };
  }, [locale]);

  if (!runtime?.maintenance_mode && ads.length === 0 && !experiment) {
    return null;
  }

  return (
    <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 pt-2 space-y-2" data-experiment={experiment?.assigned_variant || undefined}>
      {runtime?.maintenance_mode && (
        <div className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-2.5 text-xs text-amber-200">
          {runtime.maintenance_message || (locale === 'bn' ? 'সিস্টেম রক্ষণাবেক্ষণ চলছে।' : 'Scheduled platform maintenance is in progress.')}
        </div>
      )}
      {ads.slice(0, 1).map((ad) => (
        <div key={ad.delivery_id} className="rounded-xl border border-white/10 bg-white/[0.03] px-4 py-2 text-xs text-gray-300 flex items-center justify-between">
          <span>{ad.name}</span>
          <button
            type="button"
            onClick={() => void trackDisplayAdEvent(ad.delivery_id, ad.id, 'click', !ad.consent_required)}
            className="text-[#E5B869] hover:underline font-semibold"
          >
            {locale === 'bn' ? 'বিস্তারিত' : 'Sponsored'}
          </button>
        </div>
      ))}
    </div>
  );
}
