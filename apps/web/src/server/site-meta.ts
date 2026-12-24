import 'server-only';

import { getBrandName, getSiteUrl } from '@/config/env';
import { api } from '@/lib/api';

export interface SiteMeta {
  siteName: string;
  siteUrl: string;
  siteDescription: string;
  cmsPages: Array<{ id: number | string; slug: string; name: string; name_bn?: string | null }>;
}

export async function getSiteMeta(locale?: string): Promise<SiteMeta> {
  const siteUrl = getSiteUrl();
  const [seoRes, pagesRes] = await Promise.allSettled([
    api.getSeoSettings(),
    api.getPages(locale),
  ]);

  const seo = seoRes.status === 'fulfilled' ? seoRes.value : null;
  const cmsPages = pagesRes.status === 'fulfilled' && Array.isArray(pagesRes.value) ? pagesRes.value : [];

  const brandName = getBrandName();
  const rawTitle = (seo?.meta_title || '').trim();
  const resolvedSiteName = rawTitle || brandName;
  const rawCanonical = (seo?.canonical_url || '').trim().replace(/\/+$/, '');
  const resolvedSiteUrl = rawCanonical || siteUrl;

  return {
    siteName: resolvedSiteName,
    siteUrl: resolvedSiteUrl,
    siteDescription: (seo?.meta_description || '').trim(),
    cmsPages,
  };
}
