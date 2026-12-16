import React from 'react';
import type { Metadata } from 'next';
import { getLiveTvChannelsDal } from '@/server/dal';
import { LiveTvSection } from '@/features/live-tv';
import { api } from '@/lib/api';
import { getSiteMeta } from '@/server/site-meta';

export const revalidate = 60; // ISR cache for 60 seconds

export async function generateMetadata(): Promise<Metadata> {
  const [seo, siteMeta] = await Promise.all([api.getSeoSettings().catch(() => null), getSiteMeta()]);
  const baseTitle = `Live Channels | ${siteMeta.siteName}`;
  const description =
    (seo?.meta_description && seo.meta_description.replace(/NOOR Islamic Cinema/g, siteMeta.siteName)) ||
    `Watch 24/7 live streams and broadcasts on ${siteMeta.siteName}.`;
  const keywords =
    Array.isArray(seo?.meta_keywords) && seo.meta_keywords.length > 0
      ? ['Live TV', ...seo.meta_keywords]
      : [
          'Makkah live TV',
          'Madinah live TV',
          'Kaaba live stream',
          'Masjid Al-Haram live',
          'Masjid Nabawi live',
          'Islamic TV channel',
          'Live Quran TV',
          'tihd.tv',
        ];
  const imageUrl = seo?.seo_image || undefined;

  return {
    title: baseTitle,
    description,
    keywords,
    openGraph: {
      title: baseTitle,
      description,
      url: '/live-tv',
      siteName: 'tihd.tv',
      type: 'website',
      images: imageUrl ? [{ url: imageUrl, width: 1200, height: 630, alt: 'Live Islamic TV' }] : [],
    },
    twitter: {
      card: 'summary_large_image',
      title: baseTitle,
      description,
      images: imageUrl ? [imageUrl] : [],
    },
    alternates: {
      canonical: '/live-tv',
    },
  };
}

export default async function LiveTvPage() {
  const channels = await getLiveTvChannelsDal();

  // Schema.org BroadcastService
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'BroadcastService',
    name: 'tihd.tv Live Television',
    broadcastDisplayName: 'tihd.tv Live TV',
    videoFormat: 'HD',
    broadcaster: {
      '@type': 'Organization',
      name: 'tihd.tv',
      url: 'https://tihd.tv',
    },
    areaServed: 'Worldwide',
    hasBroadcastChannel: channels.map((c) => ({
      '@type': 'BroadcastChannel',
      name: c.name,
      broadcastChannelId: c.id,
      genre: c.category,
    })),
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }}
      />
      <LiveTvSection initialChannels={channels} />
    </>
  );
}
