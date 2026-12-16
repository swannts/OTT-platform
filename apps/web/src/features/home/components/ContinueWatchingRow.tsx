'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { Play, X, Film } from 'lucide-react';
import { useAuth, useLanguage, useLocaleText } from '@/providers';
import { useAppDispatch, useAppSelector } from '@/store/hooks';
import { fetchContinueWatching, selectHomeContinueWatching } from '@/store/slices/homeSlice';
import { setActiveItem } from '@/store/slices/playerSlice';
import { api } from '@/lib/api';
import { SafeImage } from '@/components/ui';
import type { MediaItem } from '@/types';

function parseSeconds(val: unknown): number | null {
  if (typeof val === 'number' && Number.isFinite(val) && val >= 0) return val;
  if (typeof val === 'string' && val.trim()) {
    if (/^\d+$/.test(val.trim())) return Number(val.trim());
    const parts = val.trim().split(':').map(Number);
    if (parts.every((n) => Number.isFinite(n))) {
      if (parts.length === 3) return parts[0] * 3600 + parts[1] * 60 + parts[2];
      if (parts.length === 2) return parts[0] * 60 + parts[1];
    }
  }
  return null;
}

export default function ContinueWatchingRow() {
  const dispatch = useAppDispatch();
  const { user } = useAuth();
  const { t, locale } = useLanguage();
  const tr = useLocaleText();
  const items = useAppSelector(selectHomeContinueWatching);
  const [dismissedIds, setDismissedIds] = useState<Set<string>>(new Set());

  useEffect(() => {
    if (user) void dispatch(fetchContinueWatching());
  }, [dispatch, user]);

  const visibleItems = items.filter((item) => !dismissedIds.has(String(item.id)));
  if (!user || visibleItems.length === 0) return null;

  const handleRemove = async (e: React.MouseEvent, id: string | number) => {
    e.preventDefault();
    e.stopPropagation();
    setDismissedIds((prev) => new Set(prev).add(String(id)));
    try {
      await api.deleteContinueWatching(id);
      void dispatch(fetchContinueWatching());
    } catch {
      // Keep UI responsive
    }
  };

  return (
    <section className="w-full space-y-3 sm:space-y-4">
      <div className="flex items-center justify-between">
        <h2 className="text-lg sm:text-[22px] font-bold text-[#F5F5F5] tracking-tight">
          {t('continue_watching', 'Continue Watching')}
        </h2>
        <Link href="/library" className="text-xs sm:text-sm text-[#A7ADB8] hover:text-[#E5B45F] font-medium">
          {t('see_all', 'See All')} &rsaquo;
        </Link>
      </div>

      <div className="flex lg:grid lg:grid-cols-3 gap-3 sm:gap-4 overflow-x-auto no-scrollbar snap-x snap-mandatory pb-1">
        {visibleItems.slice(0, 6).map((item: MediaItem) => {
          const type = item.type || 'movie';
          const watchUrl = `/watch/${type}/${item.id}`;
          const title = locale === 'bn' ? item.name_bn || item.name || item.title : item.name_en || item.name || item.title;
          const img = item.thumbnail_image || item.banner_image || item.poster_image || '';
          const watchedSec = parseSeconds((item as MediaItem & { watched_time?: unknown }).watched_time);
          const totalSec = parseSeconds((item as MediaItem & { total_time?: unknown }).total_time || item.duration);
          const progressPct =
            watchedSec !== null && totalSec !== null && totalSec > 0
              ? Math.min(98, Math.max(4, Math.round((watchedSec / totalSec) * 100)))
              : null;
          const remainingMin =
            watchedSec !== null && totalSec !== null && totalSec > watchedSec
              ? Math.max(1, Math.round((totalSec - watchedSec) / 60))
              : null;

          return (
            <div
              key={`cw-${item.id}`}
              className="group relative flex-none w-[290px] sm:w-[340px] lg:w-auto snap-start rounded-lg overflow-hidden bg-[#171B20] border border-white/[0.08] hover:border-[#E5B45F]/50 transition-colors flex"
            >
              <Link
                href={watchUrl}
                onClick={() => dispatch(setActiveItem(item))}
                className="relative w-32 sm:w-40 flex-shrink-0 aspect-video bg-[#101318] overflow-hidden"
              >
                {img ? (
                  <SafeImage src={img} alt={title || ''} className="w-full h-full object-cover" />
                ) : (
                  <div className="w-full h-full flex items-center justify-center text-[#777F89]">
                    <Film className="w-6 h-6" />
                  </div>
                )}
                <div className="absolute inset-0 bg-black/25 flex items-center justify-center">
                  <span className="w-9 h-9 rounded-full bg-[#090B0D]/80 border border-white/25 text-[#F5F5F5] group-hover:bg-[#E5B45F] group-hover:text-[#090B0D] flex items-center justify-center transition-colors">
                    <Play className="w-4 h-4 fill-current ml-0.5" />
                  </span>
                </div>
              </Link>

              <div className="flex-1 min-w-0 p-3 flex flex-col justify-between">
                <div className="flex items-start justify-between gap-2">
                  <Link
                    href={watchUrl}
                    onClick={() => dispatch(setActiveItem(item))}
                    className="min-w-0 flex-1"
                  >
                    <h3 className="text-xs sm:text-sm font-semibold text-[#F5F5F5] group-hover:text-[#E5B45F] truncate">
                      {title}
                    </h3>
                    <p className="text-[11px] text-[#A7ADB8] truncate mt-0.5 capitalize">{type}</p>
                  </Link>
                  <button
                    type="button"
                    onClick={(e) => handleRemove(e, item.id)}
                    aria-label={tr('Remove from Continue Watching')}
                    className="text-[#777F89] hover:text-[#F5F5F5] p-1 -mr-1 -mt-1 rounded cursor-pointer"
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                </div>

                {progressPct !== null && (
                  <div className="mt-2 space-y-1">
                    <div className="w-full h-1 rounded-full bg-white/10 overflow-hidden">
                      <div className="h-full bg-[#E5B45F] rounded-full" style={{ width: `${progressPct}%` }} />
                    </div>
                    {remainingMin !== null && (
                      <p className="text-[11px] text-[#777F89] text-right">{remainingMin} {tr('min left')}</p>
                    )}
                  </div>
                )}
              </div>
            </div>
          );
        })}
      </div>
    </section>
  );
}
