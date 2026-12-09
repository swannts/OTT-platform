import React from 'react';
import type { Metadata } from 'next';
import { getVideosDal } from '@/server/dal';
import { getSiteMeta } from '@/server/site-meta';
import { VideosSection } from '@/features/videos';

export const revalidate = 60; // ISR cache for 60 seconds

export async function generateMetadata(): Promise<Metadata> {
  const siteMeta = await getSiteMeta();
  const title = `Videos | ${siteMeta.siteName}`;
  const description = siteMeta.siteDescription;
  return {
    title,
    description,
    openGraph: {
      title,
      description,
      ...(siteMeta.siteUrl ? { url: `${siteMeta.siteUrl}/videos` } : {}),
      siteName: siteMeta.siteName,
      type: 'website',
    },
    twitter: {
      card: 'summary_large_image',
      title,
      description,
    },
    alternates: {
      canonical: '/videos',
    },
  };
}

export default async function VideosPage() {
  const [videos, siteMeta] = await Promise.all([getVideosDal(1), getSiteMeta()]);

  // Schema.org CollectionPage
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'CollectionPage',
    name: 'Videos',
    description: siteMeta.siteDescription || 'Videos and discourses.',
    ...(siteMeta.siteUrl ? { url: `${siteMeta.siteUrl}/videos` } : {}),
    isPartOf: {
      '@type': 'WebSite',
      name: siteMeta.siteName,
      ...(siteMeta.siteUrl ? { url: siteMeta.siteUrl } : {}),
    },
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }}
      />
      <VideosSection initialVideos={videos} />
    </>
  );
}
