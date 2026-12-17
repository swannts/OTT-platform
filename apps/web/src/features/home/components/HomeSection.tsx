import Link from 'next/link';
import {
  Compass,
  Film,
  BookOpen,
  Users,
  Smile,
  Leaf,
  User,
  Mic,
  Sparkles,
  ChevronRight,
  Smartphone,
  Tv,
} from 'lucide-react';
import { normalizeMediaItem } from '@/lib/api';
import type { HomeInitialData } from '@/server/dal/home.dal';
import type { LiveChannel } from '@/types';
import { MediaRow } from '@/components/shared';
import HeroBanner from './HeroBanner';
import LiveNowSection from './LiveNowSection';
import ContinueWatchingRow from './ContinueWatchingRow';
import PremiumMemberSection from './PremiumMemberSection';
import { RuntimeExperienceBanner } from '@/components/shared/RuntimeExperienceBanner';

interface HomeSectionProps {
  initialContent: HomeInitialData;
  locale: 'en' | 'bn';
}

function genreIcon(name: string) {
  const lower = name.toLowerCase();
  if (lower.includes('doc')) return Film;
  if (lower.includes('history') || lower.includes('heritage')) return Compass;
  if (lower.includes('kid') || lower.includes('child')) return Smile;
  if (lower.includes('family')) return Users;
  if (lower.includes('nature') || lower.includes('science')) return Leaf;
  if (lower.includes('bio') || lower.includes('seerah') || lower.includes('prophet')) return User;
  if (lower.includes('waz') || lower.includes('lecture') || lower.includes('audio') || lower.includes('podcast')) return Mic;
  if (lower.includes('quran') || lower.includes('knowledge') || lower.includes('edu')) return BookOpen;
  return Sparkles;
}

