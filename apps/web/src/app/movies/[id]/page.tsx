import React from 'react';
import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import { getBrandName, getSiteUrl } from '@/config/env';
import { api } from '@/lib/api';
import { ContentDetails } from '@/types';
import { MovieDetailSection } from '@/features/movies';

export const revalidate = 60; // ISR cache for 60 seconds

interface PageProps {
  params: Promise<{ id: string }>;
  searchParams?: Promise<{ [key: string]: string | string[] | undefined }>;
}

async function getMovieData(id: string): Promise<ContentDetails | null> {
  try {
    const movie = await api.getContentDetails(id, 'movie');
    if (movie && movie.name) return movie;
  } catch (error) {
    console.error(`Failed to fetch movie ${id} on server:`, error);
  }

  return null;
}

export async function generateMetadata({ params }: PageProps): Promise<Metadata> {
  const { id } = await params;
  const movie = await getMovieData(id);
  const brandName = getBrandName();

  if (!movie) {
    return {
      title: brandName ? `Movie Not Found | ${brandName}` : 'Movie Not Found',
      description: brandName
        ? `The requested Islamic movie or documentary could not be found on ${brandName}.`
        : 'The requested Islamic movie or documentary could not be found.',
    };
  }

  const title = movie.seo?.meta_title || movie.meta_title || (brandName ? `${movie.name} - Watch on ${brandName}` : movie.name);
  const description =
    movie.seo?.meta_description ||
    movie.meta_description ||
    movie.description ||
    (brandName
      ? `Watch sacred Islamic movies, historical epics, and faith-inspired documentaries on ${brandName}.`
      : 'Watch sacred Islamic movies, historical epics, and faith-inspired documentaries.');

  const rawKeywords = movie.seo?.meta_keywords || movie.meta_keywords || movie.genre_data;
  const keywords = Array.isArray(rawKeywords)
    ? rawKeywords
    : typeof rawKeywords === 'string'
      ? rawKeywords.split(',').map((k) => k.trim()).filter(Boolean)
      : [movie.name, ...(movie.genre_data || [])];

  const imageUrl = movie.seo?.seo_image || movie.banner_image || movie.poster_image;
  const canonicalUrl = movie.seo?.canonical_url || movie.canonical_url || `/movies/${id}`;

  return {
    title,
    description,
    keywords,
    openGraph: {
      title,
      description,
      url: canonicalUrl,
      ...(brandName ? { siteName: brandName } : {}),
      type: 'video.movie',
      images: imageUrl
        ? [
            {
              url: imageUrl,
              width: 1200,
              height: 630,
              alt: movie.name,
            },
          ]
        : [],
      locale: 'en_US',
    },
    twitter: {
      card: 'summary_large_image',
      title,
      description,
      images: imageUrl ? [imageUrl] : [],
    },
    alternates: {
      canonical: canonicalUrl,
    },
    verification: {
      ...(movie.seo?.google_site_verification ? { google: movie.seo.google_site_verification } : {}),
    },
  };
}

export default async function MovieDetailPage({ params }: PageProps) {
  const { id } = await params;
  const movie = await getMovieData(id);

  if (!movie) {
    notFound();
  }

  const brandName = getBrandName();
  const siteUrl = getSiteUrl();

  // Schema.org Movie Rich Result
  const jsonLd = {
    '@context': 'https://schema.org',
    '@type': 'Movie',
    name: movie.name,
    description: movie.description,
    image: movie.poster_image || movie.banner_image,
    ...(movie.release_year ? { datePublished: String(movie.release_year) } : {}),
    duration: movie.duration,
    genre: movie.genre_data,
    ...(movie.language ? { inLanguage: movie.language } : {}),
    ...(brandName || siteUrl
      ? {
          provider: {
            '@type': 'Organization',
            ...(brandName ? { name: brandName } : {}),
            ...(siteUrl ? { url: siteUrl } : {}),
          },
        }
      : {}),
    ...(movie.imdb_rating && {
      aggregateRating: {
        '@type': 'AggregateRating',
        ratingValue: movie.imdb_rating,
        bestRating: '10',
        ...(movie.rating_count ? { ratingCount: movie.rating_count } : {}),
      },
    }),
    ...(movie.casts &&
      movie.casts.length > 0 && {
        actor: movie.casts.map((c) => ({
          '@type': 'Person',
          name: c.name,
        })),
      }),
  };

  return (
    <>
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }}
      />
      <MovieDetailSection initialMovie={movie} />
    </>
  );
}
