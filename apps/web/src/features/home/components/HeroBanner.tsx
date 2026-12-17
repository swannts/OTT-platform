'use client';

import React, { useState, useEffect, useCallback, useRef, useSyncExternalStore } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { MediaItem } from '@/types';
import { useAppDispatch } from '@/store/hooks';
import { setActiveItem } from '@/store/slices/playerSlice';
import { api } from '@/lib/api';
import { Play, Plus, Check, Info, Volume2, VolumeX } from 'lucide-react';
import { SafeImage } from '@/components/ui';
import BrandLoader, { markAppBooted, getAppHasBooted } from '@/components/ui/BrandLoader';
import { useAuth, useLanguage, useLocaleText } from '@/providers';

const noopSubscribe = () => () => {};
let hasBootedHeroOnce = false;
const HERO_VIDEO_CACHE_NAME = 'tihd-hero-videos-v1';
const cachedVideoObjectUrls = new Map<string, string>();
const inFlightVideoCaches = new Set<string>();
function getPrefersReducedMotion(): boolean {
  try {
    return Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches);
  } catch {
    return false;
  }
}

function extractYouTubeId(url: string): string | null {
  try {
    const parsed = new URL(url);
    if (parsed.hostname.includes('youtu.be')) {
      return parsed.pathname.replace(/^\//, '').split('/')[0] || null;
    }
    if (parsed.hostname.includes('youtube.com')) {
      if (parsed.pathname.startsWith('/embed/')) {
        return parsed.pathname.split('/')[2] || null;
      }
      return parsed.searchParams.get('v');
    }
  } catch {
    // Ignore invalid URL
  }
  return null;
}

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
  const [isMuted, setIsMuted] = useState(true);
  const [videoReady, setVideoReady] = useState<Record<string, boolean>>({});
  const [videoFailed, setVideoFailed] = useState<Record<string, boolean>>({});
  const [heroBootReady, setHeroBootReady] = useState(() => hasBootedHeroOnce || getAppHasBooted());
  const [cachedUrls, setCachedUrls] = useState<Record<string, string>>(() =>
    Object.fromEntries(cachedVideoObjectUrls.entries())
  );
  const prefersReducedMotion = useSyncExternalStore(noopSubscribe, getPrefersReducedMotion, () => false);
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

  // Preload all hero slide artwork and clear the initial loader as soon as the first hero image is ready
  useEffect(() => {
    if (typeof window === 'undefined') return;
    slides.forEach((s, idx) => {
      const imgUrl = s.banner_image?.trim() || s.thumbnail_image?.trim() || s.poster_image?.trim();
      if (!imgUrl) {
        if (idx === 0) setHeroBootReady(true);
        return;
      }
      const img = new window.Image();
      if (idx === 0) {
        img.onload = () => setHeroBootReady(true);
        img.onerror = () => setHeroBootReady(true);
      }
      img.src = imgUrl;
      if (idx === 0 && img.complete) {
        setHeroBootReady(true);
      }
    });
    const fallbackTimer = window.setTimeout(() => {
      hasBootedHeroOnce = true;
      setHeroBootReady(true);
    }, 1000);
    return () => window.clearTimeout(fallbackTimer);
  }, [slides.length]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (heroBootReady) {
      hasBootedHeroOnce = true;
      markAppBooted();
    }
  }, [heroBootReady]);

  // Cache hero MP4 videos in Cache API + object URLs once initial load completes
  useEffect(() => {
    if (!heroBootReady || typeof window === 'undefined') return;
    let cancelled = false;

    const cacheHeroVideos = async () => {
      const urls = slides
        .map((s) => {
          const raw =
            (s as { trailer_url?: string; video_url_input?: string }).trailer_url?.trim() ||
            (s as { trailer_url?: string; video_url_input?: string }).video_url_input?.trim() ||
            '';
          return raw && !raw.includes('sample-playback.mp4') && !extractYouTubeId(raw) ? raw : '';
        })
        .filter(Boolean);

      for (const url of urls) {
        if (cancelled || cachedVideoObjectUrls.has(url) || inFlightVideoCaches.has(url)) continue;
        inFlightVideoCaches.add(url);
        try {
          let response: Response | undefined;
          if ('caches' in window) {
            const cache = await window.caches.open(HERO_VIDEO_CACHE_NAME);
            response = (await cache.match(url)) || undefined;
            if (!response) {
              const fetched = await fetch(url, { cache: 'force-cache' });
              if (fetched.ok) {
                await cache.put(url, fetched.clone());
                response = fetched;
              }
            }
          } else {
            const fetched = await fetch(url, { cache: 'force-cache' });
            if (fetched.ok) response = fetched;
          }

          if (response && !cancelled) {
            const blob = await response.blob();
            const objUrl = URL.createObjectURL(blob);
            cachedVideoObjectUrls.set(url, objUrl);
            setCachedUrls((prev) => (prev[url] === objUrl ? prev : { ...prev, [url]: objUrl }));
          }
        } catch {
          // Ignore cache errors; browser HTTP cache still handles playback
        } finally {
          inFlightVideoCaches.delete(url);
        }
      }
    };

    cacheHeroVideos();
    return () => {
      cancelled = true;
    };
  }, [heroBootReady, slides.length]); // eslint-disable-line react-hooks/exhaustive-deps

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
    <>
      {/* Full-Screen Theme-Aware Logo Loading Overlay until initial Hero banner/video is ready */}
      <div
        className={`tihd-fullscreen-loader fixed inset-0 z-[9999] flex items-center justify-center transition-opacity duration-500 ${
          heroBootReady ? 'opacity-0 pointer-events-none' : 'opacity-100'
        }`}
        aria-hidden={heroBootReady}
      >
        <BrandLoader />
      </div>

      <section
        className="tihd-media-scrim relative w-full h-[76vh] min-h-[500px] sm:h-[80vh] sm:min-h-[580px] lg:h-[84vh] lg:max-h-[820px] overflow-hidden select-none bg-[#090B0D]"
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
      {/* 1. Backdrop Artwork & Ambient Video Preview */}
      {slides.map((slide, idx) => {
        const isCurrent = idx === currentIndex;
        const desktopImg = slide.banner_image?.trim() || slide.thumbnail_image?.trim() || slide.poster_image?.trim() || '';
        const mobileImg = slide.poster_image?.trim() || desktopImg;
        const sKey = `${slide.type || 'movie'}:${slide.id ?? idx}`;
        const rawVideoUrl =
          (slide as { trailer_url?: string; video_url_input?: string }).trailer_url?.trim() ||
          (slide as { trailer_url?: string; video_url_input?: string }).video_url_input?.trim() ||
          '';
        const videoUrl = rawVideoUrl.includes('sample-playback.mp4') ? '' : rawVideoUrl;
        const hasPlayableVideo = Boolean(videoUrl && !prefersReducedMotion && !videoFailed[sKey]);
        const showVideo = Boolean(isCurrent && hasPlayableVideo);
        const preloadVideo = Boolean(!isCurrent && hasPlayableVideo && !extractYouTubeId(videoUrl));

        return (
          <div
            key={`hero-slide-${slide.banner_id ?? `${slide.type ?? 'movie'}-${slide.id ?? idx}`}`}
            className={`absolute inset-0 transition-opacity duration-700 ease-out ${
              isCurrent ? 'opacity-100 z-0' : 'opacity-0 -z-10 pointer-events-none'
            }`}
          >
            {desktopImg ? (
              <div className="absolute inset-0 z-0">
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
              </div>
            ) : null}

            {showVideo && (() => {
              const ytId = extractYouTubeId(videoUrl);
              if (ytId) {
                const embedSrc = `https://www.youtube.com/embed/${ytId}?autoplay=1&mute=${isMuted ? 1 : 0}&controls=0&loop=1&playlist=${ytId}&modestbranding=1&rel=0&showinfo=0&iv_load_policy=3&playsinline=1&disablekb=1`;
                return (
                  <div className="absolute inset-0 z-[5] overflow-hidden pointer-events-none select-none">
                    <iframe
                      key={`hero-yt-${sKey}-${isMuted ? 'm' : 'u'}`}
                      src={embedSrc}
                      title={slide.name || 'Featured video'}
                      allow="autoplay; encrypted-media"
                      referrerPolicy="strict-origin-when-cross-origin"
                      className="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-[177.78vh] min-w-full h-[56.25vw] min-h-full scale-[1.18] pointer-events-none border-0"
                      aria-hidden="true"
                    />
                  </div>
                );
              }

              return (
                <video
                  key={`hero-vid-${sKey}`}
                  ref={(el) => {
                    if (el && el.readyState >= 2) {
                      if (!videoReady[sKey]) {
                        setVideoReady((prev) => (prev[sKey] ? prev : { ...prev, [sKey]: true }));
                      }
                      if (isCurrent && !heroBootReady) setHeroBootReady(true);
                    }
                  }}
                  src={cachedUrls[videoUrl] || videoUrl}
                  poster={desktopImg || undefined}
                  autoPlay
                  muted={isMuted}
                  loop
                  playsInline
                  disablePictureInPicture
                  disableRemotePlayback
                  controlsList="nodownload noplaybackrate noremoteplayback"
                  preload="auto"
                  onLoadedData={() => {
                    setVideoReady((prev) => (prev[sKey] ? prev : { ...prev, [sKey]: true }));
                    if (isCurrent) setHeroBootReady(true);
                  }}
                  onCanPlay={() => {
                    setVideoReady((prev) => (prev[sKey] ? prev : { ...prev, [sKey]: true }));
                    if (isCurrent) setHeroBootReady(true);
                  }}
                  onPlaying={() => {
                    setVideoReady((prev) => (prev[sKey] ? prev : { ...prev, [sKey]: true }));
                    if (isCurrent) setHeroBootReady(true);
                  }}
                  onError={() => {
                    setVideoFailed((prev) => ({ ...prev, [sKey]: true }));
                    if (isCurrent) setHeroBootReady(true);
                  }}
                  className={`absolute inset-0 z-[5] w-full h-full object-cover object-center pointer-events-none select-none transition-opacity duration-700 ${
                    videoReady[sKey] ? 'opacity-100' : 'opacity-0'
                  }`}
                  aria-hidden="true"
                />
              );
            })()}

            {/* Preload inactive slide MP4s so switching slides is instant */}
            {preloadVideo && (
              <video
                src={videoUrl}
                preload="auto"
                muted
                playsInline
                className="hidden"
                aria-hidden="true"
              />
            )}
          </div>
        );
      })}

      {/* 2. Selective Dark Gradient Scrims */}
      <div className="absolute inset-0 z-10 pointer-events-none">
        <div className="absolute inset-0 bg-gradient-to-t from-[#090B0D] via-[#090B0D]/40 to-transparent" />
        <div className="hidden sm:block absolute inset-0 bg-gradient-to-r from-[#090B0D]/90 via-[#090B0D]/45 to-transparent w-4/5 lg:w-3/5" />
        <div className="absolute inset-x-0 top-0 h-32 bg-gradient-to-b from-[#090B0D]/75 to-transparent" />
      </div>

      {/* Top-Right Mute / Unmute Floating Pill */}
      {Boolean(
        ((current as { trailer_url?: string; video_url_input?: string }).trailer_url ||
          (current as { trailer_url?: string; video_url_input?: string }).video_url_input) &&
          !prefersReducedMotion &&
          !videoFailed[slideKey]
      ) && (
        <button
          type="button"
          onClick={() => setIsMuted((prev) => !prev)}
          className="absolute top-20 sm:top-24 right-4 sm:right-6 lg:right-[3.5vw] z-20 w-10 h-10 rounded-full bg-black/40 hover:bg-black/60 backdrop-blur-md text-white border border-white/20 flex items-center justify-center transition-colors cursor-pointer"
          aria-label={isMuted ? tr('Unmute preview') : tr('Mute preview')}
        >
          {isMuted ? <VolumeX className="w-4 h-4 text-white/80" /> : <Volume2 className="w-4 h-4 text-[#E5B45F]" />}
        </button>
      )}

      {/* 3. Editorial Hero Content + Shahid-style Bottom Row */}
      <div className="relative z-20 tihd-container h-full flex flex-col justify-end pb-8 sm:pb-12 lg:pb-14">
        <div className="flex flex-col md:flex-row md:items-end justify-between gap-6">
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

          {/* Actions: Pill Watch Now + Circular My List & Info */}
          <div className="flex flex-wrap items-center gap-3 pt-2">
            <Link
              href={watchUrl}
              onClick={() => dispatch(setActiveItem(current))}
              className="inline-flex items-center justify-center gap-2.5 bg-white hover:bg-[#F3EFE7] text-[#090B0D] font-bold text-sm px-7 py-3.5 min-h-[46px] rounded-full shadow-lg transition-colors cursor-pointer"
            >
              <Play className="w-4 h-4 fill-current" />
              <span>{t('hero_watch_now', 'Watch Now')}</span>
            </Link>

            <button
              type="button"
              onClick={handleToggleMyList}
              aria-label={isSaved ? tr('Remove from My List') : tr('Add to My List')}
              title={isSaved ? tr('In My List') : t('my_list', 'My List')}
              className="inline-flex items-center justify-center w-12 h-12 rounded-full bg-white/15 hover:bg-white/25 backdrop-blur-md border border-white/25 text-white transition-colors cursor-pointer"
            >
              {isSaved ? <Check className="w-5 h-5 text-[#E5B45F]" /> : <Plus className="w-5 h-5" />}
            </button>

            <Link
              href={detailUrl}
              aria-label={t('hero_more_info', 'More Info')}
              title={t('hero_more_info', 'More Info')}
              className="inline-flex items-center justify-center w-12 h-12 rounded-full bg-white/15 hover:bg-white/25 backdrop-blur-md border border-white/25 text-white/90 hover:text-white transition-colors"
            >
              <Info className="w-5 h-5" />
            </Link>
          </div>
          </div>

          {/* Bottom-Right Circular Story Slide Thumbnails */}
          {slides.length > 1 && (
            <div className="flex items-end gap-2.5 sm:gap-3 flex-shrink-0">
              {slides.slice(0, 6).map((slide, idx) => {
                const isCurrent = currentIndex === idx;
                const thumbImg =
                  slide.poster_image?.trim() || slide.thumbnail_image?.trim() || slide.banner_image?.trim() || '';
                return (
                  <button
                    key={`hero-circle-${slide.banner_id ?? `${slide.type ?? 'movie'}-${slide.id ?? idx}`}`}
                    type="button"
                    onClick={() => {
                      setIsPaused(true);
                      transitionToSlide(idx);
                    }}
                    aria-label={slide.name ? `Show ${slide.name}` : `Go to slide ${idx + 1}`}
                    className={`relative rounded-full overflow-hidden transition-all duration-300 cursor-pointer flex-shrink-0 ${
                      isCurrent
                        ? 'w-14 h-14 sm:w-16 sm:h-16 ring-2 ring-white shadow-xl scale-105 opacity-100'
                        : 'w-10 h-10 sm:w-12 sm:h-12 ring-1 ring-white/30 opacity-75 hover:opacity-100 hover:scale-105'
                    }`}
                  >
                    {thumbImg ? (
                      <SafeImage
                        src={thumbImg}
                        fallbackSrc={null}
                        alt={slide.name || `Slide ${idx + 1}`}
                        sizes="64px"
                        containerClassName="w-full h-full"
                        className="w-full h-full object-cover"
                      />
                    ) : (
                      <span className="w-full h-full bg-[#171B20] block" />
                    )}
                  </button>
                );
              })}
            </div>
          )}
        </div>
      </div>
    </section>
    </>
  );
}
