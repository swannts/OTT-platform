'use client';

import { useEffect, useState } from 'react';
import { useLanguage } from '@/providers';

export default function AnalyticsConsentBanner() {
  const { locale } = useLanguage();
  const [choice, setChoice] = useState<string | null>('pending');
  const [open, setOpen] = useState(false);
  const isBangla = locale === 'bn';

  useEffect(() => {
    try {
      setChoice(window.localStorage.getItem('noor_analytics_consent'));
    } catch {
      setChoice('denied');
    }
    const openSettings = () => setOpen(true);
    window.addEventListener('noor-analytics-settings-open', openSettings);
    return () => window.removeEventListener('noor-analytics-settings-open', openSettings);
  }, []);

  const saveChoice = (value: 'granted' | 'denied') => {
    try {
      window.localStorage.setItem('noor_analytics_consent', value);
    } catch {
      value = 'denied';
    }
    setChoice(value);
    setOpen(false);
    window.dispatchEvent(new Event('noor-analytics-consent-changed'));
  };

  if (choice !== null && !open) return null;

  return (
    <aside className="fixed inset-x-4 bottom-4 z-[100] mx-auto flex max-w-4xl flex-col gap-4 rounded-2xl border border-white/10 bg-[#111820] p-5 text-white shadow-2xl sm:flex-row sm:items-center sm:justify-between">
      <div>
        <p className="font-semibold">{isBangla ? 'NOOR-কে আরও উন্নত করতে সাহায্য করুন' : 'Help us improve NOOR'}</p>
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
