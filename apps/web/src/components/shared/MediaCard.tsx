'use client';

import React, { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { MediaItem } from '@/types';
import { useAppDispatch } from '@/store/hooks';
import { setActiveItem } from '@/store/slices/playerSlice';
import { api } from '@/lib/api';
import { useAuth, useLanguage, useLocaleText } from '@/providers';
import { Play, Plus, Check, Film, Crown } from 'lucide-react';
import { SafeImage, Badge } from '@/components/ui';
import { DEFAULT_FALLBACK_IMAGE } from '@/constants';
import { getPremiumSummary } from '@/lib/premium';

interface MediaCardProps {
  item: MediaItem;
  rank?: number;
  aspectRatio?: 'poster' | 'backdrop';
  layout?: 'grid' | 'carousel';
}

export default function MediaCard({
  item,
  rank,
  aspectRatio = 'backdrop',
  layout = 'grid',
}: MediaCardProps) {
  const tr = useLocaleText();
  const dispatch = useAppDispatch();
  const router = useRouter();
  const { user, subscription } = useAuth();
  const { isPremium } = getPremiumSummary(user, subscription);
  const { locale } = useLanguage();
  const [inWatchlist, setInWatchlist] = useState(Boolean(item.is_watchlist));
  const [savingWatchlist, setSavingWatchlist] = useState(false);

  const displayName =
    locale === 'bn'
      ? item.name_bn || item.name || item.title || 'Untitled'
      : item.name_en || item.name || item.title || 'Untitled';

  const rawImage =
    aspectRatio === 'poster'
      ? (item.poster_image && item.poster_image.trim()) ||
        (item.poster_url && item.poster_url.trim()) ||
        (item.thumbnail_image && item.thumbnail_image.trim()) ||
        (item.banner_image && item.banner_image.trim()) ||
        DEFAULT_FALLBACK_IMAGE
      : (item.thumbnail_image && item.thumbnail_image.trim()) ||
        (item.banner_image && item.banner_image.trim()) ||
        (item.poster_image && item.poster_image.trim()) ||
        (item.poster_url && item.poster_url.trim()) ||
        DEFAULT_FALLBACK_IMAGE;

  const type = item.type || 'movie';
  const watchUrl = `/watch/${type}/${item.id}`;
  const detailUrl =
    type === 'movie'
      ? `/movies/${item.id}`
      : type === 'tvshow'
        ? `/tv-shows/${item.id}`
        : watchUrl;

  const subtitle =
    type === 'tvshow'
      ? (item.genre_data?.[0] || tr('Series'))
      : item.duration || (item.release_year ? String(item.release_year) : item.genre_data?.[0] || '');

  const isCarousel = layout === 'carousel';
  const widthClass = isCarousel
    ? aspectRatio === 'poster'
      ? 'w-[148px] sm:w-[176px] md:w-[196px] lg:w-[210px]'
      : 'w-[228px] sm:w-[264px] md:w-[288px]'
    : 'w-full';
  const ratioClass = aspectRatio === 'poster' ? 'aspect-[2/3]' : 'aspect-video';

  const handleToggleWatchlist = async (e: React.MouseEvent) => {
    e.preventDefault();
    e.stopPropagation();
    if (!user) {
      router.push(`/login?redirect=${encodeURIComponent(detailUrl)}`);
      return;
    }
    if (savingWatchlist) return;
    setSavingWatchlist(true);
    try {
      if (inWatchlist) {
        await api.removeWatchlist(item.id);
        setInWatchlist(false);
      } else {
        await api.saveWatchlist(item.id, type);
        setInWatchlist(true);
      }
    } catch {
      // Preserve current state on API failure
    } finally {
      setSavingWatchlist(false);
    }
  };

  return (
    <div
      className={`group/card relative transition-transform duration-200 ease-out hover:-translate-y-1 hover:z-20 select-none min-w-0 ${widthClass} ${
        isCarousel ? 'flex-none snap-start' : ''
      }`}
    >
      <div
        className={`tihd-media-scrim tihd-card-media-box relative w-full min-w-0 overflow-hidden bg-[#171B20] border border-white/[0.08] group-hover/card:border-[#E5B45F]/50 rounded-lg transition-colors duration-200 ${ratioClass}`}
      >
        <Link
          href={detailUrl}
          className="absolute inset-0 z-20 cursor-pointer rounded-lg"
          aria-label={`View details for ${displayName}`}
        />

        {rank !== undefined && (
          <div className="pointer-events-none absolute top-2 left-2 z-25 px-2 py-0.5 rounded bg-[#E5B45F] text-[#090B0D] font-bold text-xs">
            #{rank}
          </div>
        )}

        {item.access === 'paid' && (
          <div className="pointer-events-none absolute top-2 right-2 z-25">
            {isPremium ? (
              <Badge className="bg-[#171B20]/90 text-[#E5B45F] border border-[#E5B45F]/40 font-semibold inline-flex items-center gap-1">
                <Crown className="w-3 h-3" />
                <span>{tr('Included')}</span>
              </Badge>
            ) : (
              <Badge variant="vip" />
            )}
          </div>
        )}
        {item.access === 'pay-per-view' && (
          <div className="pointer-events-none absolute top-2 right-2 z-25">
            <Badge className="bg-[#20252C]/95 text-[#E5B45F] border border-[#E5B45F]/40 font-semibold">
              {tr('Rent')}
            </Badge>
          </div>
        )}

        {rawImage ? (
          <SafeImage
            src={rawImage}
            alt={displayName}
            fallbackSrc={DEFAULT_FALLBACK_IMAGE}
            blurhash={item.blurhash}
            sizes="(max-width: 640px) 50vw, (max-width: 1024px) 28vw, 320px"
            containerClassName="pointer-events-none w-full h-full"
            className="w-full h-full object-cover transition-transform duration-300 ease-out group-hover/card:scale-105 pointer-events-none"
          />
        ) : (
          <div className="w-full h-full flex items-center justify-center bg-[#171B20] text-[#777F89]" aria-hidden="true">
            <Film className="w-8 h-8" />
          </div>
        )}

        <div className="tihd-card-overlay-scrim pointer-events-none absolute inset-0 bg-gradient-to-t from-[#090B0D]/95 via-[#090B0D]/30 to-transparent z-10" />

        {/* Desktop Hover Contextual Actions */}
        <div className="hidden md:flex items-center gap-2 absolute top-2 left-2 z-30 opacity-0 group-hover/card:opacity-100 transition-opacity duration-200 pointer-events-none">
          {rank === undefined && (
            <button
              type="button"
              onClick={(e) => {
                e.stopPropagation();
                e.preventDefault();
                dispatch(setActiveItem(item));
                router.push(watchUrl);
              }}
              className="pointer-events-auto w-9 h-9 rounded-lg bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] flex items-center justify-center shadow-lg cursor-pointer"
              aria-label={`Play ${displayName}`}
            >
              <Play className="w-4 h-4 fill-current ml-0.5" />
            </button>
          )}
          <button
            type="button"
            onClick={handleToggleWatchlist}
            disabled={savingWatchlist}
            className="pointer-events-auto w-9 h-9 rounded-lg bg-[#090B0D]/85 hover:bg-[#20252C] border border-white/15 text-[#F5F5F5] flex items-center justify-center shadow-lg cursor-pointer"
            aria-label={inWatchlist ? tr('Remove from My List') : tr('Add to My List')}
          >
            {inWatchlist ? <Check className="w-4 h-4 text-[#E5B45F]" /> : <Plus className="w-4 h-4" />}
          </button>
        </div>

        {/* Clean Title & Minimal Metadata (overlaid in dark mode) */}
        <div className="tihd-card-overlay-meta pointer-events-none absolute bottom-0 left-0 right-0 p-3 z-25 min-w-0">
          <h3
            className="text-sm sm:text-[15px] font-semibold text-[#F5F5F5] group-hover/card:text-[#E5B45F] transition-colors truncate"
            title={displayName}
          >
            {displayName}
          </h3>
          {(subtitle || item.imdb_rating || item.rating) && (
            <div className="flex items-center justify-between gap-2 mt-0.5 text-[11px] sm:text-xs text-[#A7ADB8]">
              <span className="truncate">{subtitle}</span>
              {(item.imdb_rating || item.rating) && (
                <span className="text-[#E5B45F] font-semibold flex-shrink-0">
                  ★ {item.imdb_rating || item.rating}
                </span>
              )}
            </div>
          )}
        </div>
      </div>

      {/* Light Mode: Clean Title & Metadata Below Poster */}
      <Link href={detailUrl} className="tihd-card-below-meta pt-2.5 px-0.5 min-w-0 block">
        <h3
          className="text-sm font-semibold text-[#F5F5F5] group-hover/card:text-[#E5B45F] transition-colors truncate"
          title={displayName}
        >
          {displayName}
        </h3>
        {(subtitle || item.imdb_rating || item.rating) && (
          <div className="flex items-center justify-between gap-2 mt-0.5 text-xs text-[#A7ADB8]">
            <span className="truncate">{subtitle}</span>
            {(item.imdb_rating || item.rating) && (
              <span className="text-[#E5B45F] font-semibold flex-shrink-0">
                ★ {item.imdb_rating || item.rating}
              </span>
            )}
          </div>
        )}
      </Link>
    </div>
  );
}
