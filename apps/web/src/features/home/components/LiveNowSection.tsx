'use client';

import React from 'react';
import Link from 'next/link';
import Image from 'next/image';
import { ChevronRight, Radio } from 'lucide-react';
import { LiveChannel } from '@/types';
import { useLanguage, useLocaleText } from '@/providers';

interface LiveNowSectionProps {
  channels?: LiveChannel[];
  title?: string;
}

export default function LiveNowSection({ channels = [], title }: LiveNowSectionProps) {
  const tr = useLocaleText();
  const { t, locale } = useLanguage();

  if (!channels || channels.length === 0) {
    return null;
  }

  const getChannelTitle = (ch: LiveChannel) =>
    locale === 'bn'
      ? ch.name_bn || ch.name || ch.details?.name_bn || ch.details?.name
      : ch.name_en || ch.name || ch.details?.name_en || ch.details?.name;

  return (
    <section className="w-full space-y-3 sm:space-y-4">
      <div className="flex items-center justify-between gap-3">
        <h2 className="text-lg sm:text-[22px] font-bold text-[#F5F5F5] tracking-tight">
          {title || t('nav_live_tv', 'Live TV')}
        </h2>
        <Link
          href="/live-tv"
          className="text-xs sm:text-sm text-[#A7ADB8] hover:text-[#E5B45F] font-medium transition-colors inline-flex items-center gap-1 whitespace-nowrap"
        >
          <span>{t('see_all', 'See All')}</span>
          <ChevronRight className="w-4 h-4" />
        </Link>
      </div>

      <div className="flex md:grid md:grid-cols-3 lg:grid-cols-5 xl:grid-cols-6 gap-3 sm:gap-4 overflow-x-auto no-scrollbar snap-x snap-mandatory pb-1">
        {channels.slice(0, 6).map((ch) => {
          const channelName = getChannelTitle(ch) || tr('Live Channel');
          const thumb = ch.poster_image || ch.thumbnail_image || ch.poster_tv_image || '';
          return (
            <Link
              key={ch.id}
              href={`/live-tv?channel=${encodeURIComponent(String(ch.id))}`}
              className="tihd-live-card group relative flex-none w-[210px] sm:w-[230px] md:w-auto snap-start rounded-xl overflow-hidden bg-[#171B20] border border-white/[0.08] hover:border-[#E5B45F]/50 transition-all flex flex-col"
            >
              <div className="tihd-media-scrim relative w-full aspect-video overflow-hidden">
                <div className="absolute inset-0 flex items-center justify-center bg-[#101318] text-[#777F89]" aria-hidden="true">
                  <Radio className="w-7 h-7" />
                </div>
                {thumb && (
                  <Image
                    src={thumb}
                    alt={channelName}
                    fill
                    sizes="(max-width: 768px) 220px, 20vw"
                    unoptimized
                    onError={(e) => {
                      e.currentTarget.style.display = 'none';
                    }}
                    className="object-cover transition-transform duration-300 group-hover:scale-105"
                  />
                )}
                <div className="tihd-card-overlay-scrim absolute inset-0 bg-gradient-to-t from-[#090B0D]/95 via-[#090B0D]/30 to-transparent" />

                <div className="absolute top-2.5 left-2.5 z-10 inline-flex items-center gap-1.5 bg-[#EF4444] text-white text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded">
                  <span className="w-1.5 h-1.5 rounded-full bg-white animate-pulse" />
                  <span>{tr('LIVE')}</span>
                </div>

                <div className="tihd-card-overlay-meta absolute bottom-0 inset-x-0 p-2.5 sm:p-3 z-10">
                  <h3 className="text-xs sm:text-sm font-semibold text-[#F5F5F5] group-hover:text-[#E5B45F] truncate">
                    {channelName}
                  </h3>
                </div>
              </div>

              <div className="tihd-card-below-meta p-3 bg-[#171B20]">
                <h3 className="text-sm font-semibold text-[#F5F5F5] group-hover:text-[#E5B45F] truncate">
                  {channelName}
                </h3>
                <p className="text-xs text-[#A7ADB8] truncate mt-0.5">
                  {tr('24/7 Live Broadcast')}
                </p>
              </div>
            </Link>
          );
        })}
      </div>
    </section>
  );
}
