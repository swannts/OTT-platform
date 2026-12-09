import React from 'react';
import type { Metadata } from 'next';
import { getMoviesDal } from '@/server/dal';
import { getSiteMeta } from '@/server/site-meta';
import { MoviesSection } from '@/features/movies';

export const revalidate = 60; // ISR cache for 60 seconds

export const metadata: Metadata = {
  title: 'Islamic Movies & Sacred Cinema | NOOR',
  description:
    'Explore our curated collection of inspirational Islamic movies, halal family cinema, historical epics, and sacred documentaries. Stream in HD with authentic Islamic storytelling.',
  keywords: [
    'Islamic movies',
    'Halal cinema',
    'Islamic films',
    'Makkah documentary',
    'Prophet stories',
    'Halal streaming',
    'NOOR Islamic Cinema',
  ],
  openGraph: {
    title: 'Islamic Movies & Sacred Cinema | NOOR',
    description:
      'Explore our curated collection of inspirational Islamic movies, halal family cinema, and sacred documentaries.',
    url: 'https://noorcinema.com/movies',
    siteName: 'NOOR Islamic Cinema',
    type: 'website',
  },
  twitter: {
    card: 'summary_large_image',
    title: 'Islamic Movies & Sacred Cinema | NOOR',
    description:
      'Explore our curated collection of inspirational Islamic movies, halal family cinema, and sacred documentaries.',
  },
  alternates: {
    canonical: '/movies',
  },
};

export default async function MoviesPage() {
  const [movies, siteMeta] = await Promise.all([getMoviesDal({ page: 1 }), getSiteMeta()]);

  // Schema.org CollectionPage
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'CollectionPage',
    name: 'Movies',
    description: siteMeta.siteDescription || 'Explore movies, documentaries, and historical features.',
    ...(siteMeta.siteUrl ? { url: `${siteMeta.siteUrl}/movies` } : {}),
    isPartOf: {
      '@type': 'WebSite',
      name: siteMeta.siteName,
      ...(siteMeta.siteUrl ? { url: siteMeta.siteUrl } : {}),
    },
    hasPart: movies.slice(0, 10).map((m) => ({
      '@type': 'Movie',
      name: m.name,
      description: m.description,
      image: m.poster_image,
      url: siteMeta.siteUrl ? `${siteMeta.siteUrl}/movies/${m.id}` : `/movies/${m.id}`,
    })),
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }}
      />
      <MoviesSection initialMovies={movies} />
    </>
  );
}
