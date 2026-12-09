import React from 'react';
import type { Metadata } from 'next';
import { getVideosDal } from '@/server/dal';
import { getSiteMeta } from '@/server/site-meta';
import { VideosSection } from '@/features/videos';

export const revalidate = 60; // ISR cache for 60 seconds

export const metadata: Metadata = {
  title: 'Islamic Lectures, Waz & Bayan | NOOR',
  description:
    'Watch insightful Islamic lectures, Friday Khutbahs, Waz & Bayan, and scholarly discourses by renowned scholars on NOOR.',
  keywords: [
    'Islamic lectures',
    'Waz and Bayan',
    'Friday Khutbah',
    'Islamic scholars',
    'Quran recitation',
    'Islamic reminders',
    'NOOR Islamic Cinema',
  ],
  openGraph: {
    title: 'Islamic Lectures, Waz & Bayan | NOOR',
    description:
      'Watch insightful Islamic lectures, Friday Khutbahs, and scholarly discourses on NOOR.',
    url: 'https://noorcinema.com/videos',
    siteName: 'NOOR Islamic Cinema',
    type: 'website',
  },
  twitter: {
    card: 'summary_large_image',
    title: 'Islamic Lectures, Waz & Bayan | NOOR',
    description:
      'Watch insightful Islamic lectures, Friday Khutbahs, and scholarly discourses on NOOR.',
  },
  alternates: {
    canonical: '/videos',
  },
};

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
