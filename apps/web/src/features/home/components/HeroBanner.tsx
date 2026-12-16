'use client';

import React, { useState, useEffect, useCallback, useRef } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { MediaItem } from '@/types';
import { useAppDispatch } from '@/store/hooks';
import { setActiveItem } from '@/store/slices/playerSlice';
import { api } from '@/lib/api';
import { Play, Plus, Check, Info, ChevronLeft, ChevronRight } from 'lucide-react';
import { SafeImage } from '@/components/ui';
import { useAuth, useLanguage, useLocaleText } from '@/providers';

interface HeroBannerProps {
  items: MediaItem[];
}

export default function HeroBanner({ items }: HeroBannerProps) {
  const tr = useLocaleText();
  const dispatch = useAppDispatch();
  const router = useRouter();
  const { user } = useAuth();
  const { t, locale } = useLanguage();
  const [currentIndex, setCurrentIndex] = useState(0);
  const [fadeState, setFadeState] = useState<'visible' | 'fading'>('visible');
  const [isPaused, setIsPaused] = useState(false);
  const [savedIds, setSavedIds] = useState<Record<string, boolean>>({});
  const fadeTimeoutRef = useRef<NodeJS.Timeout | null>(null);
  const touchStartX = useRef<number | null>(null);

  const seenSlideIds = new Set<string>();
  const slides = (items || []).filter((slide) => {
    if (slide.banner_id != null && String(slide.banner_id).trim()) {
      const identity = `banner:${slide.banner_id}`;
      if (seenSlideIds.has(identity)) return false;
      seenSlideIds.add(identity);
      return true;
    }

    const id = String(slide.id ?? '').trim();
    if (!id) return true;

    const identity = `${slide.type || 'movie'}:${id}`;
    if (seenSlideIds.has(identity)) return false;
    seenSlideIds.add(identity);
    return true;
  });

  const transitionToSlide = useCallback(
    (nextIdx: number) => {
      if (nextIdx === currentIndex) return;
      if (fadeTimeoutRef.current) clearTimeout(fadeTimeoutRef.current);

      setFadeState('fading');
      fadeTimeoutRef.current = setTimeout(() => {
        setCurrentIndex(nextIdx);
        setFadeState('visible');
      }, 220);
    },
    [currentIndex]
  );

  const handleNext = useCallback(() => {
    if (slides.length <= 1) return;
    setIsPaused(true);
    transitionToSlide((currentIndex + 1) % slides.length);
  }, [currentIndex, slides.length, transitionToSlide]);

  const handlePrev = useCallback(() => {
    if (slides.length <= 1) return;
    setIsPaused(true);
    transitionToSlide((currentIndex - 1 + slides.length) % slides.length);
  }, [currentIndex, slides.length, transitionToSlide]);

  useEffect(() => {
    return () => {
      if (fadeTimeoutRef.current) clearTimeout(fadeTimeoutRef.current);
    };
  }, []);

  useEffect(() => {
    if (slides.length <= 1 || isPaused) return;
    if (typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
      return;
    }
    const timer = setInterval(() => {
      transitionToSlide((currentIndex + 1) % slides.length);
    }, 8000);
    return () => clearInterval(timer);
  }, [slides.length, isPaused, currentIndex, transitionToSlide]);

  useEffect(() => {
    if (slides.length <= 1) return;
    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'ArrowLeft') handlePrev();
      if (e.key === 'ArrowRight') handleNext();
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [handlePrev, handleNext, slides.length]);

  if (slides.length === 0) return null;

  const current = slides[currentIndex] || slides[0];
  if (!current) return null;

  const isBn = locale === 'bn';
  const displayName = isBn
    ? current.name_bn || current.name || current.title || 'Untitled'
    : current.name_en || current.name || current.title || 'Untitled';

  const displayDescription = isBn
    ? current.description_bn || current.description
    : current.description_en || current.description;

  const type = current.type || 'movie';
  const watchUrl = `/watch/${type}/${current.id}`;
  const detailUrl = type === 'movie' ? `/movies/${current.id}` : `/tv-shows/${current.id}`;
  const slideKey = `${type}:${current.id}`;
  const isSaved = savedIds[slideKey] ?? Boolean(current.is_watchlist);

  const handleToggleMyList = async () => {
    if (!user) {
      router.push(`/login?redirect=${encodeURIComponent(detailUrl)}`);
      return;
    }
    try {
      if (isSaved) {
        await api.removeWatchlist(current.id);
        setSavedIds((prev) => ({ ...prev, [slideKey]: false }));
      } else {
        await api.saveWatchlist(current.id, type);
        setSavedIds((prev) => ({ ...prev, [slideKey]: true }));
      }
    } catch {
      // Preserve current state
    }
  };

  const genreLabel = Array.isArray(current.genre_data) && current.genre_data.length > 0 ? current.genre_data[0] : '';
  const kickerSuffix = current.access === 'paid'
    ? t('hero_exclusive', 'EXCLUSIVE')
    : type === 'tvshow'
      ? t('hero_series', 'SERIES')
      : t('hero_featured', 'FEATURED');

  return (
    <section
      className="relative w-full h-[70vh] min-h-[460px] sm:h-[74vh] sm:min-h-[540px] lg:h-[78vh] lg:max-h-[760px] overflow-hidden select-none bg-[#090B0D]"
      onMouseEnter={() => setIsPaused(true)}
      onMouseLeave={() => setIsPaused(false)}
      onTouchStart={(e) => {
        touchStartX.current = e.touches[0]?.clientX ?? null;
        setIsPaused(true);
      }}
      onTouchEnd={(e) => {
        if (touchStartX.current === null) return;
        const delta = (e.changedTouches[0]?.clientX ?? touchStartX.current) - touchStartX.current;
        if (Math.abs(delta) > 45) {
          if (delta < 0) handleNext();
          else handlePrev();
        }
        touchStartX.current = null;
      }}
    >
      {/* 1. Backdrop Artwork (prefers portrait poster on small mobile if available) */}
      {slides.map((slide, idx) => {
        const isCurrent = idx === currentIndex;
        const desktopImg = slide.banner_image?.trim() || slide.thumbnail_image?.trim() || slide.poster_image?.trim() || '';
        const mobileImg = slide.poster_image?.trim() || desktopImg;

        return (
          <div
            key={`hero-slide-${slide.banner_id ?? `${slide.type ?? 'movie'}-${slide.id ?? idx}`}`}
            className={`absolute inset-0 transition-opacity duration-700 ease-out ${
              isCurrent ? 'opacity-100 z-0' : 'opacity-0 -z-10 pointer-events-none'
            }`}
          >
            {desktopImg ? (
              <>
                <SafeImage
                  src={desktopImg}
                  fallbackSrc={null}
                  alt={slide.name || 'Featured title'}
                  blurhash={slide.blurhash}
                  priority={isCurrent}
                  showSkeleton={isCurrent}
                  containerClassName="hidden sm:block w-full h-full"
                  className="w-full h-full object-cover object-center"
                />
                <SafeImage
                  src={mobileImg}
                  fallbackSrc={null}
                  alt={slide.name || 'Featured title'}
                  blurhash={slide.blurhash}
                  priority={isCurrent}
                  showSkeleton={isCurrent}
                  containerClassName="sm:hidden w-full h-full"
                  className="w-full h-full object-cover object-center"
                />
              </>
            ) : null}
          </div>
        );
      })}

      {/* 2. Selective Dark Gradient Scrims */}
      <div className="absolute inset-0 z-10 pointer-events-none">
        <div className="absolute inset-0 bg-gradient-to-t from-[#090B0D] via-[#090B0D]/45 to-transparent" />
        <div className="hidden sm:block absolute inset-0 bg-gradient-to-r from-[#090B0D]/95 via-[#090B0D]/55 to-transparent w-4/5 lg:w-3/5" />
        <div className="absolute inset-x-0 top-0 h-28 bg-gradient-to-b from-[#090B0D]/80 to-transparent" />
      </div>

      {/* 3. Editorial Hero Content */}
      <div className="relative z-20 tihd-container h-full flex flex-col justify-end pb-10 sm:pb-12 lg:pb-14">
        <div
          className={`max-w-2xl space-y-3 sm:space-y-4 transition-all duration-200 ${
            fadeState === 'visible' ? 'opacity-100 translate-y-0' : 'opacity-0 translate-y-2'
          }`}
        >
          {/* Kicker */}
          <div className="flex items-center gap-2 text-xs font-bold tracking-[0.16em] uppercase">
            <span className="text-[#E5B45F]">tihd.tv</span>
            <span className="text-[#A7ADB8] font-semibold">{kickerSuffix}</span>
          </div>

          {/* Headline */}
          <h1 className="text-[28px] sm:text-5xl lg:text-[56px] font-bold text-[#F5F5F5] tracking-tight leading-[1.08]">
            {displayName}
            {(displayName.includes('মুহাম্মদ') || displayName.toLowerCase().includes('muhammad')) &&
              !displayName.includes('ﷺ') &&
              !displayName.includes('(সাঃ)') && (
                <span className="inline-block ml-2 text-xl sm:text-3xl text-[#E5B45F] font-normal align-middle">
                  ﷺ
                </span>
              )}
          </h1>

          {/* Metadata Strip */}
          <div className="flex flex-wrap items-center gap-2 sm:gap-2.5 text-xs sm:text-sm text-[#A7ADB8]">
            {current.content_rating && (
              <span className="px-1.5 py-0.5 rounded border border-white/25 text-[#F5F5F5] text-[11px] font-semibold">
                {current.content_rating}
              </span>
            )}
            {current.release_year && <span>{current.release_year}</span>}
            {genreLabel && (
              <>
                <span aria-hidden="true">•</span>
                <span>{genreLabel}</span>
              </>
            )}
            {current.duration && (
              <>
                <span aria-hidden="true">•</span>
                <span>{current.duration}</span>
              </>
            )}
            {(current.imdb_rating || current.rating) && (
              <>
                <span aria-hidden="true">•</span>
                <span className="text-[#E5B45F] font-semibold">★ {current.imdb_rating || current.rating}</span>
              </>
            )}
          </div>

          {/* Synopsis */}
          {displayDescription && (
            <p className="hidden sm:block text-sm sm:text-base text-[#A7ADB8] leading-relaxed max-w-xl line-clamp-3">
              {displayDescription}
            </p>
          )}

          {/* Actions */}
          <div className="flex flex-wrap items-center gap-3 pt-2">
            <Link
              href={watchUrl}
              onClick={() => dispatch(setActiveItem(current))}
              className="inline-flex items-center justify-center gap-2 bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] font-bold text-sm px-6 py-3 min-h-[44px] rounded-lg transition-colors cursor-pointer"
            >
              <Play className="w-4 h-4 fill-current" />
              <span>{t('hero_watch_now', 'Watch Now')}</span>
            </Link>

            <button
              type="button"
              onClick={handleToggleMyList}
              className="inline-flex items-center justify-center gap-2 bg-[#171B20]/90 hover:bg-[#20252C] border border-white/[0.14] text-[#F5F5F5] font-semibold text-sm px-5 py-3 min-h-[44px] rounded-lg transition-colors cursor-pointer"
            >
              {isSaved ? <Check className="w-4 h-4 text-[#E5B45F]" /> : <Plus className="w-4 h-4" />}
              <span>{isSaved ? tr('In My List') : t('my_list', 'My List')}</span>
            </button>

            <Link
              href={detailUrl}
              aria-label={t('hero_more_info', 'More Info')}
              className="inline-flex items-center justify-center w-11 h-11 rounded-lg bg-[#171B20]/80 hover:bg-[#20252C] border border-white/[0.12] text-[#A7ADB8] hover:text-[#F5F5F5] transition-colors"
            >
              <Info className="w-4 h-4" />
            </Link>
          </div>
        </div>

        {/* Bottom Pagination & Accessible Slide Controls */}
        {slides.length > 1 && (
          <div className="flex items-center justify-between w-full mt-6">
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={handlePrev}
                className="w-9 h-9 rounded-lg bg-[#171B20]/80 hover:bg-[#E5B45F] text-[#A7ADB8] hover:text-[#090B0D] border border-white/[0.12] flex items-center justify-center transition-colors cursor-pointer"
                aria-label={tr('Previous Slide')}
              >
                <ChevronLeft className="w-4 h-4" />
              </button>
              <button
                type="button"
                onClick={handleNext}
                className="w-9 h-9 rounded-lg bg-[#171B20]/80 hover:bg-[#E5B45F] text-[#A7ADB8] hover:text-[#090B0D] border border-white/[0.12] flex items-center justify-center transition-colors cursor-pointer"
                aria-label={tr('Next Slide')}
              >
                <ChevronRight className="w-4 h-4" />
              </button>
            </div>

            <div className="flex items-center gap-1.5">
              {slides.map((_, idx) => {
                const isCurrent = currentIndex === idx;
                return (
                  <button
                    key={`hero-dot-${idx}`}
                    type="button"
                    onClick={() => {
                      setIsPaused(true);
                      transitionToSlide(idx);
                    }}
                    className={`transition-all duration-300 rounded-full cursor-pointer ${
                      isCurrent ? 'w-6 h-1.5 bg-[#E5B45F]' : 'w-1.5 h-1.5 bg-white/30 hover:bg-white/60'
                    }`}
                    aria-label={`Go to slide ${idx + 1}`}
                  />
                );
              })}
            </div>
          </div>
        )}
      </div>
    </section>
  );
}
