import React from 'react';
import type { Metadata } from 'next';
import { getTvShowsCursorDal } from '@/server/dal';
import { getSiteMeta } from '@/server/site-meta';
import { TvShowsSection } from '@/features/tv-shows';

export const revalidate = 3600; // The catalog changes infrequently; refresh it hourly.

export async function generateMetadata(): Promise<Metadata> {
  const siteMeta = await getSiteMeta();
  const title = `TV Shows & Series | ${siteMeta.siteName}`;
  const description = siteMeta.siteDescription || 'Browse TV shows and series.';
  return {
    title,
    description,
    openGraph: {
      title,
      description,
      ...(siteMeta.siteUrl ? { url: `${siteMeta.siteUrl}/tv-shows` } : {}),
      siteName: siteMeta.siteName,
      type: 'website',
    },
    twitter: {
      card: 'summary_large_image',
      title,
      description,
    },
    alternates: {
      canonical: '/tv-shows',
    },
  };
}

export default async function TvShowsPage() {
  const [{ items: shows, nextCursor, hasMore }, siteMeta] = await Promise.all([
    getTvShowsCursorDal({ per_page: 12 }),
    getSiteMeta(),
  ]);

  // Schema.org CollectionPage
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'CollectionPage',
    name: 'TV Shows & Series',
    description: siteMeta.siteDescription || 'Browse TV shows and series.',
    ...(siteMeta.siteUrl ? { url: `${siteMeta.siteUrl}/tv-shows` } : {}),
    isPartOf: {
      '@type': 'WebSite',
      name: siteMeta.siteName,
      ...(siteMeta.siteUrl ? { url: siteMeta.siteUrl } : {}),
    },
    hasPart: shows.slice(0, 10).map((s) => ({
      '@type': 'TVSeries',
      name: s.name,
      description: s.description,
      image: s.poster_image,
      url: siteMeta.siteUrl ? `${siteMeta.siteUrl}/tv-shows/${s.id}` : `/tv-shows/${s.id}`,
    })),
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }}
      />
      <TvShowsSection
        initialShows={shows}
        initialCursor={nextCursor}
        initialHasMore={hasMore}
      />
    </>
  );
}
