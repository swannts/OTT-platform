'use client';

import React, { useEffect, useMemo, useState } from 'react';
import { useAppDispatch, useAppSelector } from '@/store/hooks';
import { setInitialMovies, selectMoviesState } from '@/store/slices/moviesSlice';
import { MediaGrid } from '@/components/shared';
import { Film, Sparkles, Filter } from 'lucide-react';
import { MediaItem } from '@/types';
import { SectionHeader, EmptyState } from '@/components/ui';
import { useLocaleText } from '@/providers';

interface MoviesSectionProps {
  initialMovies: MediaItem[];
}

export default function MoviesSection({ initialMovies }: MoviesSectionProps) {
  const tr = useLocaleText();
  const dispatch = useAppDispatch();
  const { movies: reduxMovies, isLoading } = useAppSelector(selectMoviesState);
  const [selectedCategory, setSelectedCategory] = useState<string>('all');

  useEffect(() => {
    if (initialMovies.length > 0) {
      dispatch(setInitialMovies(initialMovies));
    }
  }, [dispatch, initialMovies]);

  const movies = useMemo(() => (reduxMovies.length > 0 ? reduxMovies : initialMovies), [reduxMovies, initialMovies]);

  const categories = useMemo(() => {
    const genreMap = new Map<string, string>();
    movies.forEach((m) => {
      const genreItems = (m as MediaItem & { genre_items?: Array<{ id?: string | number; name?: string; name_en?: string; name_bn?: string }> }).genre_items;
      (genreItems || []).forEach((g) => {
        const key = String(g.id ?? g.name ?? '').trim();
        const label = String(g.name || g.name_en || g.name_bn || key).trim();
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
  }, [movies, tr]);

  const filteredMovies = movies.filter((movie) => {
    if (selectedCategory === 'all') return true;
    const genreItems = (movie as MediaItem & { genre_items?: Array<{ id?: string | number; name?: string }> }).genre_items;
    const itemMatch = (genreItems || []).some((g) => String(g.id ?? g.name ?? '') === selectedCategory || g.name === selectedCategory);
    const dataMatch = Array.isArray(movie.genre_data) && movie.genre_data.some((g) => String(g) === selectedCategory);
    return itemMatch || dataMatch;
  });

  return (
    <div className="min-h-screen pt-24 sm:pt-28 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto pb-20 select-none">
      {/* Page Header */}
      <div className="mb-8 border-b border-white/10 pb-6">
        <SectionHeader
          className="mb-0 border-b-0 pb-0"
          badgeText="Cinematic Features & Documentaries"
          badgeIcon={<Sparkles className="w-3.5 h-3.5 text-[#E5B869]" />}
          title={tr("Islamic Movies & Documentaries")}
          titleIcon={<Film className="w-7 h-7 sm:w-8 sm:h-8" />}
          description="Browse our curated collection of Islamic documentaries, faith-inspired cinema, and sacred history."
          counterText={`${filteredMovies.length} Titles Available`}
        />

        {/* Category Filter Pills */}
        <div className="flex items-center space-x-2 overflow-x-auto no-scrollbar pt-6 pb-1">
          <Filter className="w-4 h-4 text-gray-400 flex-shrink-0 mr-1" />
          {categories.map((cat) => {
            const isSelected = selectedCategory === cat.id;
            return (
              <button
                key={cat.id}
                type="button"
                onClick={() => setSelectedCategory(cat.id)}
                className={`px-3.5 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap transition-all cursor-pointer outline-none focus:outline-none ${
                  isSelected
                    ? 'bg-[#E5B869] text-black shadow-md shadow-[#E5B869]/20 font-bold'
                    : 'bg-white/5 hover:bg-white/10 text-gray-300 border border-white/10 hover:border-white/20'
                }`}
              >
                {cat.label}
              </button>
            );
          })}
        </div>
      </div>

      {/* Grid of Movies */}
      <MediaGrid
        items={filteredMovies}
        isLoading={isLoading}
        aspectRatio="backdrop"
        emptyState={
          <EmptyState
            icon={<Film className="w-10 h-10 text-gray-500" />}
            title={tr("No titles found in this category")}
            description="Try selecting another category filter above."
          />
        }
      />
    </div>
  );
}
