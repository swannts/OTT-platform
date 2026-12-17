'use client';

import React, { useState } from 'react';
import Link from 'next/link';
import Image from 'next/image';
import { ContentDetails, LocalizedGenre } from '@/types';
import { Play, Plus, Check, Star, Clock, Calendar, Crown } from 'lucide-react';
import { MediaRow, ReviewSection } from '@/components/shared';
import { useAuth } from '@/context/AuthContext';
import { useLanguage, useLocaleText } from '@/providers';
import { api } from '@/lib/api';
import { trackAnalyticsEvent } from '@/lib/analytics-telemetry';
import { getPremiumSummary } from '@/lib/premium';

interface MovieDetailSectionProps {
  initialMovie: ContentDetails;
}

export default function MovieDetailSection({ initialMovie }: MovieDetailSectionProps) {
  const { user, subscription } = useAuth();
  const { isPremium } = getPremiumSummary(user, subscription);
  const tr = useLocaleText();
  const { t, locale } = useLanguage();
  const [movie] = useState<ContentDetails>(initialMovie);
  const [inWatchlist, setInWatchlist] = useState<boolean>(initialMovie.is_watchlist || false);
  const [isUpdatingWatchlist, setIsUpdatingWatchlist] = useState(false);

  const displayName = locale === 'bn' ? (movie.name_bn || movie.name) : (movie.name_en || movie.name);
  const displayDescription = locale === 'bn' ? (movie.description_bn || movie.description) : (movie.description_en || movie.description);
  const genreItems: LocalizedGenre[] = movie.genre_items || (movie.genre_data || []).map((name) => ({ id: name, name, name_bn: name, name_en: name }));

  const backdropUrl =
    movie.banner_image ||
    movie.poster_image ||
    '';
  const watchUrl = `/watch/movie/${movie.id}`;

  const handleToggleWatchlist = async () => {
    if (!user) {
      setInWatchlist(!inWatchlist);
      return;
    }
    setIsUpdatingWatchlist(true);
    try {
      if (inWatchlist) {
        await api.removeWatchlist(movie.id);
        setInWatchlist(false);
      } else {
        await api.saveWatchlist(movie.id, 'movie');
        setInWatchlist(true);
        trackAnalyticsEvent({
          event_category: 'content',
          event_type: 'content_watchlisted',
          content_type: 'movie',
          content_id: movie.id,
        });
      }
    } catch (e) {
      console.error('Failed to toggle watchlist:', e);
      setInWatchlist(!inWatchlist);
    } finally {
      setIsUpdatingWatchlist(false);
    }
  };

  return (
    <div className="pb-4 select-none bg-[#090B0D] text-[#F5F5F5]">
      {/* Hero Backdrop Header */}
      <div className="tihd-media-scrim relative w-full min-h-[58vh] sm:min-h-[68vh] flex items-end overflow-hidden pt-20 pb-10 bg-[#090B0D]">
        {backdropUrl ? (
          <Image
            src={backdropUrl}
            alt={displayName}
            fill
            sizes="100vw"
            className="w-full h-full object-cover object-center"
          />
        ) : null}
        <div className="absolute inset-0 bg-gradient-to-t from-[#090B0D] via-[#090B0D]/55 to-transparent" />
        <div className="hidden sm:block absolute inset-0 bg-gradient-to-r from-[#090B0D]/95 via-[#090B0D]/70 to-transparent w-full md:w-3/5" />

        {/* Content Info */}
        <div className="relative tihd-container z-10">
          <div className="max-w-2xl space-y-4">
            <div className="flex flex-wrap items-center gap-2 text-xs font-semibold text-[#A7ADB8]">
              {movie.access === 'paid' && (
                isPremium ? (
                  <span className="inline-flex items-center gap-1.5 bg-[#E5B45F]/15 border border-[#E5B45F]/45 text-[#E5B45F] px-2.5 py-0.5 rounded font-bold uppercase tracking-wider text-[11px]">
                    <Crown className="w-3 h-3" />
                    <span>{tr('Included in VIP')}</span>
                  </span>
                ) : (
                  <span className="bg-[#E5B45F] text-[#090B0D] px-2.5 py-0.5 rounded font-bold uppercase tracking-wider text-[11px]">
                    {t('vip_required', 'VIP')}
                  </span>
                )
              )}
              {movie.access === 'pay-per-view' && (
                <span className="bg-[#171B20] border border-[#E5B45F]/50 text-[#E5B45F] px-2.5 py-0.5 rounded font-semibold uppercase tracking-wider text-[11px]">
                  {t('rent', 'Rent')}
                </span>
              )}
              {movie.imdb_rating && (
                <div className="flex items-center text-[#E5B45F] bg-[#171B20]/90 px-2 py-0.5 rounded border border-white/[0.08]">
                  <Star className="w-3.5 h-3.5 fill-current mr-1" />
                  <span>{movie.imdb_rating}</span>
                </div>
              )}
              {movie.release_year && (
                <div className="flex items-center text-[#A7ADB8]">
                  <Calendar className="w-3.5 h-3.5 mr-1" />
                  <span>{movie.release_year}</span>
                </div>
              )}
              {movie.duration && (
                <div className="flex items-center text-[#A7ADB8]">
                  <Clock className="w-3.5 h-3.5 mr-1" />
                  <span>{movie.duration}</span>
                </div>
              )}
            </div>

            <h1 className="text-3xl sm:text-5xl font-bold text-[#F5F5F5] tracking-tight leading-[1.1]">
              {displayName}
            </h1>

            {displayDescription && (
              <p className="text-sm sm:text-base text-[#A7ADB8] leading-relaxed line-clamp-3">
                {displayDescription}
              </p>
            )}

            <div className="flex flex-wrap items-center gap-3 pt-2">
              {movie.access === 'pay-per-view' && !movie.has_content_access ? (
                <Link
                  href={`/rent/movie/${movie.id}`}
                  className="inline-flex items-center gap-2 bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] font-bold px-6 py-3 min-h-[44px] rounded-lg transition-colors cursor-pointer text-sm"
                >
                  <Play className="w-4 h-4 fill-current" />
                  <span>{t('rent_to_watch', 'Rent to Watch')}</span>
                </Link>
              ) : (
                <Link
                  href={watchUrl}
                  className="inline-flex items-center gap-2 bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] font-bold px-6 py-3 min-h-[44px] rounded-lg transition-colors cursor-pointer text-sm"
                >
                  <Play className="w-4 h-4 fill-current" />
                  <span>{t('play_movie', 'Play Movie')}</span>
                </Link>
              )}

              <button
                type="button"
                onClick={handleToggleWatchlist}
                disabled={isUpdatingWatchlist}
                className="inline-flex items-center gap-2 bg-[#171B20] hover:bg-[#20252C] text-[#F5F5F5] px-5 py-3 min-h-[44px] rounded-lg border border-white/[0.12] transition-colors text-sm font-semibold cursor-pointer"
              >
                {inWatchlist ? (
                  <Check className="w-4 h-4 text-[#E5B45F]" />
                ) : (
                  <Plus className="w-4 h-4" />
                )}
                <span>{inWatchlist ? t('in_watchlist', 'In Watchlist') : t('add_to_watchlist', 'Add to Watchlist')}</span>
              </button>
            </div>
          </div>
        </div>
      </div>

      {/* Detail Sections */}
      <div className="tihd-container mt-8 space-y-12">
        {/* Storyline & Overview */}
        <div className="grid grid-cols-1 md:grid-cols-3 gap-8 bg-[#101318] border border-white/[0.08] p-6 sm:p-8 rounded-xl">
          <div className="md:col-span-2 space-y-3">
            <h2 className="text-lg font-bold text-[#F5F5F5] tracking-tight">{t('storyline', 'Storyline')}</h2>
            <p className="text-sm text-[#A7ADB8] leading-relaxed">{displayDescription}</p>
          </div>

          <div className="space-y-4 border-t md:border-t-0 md:border-l border-white/[0.08] md:pl-8 pt-4 md:pt-0">
            <div>
              <span className="text-xs text-[#777F89] block mb-1.5 uppercase font-semibold tracking-wider">{t('genres', 'Genres')}</span>
              <div className="flex flex-wrap gap-1.5">
                {genreItems.map((genre) => (
                  <Link
                    key={genre.id}
                    href={`/movies?genre=${encodeURIComponent(String(genre.id))}`}
                    className="bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] text-[#F5F5F5] text-xs px-2.5 py-1 rounded-md"
                  >
                    {locale === 'bn' ? genre.name_bn || genre.name : genre.name_en || genre.name}
                  </Link>
                ))}
              </div>
            </div>

            {movie.casts && movie.casts.length > 0 && (
              <div>
                <span className="text-xs text-[#777F89] block mb-1.5 uppercase font-semibold tracking-wider">
                  {t('cast', 'Cast')}
                </span>
                <div className="flex flex-wrap gap-x-2 gap-y-1 text-sm text-[#F5F5F5] font-medium">
                  {movie.casts.map((c, idx) => (
                    <span key={c.id || c.name}>
                      <Link href={`/cast/${c.id}`} className="hover:text-[#E5B45F] transition-colors">
                        {c.name}
                      </Link>
                      {idx < movie.casts!.length - 1 ? ',' : ''}
                    </span>
                  ))}
                </div>
              </div>
            )}
          </div>
        </div>

        {/* Viewer Reviews & Star Ratings */}
        <ReviewSection
          contentId={movie.id}
          contentType="movie"
          initialReviews={movie.reviews}
        />

        {/* More Like This / Recommended */}
        {movie.more_items && movie.more_items.length > 0 && (
          <MediaRow title={t('more_like_this', 'More Like This')} items={movie.more_items} aspectRatio="backdrop" />
        )}
      </div>
    </div>
  );
}
