'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { api } from '@/lib/api';
import type { MediaItem } from '@/types';
import { MediaGrid } from '@/components/shared';
import { EmptyState, BrandLoader } from '@/components/ui';
import { useAuth, useLanguage, useLocaleText } from '@/providers';
import { useAppDispatch, useAppSelector } from '@/store/hooks';
import { fetchContinueWatching, selectHomeContinueWatching } from '@/store/slices/homeSlice';
import { Bookmark, Clock, Receipt, Bell } from 'lucide-react';

export default function LibraryPage() {
  const tr = useLocaleText();
  const dispatch = useAppDispatch();
  const { user, isLoading: isAuthLoading } = useAuth();
  const { t } = useLanguage();
  const continueWatching = useAppSelector(selectHomeContinueWatching);
  const userId = user?.id ?? null;
  const [watchlistState, setWatchlistState] = useState<{ userId: string | number; items: MediaItem[] } | null>(null);
  const watchlist = watchlistState && String(watchlistState.userId) === String(userId) ? watchlistState.items : [];
  const loading = isAuthLoading || (userId !== null && (!watchlistState || String(watchlistState.userId) !== String(userId)));

  useEffect(() => {
    if (isAuthLoading || userId === null) return;
    void dispatch(fetchContinueWatching());
    let active = true;
    api
      .getWatchlist()
      .then((list) => {
        if (active) setWatchlistState({ userId, items: Array.isArray(list) ? list : [] });
      })
      .catch(() => {
        if (active) setWatchlistState({ userId, items: [] });
      });
    return () => {
      active = false;
    };
  }, [userId, isAuthLoading, dispatch]);

  if (isAuthLoading || loading) {
    return <BrandLoader fullScreen label={tr('Loading your library...')} />;
  }

  if (!user) {
    return (
      <div className="min-h-screen pt-28 px-4 text-center bg-[#090B0D]">
        <Bookmark className="w-12 h-12 text-[#E5B45F] mx-auto mb-4" />
        <h1 className="text-2xl font-bold text-[#F5F5F5] mb-2">{tr('My Library')}</h1>
        <p className="text-sm text-[#A7ADB8] mb-6 max-w-md mx-auto">
          {tr('Sign in to access your saved list, continue watching history, rentals, and reminders.')}
        </p>
        <Link
          href="/login?redirect=/library"
          className="inline-flex items-center justify-center px-6 py-3 min-h-[44px] rounded-lg bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] text-sm font-bold"
        >
          {t('sign_in', 'Sign In')}
        </Link>
      </div>
    );
  }

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 bg-[#090B0D] space-y-10">
      <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4 pb-5 border-b border-white/[0.08]">
        <div>
          <h1 className="text-2xl sm:text-4xl font-bold text-[#F5F5F5] tracking-tight">{tr('My Library')}</h1>
          <p className="text-xs sm:text-sm text-[#A7ADB8] mt-1">
            {tr('Your saved watchlist, active playback progress, and reminders')}
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <Link
            href="/coming-soon"
            className="inline-flex items-center gap-2 px-3.5 py-2 rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] text-xs font-medium text-[#F5F5F5]"
          >
            <Bell className="w-3.5 h-3.5 text-[#E5B45F]" />
            <span>{tr('Upcoming & Reminders')}</span>
          </Link>
          <Link
            href="/account/billing"
            className="inline-flex items-center gap-2 px-3.5 py-2 rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] text-xs font-medium text-[#F5F5F5]"
          >
            <Receipt className="w-3.5 h-3.5 text-[#E5B45F]" />
            <span>{t('billing_invoices', 'Billing & Purchases')}</span>
          </Link>
        </div>
      </div>

      {continueWatching.length > 0 && (
        <section className="space-y-4">
          <div className="flex items-center gap-2">
            <Clock className="w-5 h-5 text-[#E5B45F]" />
            <h2 className="text-xl font-bold text-[#F5F5F5]">{t('continue_watching', 'Continue Watching')}</h2>
          </div>
          <MediaGrid items={continueWatching} aspectRatio="backdrop" />
        </section>
      )}

      <section className="space-y-4">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2">
            <Bookmark className="w-5 h-5 text-[#E5B45F]" />
            <h2 className="text-xl font-bold text-[#F5F5F5]">{t('my_watchlist', 'My List')}</h2>
          </div>
          <Link href="/watchlist" className="text-xs text-[#A7ADB8] hover:text-[#E5B45F]">
            {tr('Open Full List')} &rsaquo;
          </Link>
        </div>

        <MediaGrid
          items={watchlist}
          aspectRatio="backdrop"
          emptyState={
            <EmptyState
              icon={<Bookmark className="w-10 h-10 text-[#777F89]" />}
              title={tr('Your list is empty')}
              description={tr('Save movies, series, and lectures to watch anytime.')}
            />
          }
        />
      </section>
    </div>
  );
}
