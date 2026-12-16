import React from 'react';
import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import { getBlogPostDal } from '@/server/dal';
import { BlogPostDetail } from '@/features/blog';

interface BlogPostPageProps {
  params: Promise<{ slug: string }>;
}

export const dynamic = 'force-dynamic';

export async function generateMetadata({ params }: BlogPostPageProps): Promise<Metadata> {
  const { slug } = await params;
  const data = await getBlogPostDal(slug);

  if (!data?.post) {
    return {
      title: 'Story Not Found | tihd.tv Journal',
      description: 'The requested Islamic Cinema article could not be found.',
    };
  }

  const { post } = data;
  const title = post.seo_title || post.title;
  const description = post.seo_description || post.summary || 'Read this inspiring article on tihd.tv.';
  return {
    title: `${title} | tihd.tv Journal`,
    description,
    keywords: post.tags || ['Islamic cinema', 'tihd.tv Journal'],
    openGraph: {
      title: `${title} | tihd.tv Journal`,
      description,
      url: `https://tihd.tv/blog/${post.slug}`,
      siteName: 'tihd.tv',
      type: 'article',
      publishedTime: post.published_at,
      authors: [post.author_name],
      images: post.image_url
        ? [
            {
              url: post.image_url,
              width: 1200,
              height: 630,
              alt: post.title,
            },
          ]
        : [],
    },
    twitter: {
      card: 'summary_large_image',
      title: `${title} | tihd.tv Journal`,
      description,
      images: post.image_url ? [post.image_url] : [],
    },
    alternates: {
      canonical: `/blog/${post.slug}`,
    },
  };
}

export default async function BlogPostPage({ params }: BlogPostPageProps) {
  const { slug } = await params;
  const data = await getBlogPostDal(slug);

  if (!data?.post) {
    notFound();
  }

  const { post, related } = data;

  // Schema.org BlogPosting
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'BlogPosting',
    headline: post.title,
    description: post.seo_description || post.summary,
    image: post.image_url,
    datePublished: post.published_at || post.created_at,
    author: {
      '@type': 'Person',
      name: post.author_name,
    },
    publisher: {
      '@type': 'Organization',
      name: 'tihd.tv',
      url: 'https://tihd.tv',
    },
    mainEntityOfPage: {
      '@type': 'WebPage',
      '@id': `https://tihd.tv/blog/${post.slug}`,
    },
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd).replace(/</g, '\\u003c') }}
      />
      <BlogPostDetail post={post} related={related} />
    </>
  );
}
