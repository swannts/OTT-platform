'use client';

import React, { useEffect, useState, useRef, useCallback, useMemo } from 'react';
import { useAppDispatch, useAppSelector } from '@/store/hooks';
import {
  setInitialCursorData,
  fetchNextTvShowsCursor,
  selectTvShowsState,
} from '@/store/slices/tvShowsSlice';
import { MediaGrid } from '@/components/shared';
import { Tv, Loader2, CheckCircle2, RotateCcw } from 'lucide-react';
import { MediaItem } from '@/types';
import { EmptyState } from '@/components/ui';
import { useLocaleText } from '@/providers';

interface TvShowsSectionProps {
  initialShows: MediaItem[];
  initialCursor?: string | null;
  initialHasMore?: boolean;
}

export default function TvShowsSection({
  initialShows,
  initialCursor = null,
  initialHasMore = false,
}: TvShowsSectionProps) {
  const tr = useLocaleText();
  const dispatch = useAppDispatch();
  const {
    shows: reduxShows,
    cursor,
    hasMore,
    isLoading,
    isLoadingMore,
  } = useAppSelector(selectTvShowsState);
  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [sortBy, setSortBy] = useState<'default' | 'title' | 'rating'>('default');
  const sentinelRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    if (initialShows.length > 0) {
      dispatch(
        setInitialCursorData({
          shows: initialShows,
          nextCursor: initialCursor,
          hasMore: initialHasMore,
        })
      );
    }
  }, [dispatch, initialShows, initialCursor, initialHasMore]);

  useEffect(() => {
    const timer = setTimeout(() => {
      try {
        const genreParam = new URLSearchParams(window.location.search).get('genre');
        if (genreParam) setSelectedCategory(genreParam);
      } catch {
        // Ignore query parsing issues
      }
    }, 0);
    return () => clearTimeout(timer);
  }, []);

  const shows = useMemo(() => (reduxShows.length > 0 ? reduxShows : initialShows), [reduxShows, initialShows]);
  const currentCursor = cursor ?? initialCursor;
  const isMoreAvailable = hasMore ?? initialHasMore;
  const canLoadMore = isMoreAvailable && !isLoadingMore && !isLoading;

  const handleLoadMore = useCallback(() => {
    if (!canLoadMore) return;
    dispatch(fetchNextTvShowsCursor({ cursor: currentCursor, per_page: 12 }));
  }, [canLoadMore, dispatch, currentCursor]);

  useEffect(() => {
    const sentinel = sentinelRef.current;
    if (!sentinel || !canLoadMore) return;

    const observer = new IntersectionObserver(
      (entries) => {
        if (entries[0]?.isIntersecting) handleLoadMore();
      },
      { root: null, rootMargin: '350px', threshold: 0.1 }
    );

    observer.observe(sentinel);
    return () => observer.disconnect();
  }, [canLoadMore, handleLoadMore]);

  const availableGenres = useMemo(
    () => Array.from(new Set(shows.flatMap((show) => show.genre_data || []))).sort((a, b) => a.localeCompare(b)),
    [shows]
  );

  const filteredShows = useMemo(() => {
    const list =
      selectedCategory === 'all'
        ? shows
        : shows.filter((show) =>
            show.genre_data?.some((genre) => genre.toLowerCase() === selectedCategory.toLowerCase())
          );

    if (sortBy === 'title') return [...list].sort((a, b) => (a.name || '').localeCompare(b.name || ''));
    if (sortBy === 'rating') {
      return [...list].sort((a, b) => Number(b.imdb_rating || b.rating || 0) - Number(a.imdb_rating || a.rating || 0));
    }
    return list;
  }, [shows, selectedCategory, sortBy]);

  const categories = [
    { id: 'all', label: tr('All Series') },
    ...availableGenres.map((genre) => ({ id: genre, label: genre })),
  ];

  const hasActiveFilters = selectedCategory !== 'all' || sortBy !== 'default';

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 bg-[#090B0D]">
      <div className="mb-6 sm:mb-8 pb-5 border-b border-white/[0.08] space-y-4">
        <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
          <div>
            <h1 className="text-2xl sm:text-4xl font-bold text-[#F5F5F5] tracking-tight">
              {tr('TV Shows & Series')}
            </h1>
            <p className="text-xs sm:text-sm text-[#A7ADB8] mt-1">
              {filteredShows.length} {tr('series available')}
            </p>
          </div>

          <div className="flex items-center gap-2">
            <select
              value={sortBy}
              onChange={(e) => setSortBy(e.target.value as typeof sortBy)}
              aria-label={tr('Sort TV shows')}
              className="h-10 px-3 rounded-lg bg-[#171B20] border border-white/[0.08] text-xs font-medium text-[#F5F5F5]"
            >
              <option value="default">{tr('Featured Order')}</option>
              <option value="rating">{tr('Top Rated')}</option>
              <option value="title">{tr('Title A–Z')}</option>
            </select>

            {hasActiveFilters && (
              <button
                type="button"
                onClick={() => {
                  setSelectedCategory('all');
                  setSortBy('default');
                }}
                className="h-10 px-3 rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] text-xs font-medium text-[#A7ADB8] hover:text-[#E5B45F] inline-flex items-center gap-1.5 cursor-pointer"
              >
                <RotateCcw className="w-3.5 h-3.5" />
                <span>{tr('Reset')}</span>
              </button>
            )}
          </div>
        </div>

        <div className="flex items-center gap-2 overflow-x-auto no-scrollbar pb-1">
          {categories.map((cat) => {
            const isSelected = selectedCategory === cat.id;
            return (
              <button
                key={cat.id}
                type="button"
                onClick={() => setSelectedCategory(cat.id)}
                className={`px-3.5 py-2 min-h-[38px] rounded-lg text-xs font-semibold whitespace-nowrap transition-colors cursor-pointer ${
                  isSelected
                    ? 'bg-[#E5B45F] text-[#090B0D]'
                    : 'bg-[#171B20] hover:bg-[#20252C] text-[#A7ADB8] border border-white/[0.08]'
                }`}
              >
                {cat.label}
              </button>
            );
          })}
        </div>
      </div>

      <MediaGrid
        items={filteredShows}
        isLoading={isLoading}
        aspectRatio="poster"
        emptyState={
          <EmptyState
            icon={<Tv className="w-10 h-10 text-[#777F89]" />}
            title={tr('No series found in this category')}
            description={tr('Try selecting another category filter above.')}
          />
        }
      />

      <div className="mt-10 flex flex-col items-center justify-center min-h-[56px]">
        <div ref={sentinelRef} className="h-6 w-full pointer-events-none" />

        {isLoadingMore && (
          <div className="flex items-center gap-2.5 text-[#E5B45F] bg-[#171B20] border border-white/[0.08] px-5 py-2.5 rounded-lg">
            <Loader2 className="w-4 h-4 animate-spin" />
            <span className="text-xs font-semibold text-[#F5F5F5]">{tr('Loading more series...')}</span>
          </div>
        )}

        {!isMoreAvailable && shows.length > 0 && (
          <div className="flex items-center gap-2 text-xs text-[#777F89] bg-[#101318] border border-white/[0.08] px-4 py-2 rounded-lg">
            <CheckCircle2 className="w-3.5 h-3.5 text-[#E5B45F]" />
            <span>
              {shows.length} {tr('Series')}
            </span>
          </div>
        )}
      </div>
    </div>
  );
}
