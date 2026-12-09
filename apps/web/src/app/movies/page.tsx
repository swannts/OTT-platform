import React from 'react';
import type { Metadata } from 'next';
import { getMoviesDal } from '@/server/dal';
import { getSiteMeta } from '@/server/site-meta';
import { MoviesSection } from '@/features/movies';

export const revalidate = 60; // ISR cache for 60 seconds

export async function generateMetadata(): Promise<Metadata> {
  const siteMeta = await getSiteMeta();
  const title = `Movies | ${siteMeta.siteName}`;
  const description = siteMeta.siteDescription;
  return {
    title,
    description,
    openGraph: {
      title,
      description,
      ...(siteMeta.siteUrl ? { url: `${siteMeta.siteUrl}/movies` } : {}),
      siteName: siteMeta.siteName,
      type: 'website',
    },
    twitter: {
      card: 'summary_large_image',
      title,
      description,
    },
    alternates: {
      canonical: '/movies',
    },
  };
}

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
