'use client';

import React, { useEffect, useMemo, useState } from 'react';
import { useAppDispatch, useAppSelector } from '@/store/hooks';
import { setInitialMovies, selectMoviesState } from '@/store/slices/moviesSlice';
import { MediaGrid } from '@/components/shared';
import { Film, RotateCcw } from 'lucide-react';
import { MediaItem } from '@/types';
import { EmptyState } from '@/components/ui';
import { useLanguage, useLocaleText } from '@/providers';

interface MoviesSectionProps {
  initialMovies: MediaItem[];
}

export default function MoviesSection({ initialMovies }: MoviesSectionProps) {
  const tr = useLocaleText();
  const { locale } = useLanguage();
  const dispatch = useAppDispatch();
  const { movies: reduxMovies, isLoading } = useAppSelector(selectMoviesState);
  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [selectedLanguage, setSelectedLanguage] = useState<string>('all');
  const [sortBy, setSortBy] = useState<'default' | 'title' | 'rating' | 'latest'>('default');

  useEffect(() => {
    if (initialMovies.length > 0) {
      dispatch(setInitialMovies(initialMovies));
    }
  }, [dispatch, initialMovies]);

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

  const movies = useMemo(() => (reduxMovies.length > 0 ? reduxMovies : initialMovies), [reduxMovies, initialMovies]);

  const categories = useMemo(() => {
    const genreMap = new Map<string, string>();
    movies.forEach((m) => {
      const genreItems = (m as MediaItem & { genre_items?: Array<{ id?: string | number; name?: string; name_en?: string; name_bn?: string }> }).genre_items;
      (genreItems || []).forEach((g) => {
        const key = String(g.id ?? g.name ?? '').trim();
        const label = String((locale === 'bn' ? g.name_bn || g.name : g.name_en || g.name) || key).trim();
        if (key && label && !genreMap.has(key)) genreMap.set(key, label);
      });
      if ((!genreItems || genreItems.length === 0) && Array.isArray(m.genre_data)) {
        m.genre_data.forEach((g) => {
          const label = String(g || '').trim();
          if (label && !genreMap.has(label)) genreMap.set(label, label);
        });
      }
    });
    return [{ id: 'all', label: tr('All Movies') }, ...Array.from(genreMap.entries()).map(([id, label]) => ({ id, label }))];
  }, [movies, locale, tr]);

  const languages = useMemo(() => {
    const langs = Array.from(
      new Set(movies.map((m) => String(m.language || '').trim()).filter(Boolean))
    ).sort((a, b) => a.localeCompare(b));
    return langs;
  }, [movies]);

  const filteredMovies = useMemo(() => {
    const list = movies.filter((movie) => {
      if (selectedCategory !== 'all') {
        const genreItems = (movie as MediaItem & { genre_items?: Array<{ id?: string | number; name?: string }> }).genre_items;
        const itemMatch = (genreItems || []).some(
          (g) =>
            String(g.id ?? '') === selectedCategory ||
            String(g.name ?? '').toLowerCase() === selectedCategory.toLowerCase()
        );
        const dataMatch =
          Array.isArray(movie.genre_data) &&
          movie.genre_data.some((g) => String(g).toLowerCase() === selectedCategory.toLowerCase());
        if (!itemMatch && !dataMatch) return false;
      }
      if (selectedLanguage !== 'all') {
        if (String(movie.language || '').toLowerCase() !== selectedLanguage.toLowerCase()) return false;
      }
      return true;
    });

    if (sortBy === 'title') {
      return [...list].sort((a, b) => (a.name || '').localeCompare(b.name || ''));
    }
    if (sortBy === 'rating') {
      return [...list].sort((a, b) => Number(b.imdb_rating || b.rating || 0) - Number(a.imdb_rating || a.rating || 0));
    }
    if (sortBy === 'latest') {
      return [...list].sort((a, b) => Number(b.release_year || 0) - Number(a.release_year || 0));
    }
    return list;
  }, [movies, selectedCategory, selectedLanguage, sortBy]);

  const hasActiveFilters = selectedCategory !== 'all' || selectedLanguage !== 'all' || sortBy !== 'default';

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 bg-[#090B0D]">
      <div className="mb-6 sm:mb-8 pb-5 border-b border-white/[0.08] space-y-4">
        <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
          <div>
            <h1 className="text-2xl sm:text-4xl font-bold text-[#F5F5F5] tracking-tight">
              {tr('Movies & Documentaries')}
            </h1>
            <p className="text-xs sm:text-sm text-[#A7ADB8] mt-1">
              {filteredMovies.length} {tr('titles available')}
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            {languages.length > 0 && (
              <select
                value={selectedLanguage}
                onChange={(e) => setSelectedLanguage(e.target.value)}
                aria-label={tr('Filter by language')}
                className="h-10 px-3 rounded-lg bg-[#171B20] border border-white/[0.08] text-xs font-medium text-[#F5F5F5]"
              >
                <option value="all">{tr('All Languages')}</option>
                {languages.map((lang) => (
                  <option key={lang} value={lang}>
                    {lang}
                  </option>
                ))}
              </select>
            )}

            <select
              value={sortBy}
              onChange={(e) => setSortBy(e.target.value as typeof sortBy)}
              aria-label={tr('Sort movies')}
              className="h-10 px-3 rounded-lg bg-[#171B20] border border-white/[0.08] text-xs font-medium text-[#F5F5F5]"
            >
              <option value="default">{tr('Featured Order')}</option>
              <option value="latest">{tr('Newest First')}</option>
              <option value="rating">{tr('Top Rated')}</option>
              <option value="title">{tr('Title A–Z')}</option>
            </select>

            {hasActiveFilters && (
              <button
                type="button"
                onClick={() => {
                  setSelectedCategory('all');
                  setSelectedLanguage('all');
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
        items={filteredMovies}
        isLoading={isLoading}
        aspectRatio="poster"
        emptyState={
          <EmptyState
            icon={<Film className="w-10 h-10 text-[#777F89]" />}
            title={tr('No titles found in this category')}
            description={tr('Try adjusting your genre or language filter above.')}
          />
        }
      />
    </div>
  );
}
