'use client';

import React, { useEffect, useState, useRef, Suspense } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';

function NavigationProgressBar() {
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();
  const [progress, setProgress] = useState(0);
  const [isVisible, setIsVisible] = useState(false);
  const [navigationStart, setNavigationStart] = useState<string | null>(null);
  const timerRef = useRef<NodeJS.Timeout | null>(null);
  const safetyTimeoutRef = useRef<NodeJS.Timeout | null>(null);
  const pendingAbortRef = useRef<AbortController | null>(null);
  const search = searchParams.toString();
  const currentRoute = `${pathname}${search ? `?${search}` : ''}`;
  const hasRouteChanged = isVisible && navigationStart !== null && currentRoute !== navigationStart;

  // Scroll to top on route change so card clicks never leave the user at the bottom
  useEffect(() => {
    if (typeof window !== 'undefined' && !window.location.hash) {
      window.scrollTo({ top: 0, left: 0, behavior: 'instant' as ScrollBehavior });
    }
  }, [pathname]);

  // Complete top linear bar once the destination route & <main> have rendered
  useEffect(() => {
    if (!hasRouteChanged) return;

    let finished = false;
    const finishNavigation = () => {
      if (finished) return;
      finished = true;
      if (timerRef.current) clearInterval(timerRef.current);
      if (safetyTimeoutRef.current) clearTimeout(safetyTimeoutRef.current);
      setProgress(100);
      setTimeout(() => {
        setIsVisible(false);
        setProgress(0);
        setNavigationStart(null);
      }, 240);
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

    safetyTimeoutRef.current = setTimeout(finishNavigation, 3500);

    return () => {
      observer?.disconnect();
      if (safetyTimeoutRef.current) clearTimeout(safetyTimeoutRef.current);
    };
  }, [hasRouteChanged]);

  // Intercept internal link clicks, hold user on current page with top linear bar,
  // prefetch/warm the destination route, then navigate so it renders immediately.
  useEffect(() => {
    const handleClick = (e: MouseEvent) => {
      if (e.defaultPrevented || e.button !== 0) return;
      const target = (e.target as HTMLElement)?.closest('a');
      if (!target) return;

      const href = target.getAttribute('href');
      const isInternal =
        href &&
        (href.startsWith('/') || href.startsWith(window.location.origin)) &&
        !href.startsWith('/#') &&
        !href.startsWith('mailto:') &&
        !href.startsWith('tel:') &&
        !target.hasAttribute('download') &&
        target.getAttribute('target') !== '_blank' &&
        !e.ctrlKey &&
        !e.metaKey &&
        !e.shiftKey &&
        !e.altKey;

      if (!isInternal) return;

      const currentUrl = window.location.pathname + window.location.search;
      const targetUrl = href.startsWith('http')
        ? new URL(href).pathname + new URL(href).search
        : href;

      if (currentUrl === targetUrl) return;

      // Hold user on the current page while destination is prefetched
      e.preventDefault();
      e.stopPropagation();

      if (pendingAbortRef.current) {
        pendingAbortRef.current.abort();
      }
      const controller = new AbortController();
      pendingAbortRef.current = controller;

      if (timerRef.current) clearInterval(timerRef.current);
      if (safetyTimeoutRef.current) clearTimeout(safetyTimeoutRef.current);
      setNavigationStart(currentUrl);
      setIsVisible(true);
      setProgress(22);

      timerRef.current = setInterval(() => {
        setProgress((prev) => {
          if (prev >= 90) {
            if (timerRef.current) clearInterval(timerRef.current);
            return prev;
          }
          const diff = Math.max(0.9, (90 - prev) * 0.16);
          return Math.min(90, prev + diff);
        });
      }, 120);

      const timeoutId = setTimeout(() => controller.abort(), 4000);
      const warmRoute = Promise.allSettled([
        Promise.resolve(router.prefetch(targetUrl)),
        fetch(targetUrl, {
          method: 'GET',
          credentials: 'same-origin',
          signal: controller.signal,
          headers: { Accept: 'text/html' },
        }),
      ]);

      warmRoute.finally(() => {
        clearTimeout(timeoutId);
        if (pendingAbortRef.current !== controller) return;
        pendingAbortRef.current = null;
        setProgress(94);
        router.push(targetUrl);
      });
    };

    document.addEventListener('click', handleClick, { capture: true });

    return () => {
      document.removeEventListener('click', handleClick, { capture: true });
      if (pendingAbortRef.current) pendingAbortRef.current.abort();
      if (timerRef.current) clearInterval(timerRef.current);
      if (safetyTimeoutRef.current) clearTimeout(safetyTimeoutRef.current);
    };
  }, [router]);

  if (!isVisible && progress === 0) return null;

  return (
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
  );
}

export default function NavigationProgress() {
  return (
    <Suspense fallback={null}>
      <NavigationProgressBar />
    </Suspense>
  );
}
