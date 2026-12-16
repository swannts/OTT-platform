import React from 'react';
import type { Metadata } from 'next';
import { getPricingPlansDal } from '@/server/dal';
import { PricingSection } from '@/features/pricing';
import { api } from '@/lib/api';
import { getSiteMeta } from '@/server/site-meta';

// Plan localization is selected from the visitor's locale cookie.
export const dynamic = 'force-dynamic';

export async function generateMetadata(): Promise<Metadata> {
  const [seo, siteMeta] = await Promise.all([api.getSeoSettings().catch(() => null), getSiteMeta()]);
  const title = `Plans & Membership | ${siteMeta.siteName}`;
  const description =
    (seo?.meta_description && seo.meta_description.replace(/NOOR Islamic Cinema/g, siteMeta.siteName)) ||
    `Join ${siteMeta.siteName} for unlimited HD streaming, series, and live channels.`;

  return {
    title,
    description,
    keywords:
      Array.isArray(seo?.meta_keywords) && seo.meta_keywords.length > 0
        ? seo.meta_keywords
        : ['tihd.tv subscription', 'VIP Islamic streaming', 'Islamic streaming plans', 'Halal cinema'],
    openGraph: {
      title,
      description,
      url: '/pricing',
      siteName: 'tihd.tv',
      type: 'website',
    },
    alternates: {
      canonical: '/pricing',
    },
  };
}

export default async function PricingPage() {
  const plans = await getPricingPlansDal();

  // Schema.org PriceSpecification OfferCatalog
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'Product',
    name: 'tihd.tv VIP Membership',
    description: 'Ad-free unlimited streaming of Islamic movies, sacred series, and live Holy Mosque broadcasts.',
    offers: {
      '@type': 'AggregateOffer',
      priceCurrency: 'USD',
      lowPrice: plans.length > 0 ? String(Math.min(...plans.map((p) => p.price))) : '4.99',
      highPrice: plans.length > 0 ? String(Math.max(...plans.map((p) => p.price))) : '89.99',
      offerCount: plans.length,
      offers: plans.map((p) => ({
        '@type': 'Offer',
        name: p.localized_name || p.name,
        price: p.price,
        priceCurrency: 'USD',
        description: p.description,
        url: `https://tihd.tv/pricing`,
      })),
    },
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }}
      />
      <PricingSection initialPlans={plans} />
    </>
  );
}
