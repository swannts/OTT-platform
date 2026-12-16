'use client';

import { useEffect, useState, useSyncExternalStore } from 'react';
import { useLanguage } from '@/providers';

function subscribeConsent(cb: () => void) {
  window.addEventListener('storage', cb);
  window.addEventListener('noor-analytics-consent-changed', cb);
  return () => {
    window.removeEventListener('storage', cb);
    window.removeEventListener('noor-analytics-consent-changed', cb);
  };
}

function getConsentSnapshot(): string | null {
  try {
    return window.localStorage.getItem('noor_analytics_consent');
  } catch {
    return 'denied';
  }
}

export default function AnalyticsConsentBanner() {
  const { locale } = useLanguage();
  const choice = useSyncExternalStore(subscribeConsent, getConsentSnapshot, () => 'pending');
  const [open, setOpen] = useState(false);
  const isBangla = locale === 'bn';

  useEffect(() => {
    const openSettings = () => setOpen(true);
    window.addEventListener('noor-analytics-settings-open', openSettings);
    return () => window.removeEventListener('noor-analytics-settings-open', openSettings);
  }, []);

  const saveChoice = (value: 'granted' | 'denied') => {
    try {
      window.localStorage.setItem('noor_analytics_consent', value);
    } catch {
      // Ignore storage failures
    }
    setOpen(false);
    window.dispatchEvent(new Event('noor-analytics-consent-changed'));
  };

  if (choice !== null && !open) return null;

  return (
    <aside className="fixed inset-x-4 bottom-20 lg:bottom-4 z-[60] mx-auto flex max-w-4xl flex-col gap-3 rounded-xl border border-white/[0.12] bg-[#171B20]/95 backdrop-blur-md p-4 text-[#F5F5F5] shadow-2xl sm:flex-row sm:items-center sm:justify-between">
      <div>
        <p className="font-semibold">{isBangla ? 'tihd.tv-কে আরও উন্নত করতে সাহায্য করুন' : 'Help us improve tihd.tv'}</p>
        <p className="mt-1 text-sm text-slate-300">
          {isBangla
            ? 'বেনামী পেজ ও ভিডিও ব্যবহারের তথ্য শেয়ার করতে সম্মতি দিন। অ্যানালিটিক্সে আপনার অ্যাকাউন্ট, IP ঠিকানা বা ব্রাউজারের ফিঙ্গারপ্রিন্ট রাখা হয় না।'
            : 'Allow anonymous page and playback analytics. Analytics records do not include your account details, IP address, or browser fingerprint.'}
        </p>
      </div>
      <div className="flex shrink-0 gap-2">
        <button type="button" onClick={() => saveChoice('denied')} className="rounded-lg border border-white/20 px-4 py-2 text-sm font-medium hover:bg-white/5">
          {isBangla ? 'না ধন্যবাদ' : 'Decline'}
        </button>
        <button type="button" onClick={() => saveChoice('granted')} className="rounded-lg bg-[#e5b869] px-4 py-2 text-sm font-semibold text-[#111820] hover:bg-[#f0c778]">
          {isBangla ? 'সম্মতি দিন' : 'Allow analytics'}
        </button>
      </div>
    </aside>
  );
}
