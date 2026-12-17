import React from 'react';
import type { Metadata } from 'next';
import { cookies } from 'next/headers';
import { getHomeInitialDataDal } from '@/server/dal';
import { getSiteMeta } from '@/server/site-meta';
import { HomeSection } from '@/features/home';

export const revalidate = 0;

export async function generateMetadata(): Promise<Metadata> {
  const siteMeta = await getSiteMeta();
  const title = siteMeta.siteName;
  const description = siteMeta.siteDescription;
  const ogImages = [{ url: '/branding/tihd-og.png', width: 1200, height: 630, alt: title }];
  return {
    title,
    description,
    openGraph: {
      title,
      description,
      ...(siteMeta.siteUrl ? { url: siteMeta.siteUrl } : {}),
      siteName: siteMeta.siteName,
      type: 'website',
      images: ogImages,
    },
    twitter: {
      card: 'summary_large_image',
      title,
      description,
      images: ['/branding/tihd-og.png'],
    },
    alternates: {
      canonical: '/',
    },
  };
}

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
