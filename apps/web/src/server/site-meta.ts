import 'server-only';

import { api } from '@/lib/api';

export interface SiteMeta {
  siteName: string;
  siteUrl: string;
  siteDescription: string;
  cmsPages: Array<{ id: number | string; slug: string; name: string; name_bn?: string | null }>;
}

export async function getSiteMeta(locale?: string): Promise<SiteMeta> {
  const siteUrl = (process.env.NEXT_PUBLIC_SITE_URL || '').replace(/\/+$/, '');
  const [seoRes, pagesRes] = await Promise.allSettled([
    api.getSeoSettings(),
    api.getPages(locale),
  ]);

  const seo = seoRes.status === 'fulfilled' ? seoRes.value : null;
  const cmsPages = pagesRes.status === 'fulfilled' && Array.isArray(pagesRes.value) ? pagesRes.value : [];

  const brandName = process.env.NEXT_PUBLIC_APP_NAME || 'tihd.tv';
  const rawTitle = seo?.meta_title || '';
  const resolvedSiteName =
    !rawTitle || rawTitle.includes('NOOR')
      ? brandName
      : rawTitle;
  const rawCanonical = seo?.canonical_url?.replace(/\/+$/, '') || '';
  const resolvedSiteUrl = rawCanonical && !rawCanonical.includes('noorcinema.com') ? rawCanonical : siteUrl;

  return {
    siteName: resolvedSiteName,
    siteUrl: resolvedSiteUrl,
    siteDescription: (seo?.meta_description || '').replace(/NOOR Islamic Cinema/g, brandName),
    cmsPages,
  };
}
