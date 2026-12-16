'use client';

import React, { useState } from 'react';
import { MediaGrid } from '@/components/shared';
import { Sparkles, Flame } from 'lucide-react';
import { MediaItem } from '@/types';
import { SectionHeader, EmptyState } from '@/components/ui';
import { useLocaleText } from '@/providers';

interface VideosSectionProps {
  initialVideos: MediaItem[];
}

export default function VideosSection({ initialVideos }: VideosSectionProps) {
  const tr = useLocaleText();
  const [videos] = useState<MediaItem[]>(() =>
    initialVideos.map((item) => ({ ...item, type: 'video' }))
  );

  return (
    <div className="min-h-screen pt-20 sm:pt-24 pb-24 tihd-container select-none bg-[#090B0D]">
      <SectionHeader
        badgeText={tr('Knowledge & Spiritual Talks')}
        badgeIcon={<Sparkles className="w-3.5 h-3.5 text-[#E5B45F]" />}
        title={tr('Lectures, Waz & Bayan')}
        titleIcon={<Flame className="w-7 h-7 sm:w-8 sm:h-8" />}
        description={tr('Watch scholarly discourses, reflections, and family guidance on tihd.tv.')}
      />

      <MediaGrid
        items={videos}
        aspectRatio="backdrop"
        emptyState={
          <EmptyState
            icon={<Flame className="w-10 h-10 text-[#E5B45F]/50" />}
            title={tr('New Lectures Coming Soon')}
            description={tr('Our curators are preparing new verified discourses. Please check back shortly.')}
          />
        }
      />
    </div>
  );
}

