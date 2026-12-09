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

  return {
    siteName: seo?.meta_title || 'OTT Platform',
    siteUrl: seo?.canonical_url?.replace(/\/+$/, '') || siteUrl,
    siteDescription: seo?.meta_description || '',
    cmsPages,
  };
}
