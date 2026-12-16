import React from 'react';
import Link from 'next/link';
import { cookies } from 'next/headers';
import { api, normalizeMediaItem } from '@/lib/api';
import { MediaGrid } from '@/components/shared';
import { EmptyState } from '@/components/ui';
import { Smile, ShieldCheck } from 'lucide-react';
import type { MediaItem } from '@/types';

export const revalidate = 60;

export default async function KidsPage() {
  const cookieStore = await cookies();
  const locale = cookieStore.get('noor_locale')?.value === 'en' ? 'en' : 'bn';
  const isBn = locale === 'bn';

  const [moviesRes, showsRes, videosRes] = await Promise.allSettled([
    api.getMovies({ page: 1 }, undefined, locale),
    api.getTvShows({ page: 1, per_page: 24 }, undefined, locale),
    api.getVideos(1, 24),
  ]);

  const collect = (res: PromiseSettledResult<unknown>, fallbackType: string): MediaItem[] => {
    if (res.status !== 'fulfilled' || !res.value) return [];
    const val = res.value as { data?: unknown[] } | unknown[];
    const arr = Array.isArray(val) ? val : Array.isArray(val?.data) ? val.data : [];
    return arr.map((item) => ({ ...normalizeMediaItem(item), type: normalizeMediaItem(item).type || fallbackType }));
  };

  const combined = [
    ...collect(moviesRes, 'movie'),
    ...collect(showsRes, 'tvshow'),
    ...collect(videosRes, 'video'),
  ].filter((item) => {
    const rawRestricted = (item as { is_restricted?: boolean | number }).is_restricted;
    const isRestricted = rawRestricted === true || rawRestricted === 1;
    if (isRestricted) return false;
    const rating = String(item.content_rating || '').toUpperCase();
    const genres = Array.isArray(item.genre_data) ? item.genre_data.join(' ').toLowerCase() : '';
    return genres.includes('kid') || genres.includes('family') || rating === 'U' || rating === 'G' || rawRestricted === 0 || rawRestricted === false;
  });

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 bg-[#090B0D]">
      <div className="mb-8 rounded-xl bg-[#101318] border border-white/[0.08] p-6 sm:p-8 flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div className="space-y-2 max-w-2xl">
          <div className="inline-flex items-center gap-2 text-xs font-semibold text-[#E5B45F] uppercase tracking-wider">
            <Smile className="w-4 h-4" />
            <span>{isBn ? 'শিশু ও পরিবার কর্নার' : 'Kids & Family'}</span>
          </div>
          <h1 className="text-2xl sm:text-4xl font-bold text-[#F5F5F5] tracking-tight">
            {isBn ? 'শিশুদের জন্য নিরাপদ ও শিক্ষামূলক বিনোদন' : 'Safe & Inspiring Content for Kids & Families'}
          </h1>
          <p className="text-xs sm:text-sm text-[#A7ADB8] leading-relaxed">
            {isBn
              ? 'পরিবার-বান্ধব গল্প, নৈতিক শিক্ষা এবং অ্যানিমেটেড সিরিজ।'
              : 'Age-appropriate stories, educational series, and family-friendly Islamic cinema.'}
          </p>
        </div>

        <Link
          href="/profiles"
          className="inline-flex items-center justify-center gap-2 px-4 py-2.5 min-h-[44px] rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.12] text-xs font-semibold text-[#F5F5F5] whitespace-nowrap"
        >
          <ShieldCheck className="w-4 h-4 text-[#E5B45F]" />
          <span>{isBn ? 'প্রোফাইল ও প্যারেন্টাল লক' : 'Manage Child Profiles'}</span>
        </Link>
      </div>

      <MediaGrid
        items={combined}
        aspectRatio="backdrop"
        emptyState={
          <EmptyState
            icon={<Smile className="w-10 h-10 text-[#777F89]" />}
            title={isBn ? 'এখনও কোনো শিশুতোষ কনটেন্ট যুক্ত হয়নি' : 'No Kids & Family titles available right now'}
            description={isBn ? 'পরে আবার দেখুন।' : 'Check back soon for new family-friendly releases.'}
          />
        }
      />
    </div>
  );
}
