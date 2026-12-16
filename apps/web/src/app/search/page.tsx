'use client';

import React, { useEffect, useState, Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { api } from '@/lib/api';
import { trackAnalyticsEvent } from '@/lib/analytics-telemetry';
import { MediaItem } from '@/types';
import { MediaGrid } from '@/components/shared';
import { EmptyState, BrandLoader } from '@/components/ui';
import { Search, X, Clock } from 'lucide-react';
import { useLocaleText } from '@/providers';

const RECENT_KEY = 'tihd_recent_searches';

function SearchPageContent() {
  const tr = useLocaleText();
  const router = useRouter();
  const searchParams = useSearchParams();
  const q = searchParams?.get('q') || '';

  const [query, setQuery] = useState(q);
  const [results, setResults] = useState<MediaItem[]>([]);
  const [recentSearches, setRecentSearches] = useState<string[]>([]);
  const [isLoading, setIsLoading] = useState(false);
  const [searchError, setSearchError] = useState<string | null>(null);

  useEffect(() => {
    const timer = setTimeout(() => {
      setQuery(q);
      try {
        const saved = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]');
        if (Array.isArray(saved)) setRecentSearches(saved.slice(0, 6));
      } catch {
        // Ignore storage failures
      }
    }, 0);
    return () => clearTimeout(timer);
  }, [q]);

  useEffect(() => {
    if (!q.trim()) return;
    let active = true;
    const timer = setTimeout(async () => {
      setIsLoading(true);
      setSearchError(null);
      try {
        const raw = (await api.search(q)) as unknown as Record<string, unknown>;
        const normalizeBucket = (bucket: unknown, fallbackType: string): MediaItem[] =>
          Array.isArray(bucket)
            ? (bucket as MediaItem[]).map((item) => ({
                ...item,
                type: item.type || fallbackType,
              }))
            : [];

        const list: MediaItem[] = Array.isArray(raw)
          ? (raw as MediaItem[])
          : Array.isArray(raw?.data)
            ? (raw.data as MediaItem[])
            : [
                ...normalizeBucket(raw?.movieList, 'movie'),
                ...normalizeBucket(raw?.tvshowList, 'tvshow'),
                ...normalizeBucket(raw?.videoList, 'video'),
                ...normalizeBucket(raw?.episodeList, 'episode'),
                ...normalizeBucket(raw?.movies, 'movie'),
                ...normalizeBucket(raw?.tvshows, 'tvshow'),
                ...normalizeBucket(raw?.videos, 'video'),
              ];

        if (!active) return;
        setResults(list);
        try {
          const prev = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]');
          const base = Array.isArray(prev) ? prev : [];
          const next = [q.trim(), ...base.filter((r: string) => r !== q.trim())].slice(0, 6);
          setRecentSearches(next);
          localStorage.setItem(RECENT_KEY, JSON.stringify(next));
        } catch {
          // Ignore storage failures
        }
        trackAnalyticsEvent({
          event_category: 'search',
          event_type: 'search_performed',
          search_query: q.trim(),
          search_results_count: list.length,
        });
      } catch (err: unknown) {
        if (!active) return;
        setResults([]);
        setSearchError(err instanceof Error ? err.message : 'Unable to complete search right now.');
      } finally {
        if (active) setIsLoading(false);
      }
    }, 0);

    return () => {
      active = false;
      clearTimeout(timer);
    };
  }, [q]);

  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault();
    if (query.trim()) {
      router.push(`/search?q=${encodeURIComponent(query.trim())}`);
    }
  };

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24">
      <div className="max-w-3xl mx-auto mb-8">
        <form onSubmit={handleSearch} className="flex items-center gap-2">
          <div className="relative flex-1">
            <input
              type="text"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              placeholder={tr('Search titles, actors, genres...')}
              className="w-full bg-[#171B20] border border-white/[0.12] focus:border-[#E5B45F] rounded-lg px-4 py-3 pl-11 pr-10 text-[#F5F5F5] placeholder-[#777F89] text-sm sm:text-base"
            />
            <Search className="w-4 h-4 sm:w-5 sm:h-5 text-[#A7ADB8] absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" />
            {query && (
              <button
                type="button"
                onClick={() => {
                  setQuery('');
                  if (q) router.push('/search');
                }}
                aria-label={tr('Clear search')}
                className="absolute right-3 top-1/2 -translate-y-1/2 text-[#A7ADB8] hover:text-[#F5F5F5]"
              >
                <X className="w-4 h-4" />
              </button>
            )}
          </div>
          <button
            type="button"
            onClick={() => router.back()}
            className="sm:hidden px-3 py-3 text-xs font-medium text-[#A7ADB8] hover:text-[#F5F5F5]"
          >
            {tr('Cancel')}
          </button>
        </form>

        {!q && recentSearches.length > 0 && (
          <div className="mt-4 flex flex-wrap items-center gap-2">
            <span className="text-xs text-[#777F89] flex items-center gap-1 mr-1">
              <Clock className="w-3.5 h-3.5" />
              {tr('Recent')}:
            </span>
            {recentSearches.map((term) => (
              <button
                key={term}
                type="button"
                onClick={() => router.push(`/search?q=${encodeURIComponent(term)}`)}
                className="px-3 py-1.5 rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] text-xs text-[#A7ADB8] hover:text-[#F5F5F5]"
              >
                {term}
              </button>
            ))}
          </div>
        )}
      </div>

      <div>
        <h1 className="text-xl sm:text-2xl font-bold text-[#F5F5F5] mb-6">
          {q ? `${tr('Search results for')} "${q}"` : tr('Search TIHD catalog')}
        </h1>

        {searchError ? (
          <div
            data-testid="search-error"
            className="p-4 rounded-xl border border-[#EF4444]/30 bg-[#EF4444]/10 text-red-300 text-sm text-center max-w-xl mx-auto"
          >
            {searchError}
          </div>
        ) : (
          <MediaGrid
            items={results}
            isLoading={isLoading}
            aspectRatio="backdrop"
            emptyState={
              q ? (
                <EmptyState
                  icon={<Search className="w-10 h-10 text-[#777F89]" />}
                  title={`No results found for "${q}"`}
                  description={tr('Try searching with different keywords, themes, or historical topics.')}
                />
              ) : null
            }
          />
        )}
      </div>
    </div>
  );
}

export default function SearchPage() {
  const tr = useLocaleText();
  return (
    <Suspense fallback={<BrandLoader fullScreen label={tr('Loading search...')} />}>
      <SearchPageContent />
    </Suspense>
  );
}
