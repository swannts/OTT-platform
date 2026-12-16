'use client';

import React, { useRef } from 'react';
import Link from 'next/link';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { MediaItem } from '@/types';
import MediaCard from './MediaCard';
import { MediaCardSkeleton } from '@/components/ui';
import { useLanguage, useLocaleText } from '@/providers';

interface MediaRowProps {
  title: string;
  items: MediaItem[];
  moreHref?: string;
  showRank?: boolean;
  aspectRatio?: 'poster' | 'backdrop';
  isLoading?: boolean;
}

export default function MediaRow({
  title,
  items,
  moreHref,
  showRank = false,
  aspectRatio = 'backdrop',
  isLoading = false,
}: MediaRowProps) {
  const tr = useLocaleText();
  const rowRef = useRef<HTMLDivElement>(null);
  const { t } = useLanguage();

  const scrollByDirection = (direction: -1 | 1) => {
    if (!rowRef.current) return;
    const { scrollLeft, clientWidth } = rowRef.current;
    rowRef.current.scrollTo({
      left: scrollLeft + direction * clientWidth * 0.78,
      behavior: 'smooth',
    });
  };

  if (isLoading) {
    return (
      <section className="relative w-full">
        <div className="flex items-center justify-between mb-3.5">
          <h2 className="text-lg sm:text-[22px] font-bold text-[#F5F5F5] tracking-tight">{title}</h2>
        </div>
        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-3 sm:gap-4">
          {[...Array(6)].map((_, i) => (
            <MediaCardSkeleton key={i} aspectRatio={aspectRatio} />
          ))}
        </div>
      </section>
    );
  }

  if (!items || items.length === 0) return null;

  return (
    <section className="relative group/row w-full">
      <div className="flex items-center justify-between mb-3 sm:mb-4 gap-3">
        <h2 className="text-lg sm:text-[22px] font-bold text-[#F5F5F5] tracking-tight leading-snug">
          {title}
        </h2>

        {moreHref && (
          <Link
            href={moreHref}
            className="text-xs sm:text-sm text-[#A7ADB8] hover:text-[#E5B45F] font-medium transition-colors inline-flex items-center gap-1 whitespace-nowrap"
          >
            <span>{t('see_all', 'See All')}</span>
            <ChevronRight className="w-4 h-4" />
          </Link>
        )}
      </div>

      <div className="relative">
        <div
          ref={rowRef}
          className="flex gap-2.5 sm:gap-3.5 lg:gap-4 overflow-x-auto no-scrollbar py-3 -my-3 pr-6 snap-x snap-mandatory scroll-smooth"
        >
          {items.map((item, index) => (
            <MediaCard
              key={`${item.type || 'item'}-${item.id}-${index}`}
              item={item}
              rank={showRank ? index + 1 : undefined}
              aspectRatio={aspectRatio}
              layout="carousel"
            />
          ))}
        </div>

        <button
          type="button"
          onClick={() => scrollByDirection(-1)}
          className="hidden lg:flex absolute -left-3 top-1/2 -translate-y-1/2 z-30 w-10 h-10 rounded-full bg-[#101318]/90 hover:bg-[#E5B45F] text-[#F5F5F5] hover:text-[#090B0D] items-center justify-center opacity-0 pointer-events-none group-hover/row:opacity-100 group-hover/row:pointer-events-auto transition-all border border-white/[0.12] shadow-xl cursor-pointer"
          aria-label={tr('Scroll left')}
        >
          <ChevronLeft className="w-5 h-5" />
        </button>

        <button
          type="button"
          onClick={() => scrollByDirection(1)}
          className="hidden lg:flex absolute -right-3 top-1/2 -translate-y-1/2 z-30 w-10 h-10 rounded-full bg-[#101318]/90 hover:bg-[#E5B45F] text-[#F5F5F5] hover:text-[#090B0D] items-center justify-center opacity-0 pointer-events-none group-hover/row:opacity-100 group-hover/row:pointer-events-auto transition-all border border-white/[0.12] shadow-xl cursor-pointer"
          aria-label={tr('Scroll right')}
        >
          <ChevronRight className="w-5 h-5" />
        </button>
      </div>
    </section>
  );
}
