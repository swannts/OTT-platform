import React from 'react';
import type { Metadata } from 'next';
import { cookies } from 'next/headers';
import { getHomeInitialDataDal } from '@/server/dal';
import { getSiteMeta } from '@/server/site-meta';
import { HomeSection } from '@/features/home';

export const revalidate = 0;

export const metadata: Metadata = {
  title: 'NOOR - Islamic Video Streaming & Live TV | Halal Cinema & Sacred Documentaries',
  description:
    'Stream exclusive Islamic series, documentaries, live sacred broadcasts from Makkah and Madinah, and spiritual lectures on NOOR. Pure, ad-free halal family entertainment.',
  keywords: [
    'Islamic movies',
    'Halal streaming',
    'Makkah live TV',
    'Madinah live TV',
    'Islamic documentaries',
    'Prophetic series',
    'Quran recitation',
    'Islamic lectures',
    'NOOR Islamic Cinema',
  ],
  openGraph: {
    title: 'NOOR - Islamic Video Streaming & Live TV',
    description:
      'Stream exclusive Islamic series, documentaries, live sacred broadcasts from Makkah and Madinah, and spiritual lectures on NOOR.',
    url: 'https://noorcinema.com',
    siteName: 'NOOR Islamic Cinema',
    locale: 'en_US',
    type: 'website',
  },
  twitter: {
    card: 'summary_large_image',
    title: 'NOOR - Islamic Video Streaming & Live TV',
    description:
      'Stream exclusive Islamic series, documentaries, live sacred broadcasts from Makkah and Madinah, and spiritual lectures.',
  },
  alternates: {
    canonical: '/',
  },
};

export default async function HomePage() {
  const cookieStore = await cookies();
  const locale = cookieStore.get('noor_locale')?.value === 'en' ? 'en' : 'bn';
  const [initialContent, siteMeta] = await Promise.all([
    getHomeInitialDataDal(locale),
    getSiteMeta(locale),
  ]);

  // Schema.org Structured JSON-LD Data
  const jsonLd = {
    '@context': 'https://schema.org',
    '@graph': [
      {
        '@type': 'WebSite',
        ...(siteMeta.siteUrl ? { '@id': `${siteMeta.siteUrl}/#website`, url: siteMeta.siteUrl } : {}),
        name: siteMeta.siteName,
        description: siteMeta.siteDescription,
        ...(siteMeta.siteUrl
          ? {
              potentialAction: [
                {
                  '@type': 'SearchAction',
                  target: {
                    '@type': 'EntryPoint',
                    urlTemplate: `${siteMeta.siteUrl}/search?q={search_term_string}`,
                  },
                  'query-input': 'required name=search_term_string',
                },
              ],
            }
          : {}),
      },
      {
        '@type': 'Organization',
        ...(siteMeta.siteUrl ? { '@id': `${siteMeta.siteUrl}/#organization`, url: siteMeta.siteUrl } : {}),
        name: siteMeta.siteName,
      },
    ],
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }}
      />
      <HomeSection initialContent={initialContent} locale={locale} />
    </>
  );
}
