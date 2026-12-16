import React from 'react';
import type { Metadata } from 'next';
import { getBlogsDal, getBlogCategoriesDal } from '@/server/dal';
import { BlogSection } from '@/features/blog';
import { api } from '@/lib/api';
import { getSiteMeta } from '@/server/site-meta';

export const dynamic = 'force-dynamic';

export async function generateMetadata(): Promise<Metadata> {
  const [seo, siteMeta] = await Promise.all([api.getSeoSettings().catch(() => null), getSiteMeta()]);
  const title = `Journal & Stories | ${siteMeta.siteName}`;
  const description =
    (seo?.meta_description && seo.meta_description.replace(/NOOR Islamic Cinema/g, siteMeta.siteName)) ||
    `Explore articles, behind-the-scenes insights, and historical chronicles on ${siteMeta.siteName}.`;

  return {
    title,
    description,
    keywords:
      Array.isArray(seo?.meta_keywords) && seo.meta_keywords.length > 0
        ? ['Journal', ...seo.meta_keywords]
        : ['Islamic cinema blog', 'Halal entertainment articles', 'Islamic history chronicles', 'tihd.tv Journal'],
    openGraph: {
      title,
      description,
      url: '/blog',
      siteName: 'tihd.tv',
      type: 'website',
      images: seo?.seo_image ? [seo.seo_image] : [],
    },
    alternates: {
      canonical: '/blog',
    },
  };
}

export default async function BlogIndexPage() {
  const [blogsRes, categories] = await Promise.all([
    getBlogsDal({ per_page: 18 }),
    getBlogCategoriesDal(),
  ]);

  const posts = blogsRes?.data || [];

  // Schema.org Blog Microdata
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'Blog',
    name: 'tihd.tv Journal',
    description: 'Essays on Islamic history, cinema craft, and sacred storytelling.',
    url: 'https://tihd.tv/blog',
    publisher: {
      '@type': 'Organization',
      name: 'tihd.tv',
      url: 'https://tihd.tv',
    },
    blogPost: posts.map((p) => ({
      '@type': 'BlogPosting',
      headline: p.title,
      description: p.summary,
      url: `https://tihd.tv/blog/${p.slug}`,
      datePublished: p.published_at || p.created_at,
      author: {
        '@type': 'Person',
        name: p.author_name,
      },
    })),
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }}
      />
      <BlogSection initialPosts={posts} categories={categories} />
    </>
  );
}
