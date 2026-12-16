'use client';

import React from 'react';
import { MediaItem } from '@/types';
import MediaCard from './MediaCard';
import { MediaCardSkeleton } from '@/components/ui';
import { cn } from '@/lib/utils';

interface MediaGridProps {
  items: MediaItem[];
  isLoading?: boolean;
  aspectRatio?: 'poster' | 'backdrop';
  emptyState?: React.ReactNode;
  skeletonCount?: number;
  columnsClassName?: string;
  className?: string;
}

export default function MediaGrid({
  items,
  isLoading = false,
  aspectRatio = 'backdrop',
  emptyState,
  skeletonCount = 8,
  columnsClassName,
  className,
}: MediaGridProps) {
  const resolvedColumns =
    columnsClassName ||
    (aspectRatio === 'poster'
      ? 'grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6'
      : 'grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5');

  if (isLoading) {
    return (
      <div className={cn('grid gap-3 sm:gap-4', resolvedColumns, className)}>
        {[...Array(skeletonCount)].map((_, i) => (
          <MediaCardSkeleton key={i} aspectRatio={aspectRatio} />
        ))}
      </div>
    );
  }

  if (items.length === 0) {
    return emptyState ? <>{emptyState}</> : null;
  }

  return (
    <div className={cn('grid gap-3 sm:gap-4', resolvedColumns, className)}>
      {items.map((item) => (
        <div key={item.id} className="min-w-0">
          <MediaCard item={item} layout="grid" aspectRatio={aspectRatio} />
        </div>
      ))}
    </div>
  );
}

