'use client';

import { useEffect, useRef, useState } from 'react';
import { usePathname } from 'next/navigation';
import { trackVisitorEvent } from '@/lib/visitor-analytics';

export default function VisitorAnalyticsTracker() {
  const pathname = usePathname();
  const [consented, setConsented] = useState(false);
  const lastTrackedPath = useRef<string | null>(null);

  useEffect(() => {
    const syncConsent = () => {
      try {
        setConsented(window.localStorage.getItem('noor_analytics_consent') === 'granted');
      } catch {
        setConsented(false);
      }
    };
    syncConsent();
    window.addEventListener('noor-analytics-consent-changed', syncConsent);
    window.addEventListener('storage', syncConsent);
    return () => {
      window.removeEventListener('noor-analytics-consent-changed', syncConsent);
      window.removeEventListener('storage', syncConsent);
    };
  }, []);

  useEffect(() => {
    if (!pathname || !consented || lastTrackedPath.current === pathname) return;
    lastTrackedPath.current = pathname;
    const segments = pathname.split('/').filter(Boolean);
    if (segments[0] === 'watch' && segments.length >= 3) {
      trackVisitorEvent('page_view', { path: pathname, contentType: segments[1], contentId: segments[2] });
      trackVisitorEvent('content_view', {
        path: pathname,
        contentType: segments[1],
        contentId: segments[2],
      });
    } else {
      trackVisitorEvent('page_view', { path: pathname });
    }
  }, [pathname, consented]);

  return null;
}
