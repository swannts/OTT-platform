'use client';

import React, { useEffect, useState, useRef, Suspense } from 'react';
import { usePathname, useSearchParams } from 'next/navigation';

function NavigationProgressBar() {
  const pathname = usePathname();
  const searchParams = useSearchParams();
  const [progress, setProgress] = useState(0);
  const [isVisible, setIsVisible] = useState(false);
  const [isHoldingContent, setIsHoldingContent] = useState(false);
  const [navigationStart, setNavigationStart] = useState<string | null>(null);
  const timerRef = useRef<NodeJS.Timeout | null>(null);
  const safetyTimeoutRef = useRef<NodeJS.Timeout | null>(null);
  const search = searchParams.toString();
  const currentRoute = `${pathname}${search ? `?${search}` : ''}`;
  const hasRouteChanged = isVisible && navigationStart !== null && currentRoute !== navigationStart;

  // Scroll to top on route change so card clicks never leave the user at the bottom
  useEffect(() => {
    if (typeof window !== 'undefined' && !window.location.hash) {
      window.scrollTo({ top: 0, left: 0, behavior: 'instant' as ScrollBehavior });
    }
  }, [pathname]);

  // Hold the top linear bar (and subtle content veil) until destination <main> is ready to render
  useEffect(() => {
    if (!hasRouteChanged) return;

    let finished = false;
    const finishNavigation = () => {
      if (finished) return;
      finished = true;
      if (timerRef.current) clearInterval(timerRef.current);
      if (safetyTimeoutRef.current) clearTimeout(safetyTimeoutRef.current);
      setProgress(100);
      setIsHoldingContent(false);
      setTimeout(() => {
        setIsVisible(false);
        setProgress(0);
        setNavigationStart(null);
      }, 260);
    };

    const isDestinationReady = () => {
      const mainEl = document.querySelector('main');
      if (!mainEl) return true;
      const hasRouteLoader = Boolean(mainEl.querySelector('[role="status"][aria-live="polite"]'));
      const hasRenderedContent = mainEl.children.length > 0 && (mainEl.textContent?.trim().length ?? 0) > 0;
      return !hasRouteLoader && hasRenderedContent;
    };

    if (isDestinationReady()) {
      const raf = requestAnimationFrame(() => finishNavigation());
      return () => cancelAnimationFrame(raf);
    }

    const mainEl = document.querySelector('main');
    const observer = mainEl
      ? new MutationObserver(() => {
          if (isDestinationReady()) {
            observer?.disconnect();
            requestAnimationFrame(() => finishNavigation());
          }
        })
      : null;

    if (observer && mainEl) {
      observer.observe(mainEl, { childList: true, subtree: true });
    }

    // Safety cap so navigation never stalls indefinitely
    safetyTimeoutRef.current = setTimeout(finishNavigation, 3500);

    return () => {
      observer?.disconnect();
      if (safetyTimeoutRef.current) clearTimeout(safetyTimeoutRef.current);
    };
  }, [hasRouteChanged]);

  // Listen for internal link clicks
  useEffect(() => {
    const handleClick = (e: MouseEvent) => {
      const target = (e.target as HTMLElement)?.closest('a');
      if (!target) return;

      const href = target.getAttribute('href');
      const isInternal =
        href &&
        (href.startsWith('/') || href.startsWith(window.location.origin)) &&
        !href.startsWith('/#') &&
        !href.startsWith('mailto:') &&
        !href.startsWith('tel:') &&
        target.getAttribute('target') !== '_blank' &&
        !e.ctrlKey &&
        !e.metaKey &&
        !e.shiftKey &&
        !e.altKey;

      if (!isInternal) return;

      // Check if target is not the exact same URL
      const currentUrl = window.location.pathname + window.location.search;
      const targetUrl = href.startsWith('http')
        ? new URL(href).pathname + new URL(href).search
        : href;

      if (currentUrl === targetUrl) return;

      // Start top linear progress bar and hold until destination renders
      if (timerRef.current) clearInterval(timerRef.current);
      if (safetyTimeoutRef.current) clearTimeout(safetyTimeoutRef.current);
      setNavigationStart(currentUrl);
      setIsVisible(true);
      setIsHoldingContent(true);
      setProgress(18);

      // Trickle progress up to 92% while destination loads
      timerRef.current = setInterval(() => {
        setProgress((prev) => {
          if (prev >= 92) {
            if (timerRef.current) clearInterval(timerRef.current);
            return prev;
          }
          const diff = Math.max(0.8, (92 - prev) * 0.14);
          return Math.min(92, prev + diff);
        });
      }, 140);
    };

    document.addEventListener('click', handleClick, { capture: true });

    return () => {
      document.removeEventListener('click', handleClick, { capture: true });
      if (timerRef.current) clearInterval(timerRef.current);
      if (safetyTimeoutRef.current) clearTimeout(safetyTimeoutRef.current);
    };
  }, []);

  if (!isVisible && progress === 0) return null;

  return (
    <>
      {isHoldingContent && (
        <div
          aria-hidden="true"
          className="fixed inset-0 z-40 bg-[#090B0D]/25 backdrop-blur-[1px] pointer-events-none transition-opacity duration-200"
        />
      )}
      <div
        aria-hidden="true"
        className="fixed top-0 left-0 right-0 z-[10001] pointer-events-none h-[3px] bg-transparent"
      >
        <div
          className="h-full bg-gradient-to-r from-[#B88A38] via-[#E5B869] to-[#F3CF8A] shadow-[0_0_12px_rgba(229,184,105,0.9)] ease-out"
          style={{
            width: `${progress}%`,
            opacity: isVisible ? 1 : 0,
            transition: progress === 100 ? 'width 150ms ease-out, opacity 240ms 100ms ease-out' : 'width 200ms ease-out',
          }}
        />
      </div>
    </>
  );
}

export default function NavigationProgress() {
  return (
    <Suspense fallback={null}>
      <NavigationProgressBar />
    </Suspense>
  );
}
