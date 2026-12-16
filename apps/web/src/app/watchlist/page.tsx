'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { api } from '@/lib/api';
import { MediaItem } from '@/types';
import { MediaGrid } from '@/components/shared';
import { EmptyState, BrandLoader } from '@/components/ui';
import { useAuth } from '@/context/AuthContext';
import { useLanguage } from '@/providers';
import { Heart, Plus } from 'lucide-react';

export default function WatchlistPage() {
  const { user, isLoading: isAuthLoading } = useAuth();
  const { t, isBangla } = useLanguage();
  const userId = user?.id ?? null;
  const [watchlist, setWatchlist] = useState<{ userId: string | number; items: MediaItem[] } | null>(null);
  const items = watchlist && String(watchlist.userId) === String(userId) ? watchlist.items : [];
  const isLoading = isAuthLoading || (userId !== null && (!watchlist || String(watchlist.userId) !== String(userId)));

  useEffect(() => {
    if (isAuthLoading || userId === null) return;
    let active = true;
    void api.getWatchlist()
      .then((data) => {
        if (active) setWatchlist({ userId, items: Array.isArray(data) ? data : [] });
      })
      .catch(() => {
        if (active) setWatchlist({ userId, items: [] });
      });

    return () => {
      active = false;
    };
  }, [userId, isAuthLoading]);

  if (isAuthLoading) {
    return <BrandLoader fullScreen label={t('loading_watchlist', 'Loading your watchlist...')} />;
  }

  if (!user) {
    return (
      <div className="min-h-screen pt-32 text-center text-[#F5F5F5] px-4 bg-[#090B0D]">
        <Heart className="w-12 h-12 text-[#E5B45F] mx-auto mb-4" />
        <h2 className="text-2xl font-bold mb-2">{t('signin_to_view_watchlist', 'Sign in to view your watchlist')}</h2>
        <p className="text-sm text-[#A7ADB8] mb-6 max-w-md mx-auto">{t('signin_watchlist_desc', 'Save movies and shows to watch later across all your devices.')}</p>
        <Link
          href="/login?redirect=/watchlist"
          className="inline-flex items-center justify-center bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] font-bold py-3 px-8 rounded-lg transition-colors cursor-pointer"
        >
          {t('sign_in', 'Sign In')}
        </Link>
      </div>
    );
  }

  const formattedCount = isBangla
    ? items.length.toString().replace(/\d/g, (d) => '০১২৩৪৫৬৭৮৯'[parseInt(d, 10)])
    : items.length.toString();

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 bg-[#090B0D]">
      <div className="flex items-center space-x-3 mb-8 border-b border-white/[0.08] pb-4">
        <Heart className="w-7 h-7 text-[#E5B45F] fill-current" />
        <div>
          <h1 className="text-2xl sm:text-3xl font-bold text-[#F5F5F5]">{t('my_watchlist', 'My Watchlist')}</h1>
          <p className="text-xs sm:text-sm text-gray-400">
            {formattedCount} {t('watchlist_count_suffix', 'titles saved for later viewing')}
          </p>
        </div>
      </div>

      <MediaGrid
        items={items}
        isLoading={isLoading}
        aspectRatio="backdrop"
        emptyState={
          <EmptyState
            title={t('watchlist_empty_title', 'Your watchlist is currently empty')}
            description={t('watchlist_empty_desc', 'Explore our curated collection and save titles to watch later.')}
            action={
              <Link
                href="/movies"
                className="inline-flex items-center space-x-2 bg-white/10 hover:bg-white/20 text-white text-xs font-bold px-5 py-2.5 rounded-full"
              >
                <Plus className="w-4 h-4" />
                <span>{t('discover_titles', 'Discover Titles')}</span>
              </Link>
            }
          />
        }
      />
    </div>
  );
}