export default function HomeSection({ initialContent, locale }: HomeSectionProps) {
  const isBn = locale === 'bn';
  const sections = (initialContent.homepageConfig?.sections ?? [])
    .filter((section) => section.enabled)
    .map((section) => ({
      ...section,
      title: isBn ? section.title_bn || section.title : section.title || section.title_bn,
      items: section.items ?? [],
    }));

  const hasCatalogContent =
    initialContent.banners.length > 0 ||
    initialContent.standaloneVideos.length > 0 ||
    initialContent.liveChannels.length > 0 ||
    sections.some((section) => section.items.length > 0);

  if (!hasCatalogContent) {
    return (
      <section className="relative flex min-h-[70vh] items-center justify-center overflow-hidden px-6 text-center bg-[#090B0D]">
        <div className="relative max-w-xl">
          <h1 className="text-3xl font-bold text-[#F5F5F5] sm:text-4xl">
            {isBn ? 'কনটেন্ট পাওয়া যাচ্ছে না' : 'No content is available right now'}
          </h1>
          <p className="mt-4 text-sm leading-7 text-[#A7ADB8] sm:text-base">
            {isBn
              ? 'নতুন সিনেমা, সিরিজ এবং লাইভ চ্যানেলের জন্য পরে আবার দেখুন।'
              : 'Please check back soon for movies, series, and live channels.'}
          </p>
        </div>
      </section>
    );
  }

  const genres = initialContent.genres ?? [];
  const premiumCard = initialContent.homepageConfig?.premium_card;
  const vipItems = [...initialContent.latestMovies, ...initialContent.tvShows]
    .filter((item) => item.access === 'paid')
    .slice(0, 12);
  const kidsItems = [...initialContent.latestMovies, ...initialContent.tvShows, ...initialContent.standaloneVideos]
    .filter((item) => {
      const restricted = (item as { is_restricted?: boolean | number }).is_restricted;
      const genreText = Array.isArray(item.genre_data) ? item.genre_data.join(' ').toLowerCase() : '';
      return restricted === false || restricted === 0 || genreText.includes('kid') || genreText.includes('family');
    })
    .slice(0, 12);

  // Only show confirmed configured app platform links (Task 44)
  const appLinks = [
    { label: 'Google Play', href: process.env.NEXT_PUBLIC_GOOGLE_PLAY_URL || '', icon: Smartphone },
    { label: 'App Store', href: process.env.NEXT_PUBLIC_APP_STORE_URL || '', icon: Smartphone },
    { label: 'Android TV', href: process.env.NEXT_PUBLIC_ANDROID_TV_URL || '', icon: Tv },
    { label: 'Apple TV', href: process.env.NEXT_PUBLIC_APPLE_TV_URL || '', icon: Tv },
  ].filter((entry) => Boolean(entry.href.trim()));

  return (
    <div className="min-h-screen pb-16 bg-[#090B0D]">
      <HeroBanner items={initialContent.banners} />
      <RuntimeExperienceBanner locale={locale} />

      <div className="relative z-20 tihd-container space-y-8 sm:space-y-11 pt-6 sm:pt-8">
        <ContinueWatchingRow />
        <PremiumMemberSection vipItems={vipItems} />

        {sections.map((section) => {
          if (section.key === 'live-now') {
            return (
              <LiveNowSection
                key={section.key}
                channels={section.items as LiveChannel[]}
                title={section.title}
              />
            );
          }

          const items = section.items.map(normalizeMediaItem);
          if (items.length === 0) return null;

          const usePortrait =
            Boolean(section.ranked) ||
            ['latest-movies', 'popular-movies', 'islamic-history', 'pay-per-view'].includes(section.key);

          return (
            <MediaRow
              key={section.key}
              title={section.title}
              items={items}
              moreHref={section.more_href}
              showRank={Boolean(section.ranked)}
              aspectRatio={usePortrait ? 'poster' : 'backdrop'}
            />
          );
        })}

        {/* Explore by Genre (Real backend genres) */}
        {genres.length > 0 && (
          <section className="w-full space-y-3 sm:space-y-4">
            <div className="flex items-center justify-between">
              <h2 className="text-lg sm:text-[22px] font-bold text-[#F5F5F5] tracking-tight">
                {isBn ? 'বিভাগ অনুযায়ী খুঁজুন' : 'Explore by Genre'}
              </h2>
              <Link
                href="/explore"
                className="text-xs sm:text-sm text-[#A7ADB8] hover:text-[#E5B45F] font-medium inline-flex items-center gap-1"
              >
                <span>{isBn ? 'সব দেখুন' : 'See All'}</span>
                <ChevronRight className="w-4 h-4" />
              </Link>
            </div>
            <div className="flex lg:grid lg:grid-cols-6 xl:grid-cols-9 gap-2.5 sm:gap-3 overflow-x-auto no-scrollbar snap-x pb-1">
              {genres.slice(0, 8).map((genre) => {
                const label = isBn ? genre.name_bn || genre.name : genre.name_en || genre.name;
                const Icon = genreIcon(genre.name || '');
                return (
                  <Link
                    key={genre.id}
                    href={`/movies?genre=${encodeURIComponent(String(genre.id))}`}
                    className="flex-none w-[124px] lg:w-auto snap-start rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] hover:border-[#E5B45F]/40 px-3 py-4 flex flex-col items-center justify-center gap-2 text-center transition-colors min-h-[84px]"
                  >
                    <Icon className="w-5 h-5 text-[#E5B45F]" />
                    <span className="text-xs font-medium text-[#F5F5F5] line-clamp-1">{label}</span>
                  </Link>
                );
              })}
              <Link
                href="/explore"
                className="flex-none w-[124px] lg:w-auto snap-start rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] hover:border-[#E5B45F]/40 px-3 py-4 flex flex-col items-center justify-center gap-2 text-center transition-colors min-h-[84px]"
              >
                <Compass className="w-5 h-5 text-[#E5B45F]" />
                <span className="text-xs font-medium text-[#F5F5F5]">{isBn ? 'আরও' : 'More'}</span>
              </Link>
            </div>
          </section>
        )}

        {/* Kids & Family Strip */}
        {kidsItems.length > 0 && (
          <MediaRow
            title={isBn ? 'শিশু ও পরিবার' : 'Kids & Family'}
            items={kidsItems}
            moreHref="/kids"
            aspectRatio="backdrop"
          />
        )}

        {/* Videos & Lectures */}
        {initialContent.standaloneVideos.length > 0 && (
          <MediaRow
            title={isBn ? 'ওয়াজ ও শিক্ষামূলক ভিডিও' : 'Waz & Educational Videos'}
            items={initialContent.standaloneVideos}
            moreHref="/videos"
            aspectRatio="backdrop"
          />
        )}

        {/* Featured Editorial Promotion Banner (from configured homepage premium_card) */}
        {premiumCard?.enabled === true && Boolean(premiumCard?.title) && (
          <section className="tihd-editorial-banner relative rounded-2xl overflow-hidden bg-[#101318] border border-white/[0.08] min-h-[170px] flex items-center">
            {premiumCard.image_url && (
              <div
                className="tihd-editorial-bg absolute inset-0 bg-cover bg-center opacity-35"
                style={{ backgroundImage: `url(${premiumCard.image_url})` }}
                aria-hidden="true"
              />
            )}
            <div className="tihd-editorial-scrim absolute inset-0 bg-gradient-to-r from-[#090B0D]/95 via-[#090B0D]/80 to-[#090B0D]/55" />
            <div className="relative z-10 w-full p-6 sm:p-8 lg:px-10 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
              <div className="max-w-xl space-y-1.5">
                <p className="text-[11px] font-semibold uppercase tracking-[0.16em] text-[#E5B45F]">
                  {isBn ? 'বিশেষ সংগ্রহ' : 'A Curated Collection'}
                </p>
                <h2 className="text-xl sm:text-3xl font-bold text-[#F5F5F5] leading-snug">
                  {premiumCard.title}
                </h2>
                {premiumCard.description && (
                  <p className="text-xs sm:text-sm text-[#A7ADB8] leading-relaxed">{premiumCard.description}</p>
                )}
              </div>
              {premiumCard.cta && (
                <Link
                  href={premiumCard.url || '/pricing'}
                  className="tihd-editorial-cta inline-flex items-center justify-center gap-2 px-5 py-3 min-h-[44px] rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-[#E5B45F]/50 text-[#F5F5F5] hover:text-[#E5B45F] text-xs sm:text-sm font-semibold whitespace-nowrap transition-colors"
                >
                  <span>{premiumCard.cta}</span>
                  <ChevronRight className="w-4 h-4 text-[#E5B45F]" />
                </Link>
              )}
            </div>
          </section>
        )}

        {/* Watch Anywhere (only shown when real app links are explicitly configured) */}
        {appLinks.length > 0 && (
          <section className="rounded-xl bg-[#101318] border border-white/[0.08] p-6 sm:p-8 flex flex-col md:flex-row md:items-center justify-between gap-4">
            <div>
              <h2 className="text-lg sm:text-xl font-bold text-[#F5F5F5]">
                {isBn ? 'যেকোনো ডিভাইসে tihd.tv দেখুন' : 'Watch tihd.tv anywhere'}
              </h2>
              <p className="text-xs sm:text-sm text-[#A7ADB8] mt-1">
                {isBn ? 'মোবাইল, ট্যাবলেট ও টিভিতে উপভোগ করুন।' : 'Stream on your mobile, tablet, computer and TV.'}
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-3">
              {appLinks.map((app) => {
                const AppIcon = app.icon;
                return (
                  <a
                    key={app.label}
                    href={app.href}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="inline-flex items-center gap-2 px-4 py-2.5 min-h-[44px] rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.12] text-xs font-semibold text-[#F5F5F5]"
                  >
                    <AppIcon className="w-4 h-4 text-[#E5B45F]" />
                    <span>{app.label}</span>
                  </a>
                );
              })}
            </div>
          </section>
        )}
      </div>
    </div>
  );
}
