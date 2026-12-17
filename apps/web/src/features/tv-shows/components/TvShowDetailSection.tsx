'use client';

import React, { useState } from 'react';
import Link from 'next/link';
import { ContentDetails, EpisodeItem } from '@/types';
import {
  Play,
  Star,
  Calendar,
  Tv,
  Plus,
  Check,
  Clock,
  Share2,
  ChevronRight,
  Info,
  Crown,
} from 'lucide-react';
import { useAuth } from '@/context/AuthContext';
import { useLanguage , useLocaleText} from '@/providers';
import { api } from '@/lib/api';
import { trackAnalyticsEvent } from '@/lib/analytics-telemetry';
import { getPremiumSummary } from '@/lib/premium';
import { ReviewSection } from '@/components/shared';
import { SafeImage } from '@/components/ui';
import { DEFAULT_FALLBACK_IMAGE } from '@/constants';

interface TvShowDetailSectionProps {
  initialShow: ContentDetails;
  initialEpisodes: EpisodeItem[];
}

export default function TvShowDetailSection({
  initialShow,
  initialEpisodes,
}: TvShowDetailSectionProps) {
  const tr = useLocaleText();
  const { user, subscription } = useAuth();
  const { isPremium } = getPremiumSummary(user, subscription);
  const { locale } = useLanguage();
  const [show] = useState<ContentDetails>(initialShow);
  const [episodes] = useState<EpisodeItem[]>(initialEpisodes);
  const [inWatchlist, setInWatchlist] = useState<boolean>(initialShow.is_watchlist || false);
  const [isUpdatingWatchlist, setIsUpdatingWatchlist] = useState(false);

  const displayName = locale === 'bn' ? (show.name_bn || show.name) : (show.name_en || show.name);
  const displayDescription = locale === 'bn' ? (show.description_bn || show.description) : (show.description_en || show.description);
  const [copiedShare, setCopiedShare] = useState(false);
  const [selectedSeason, setSelectedSeason] = useState<string>('all');

  const backdropUrl =
    (show.banner_image && show.banner_image.trim()) ||
    (show.poster_image && show.poster_image.trim()) ||
    DEFAULT_FALLBACK_IMAGE;

  const firstEpId = episodes[0]?.id;

  const handleToggleWatchlist = async () => {
    if (!user) {
      setInWatchlist(!inWatchlist);
      return;
    }
    setIsUpdatingWatchlist(true);
    try {
      if (inWatchlist) {
        await api.removeWatchlist(show.id);
        setInWatchlist(false);
      } else {
        await api.saveWatchlist(show.id, 'tvshow');
        setInWatchlist(true);
        trackAnalyticsEvent({
          event_category: 'content',
          event_type: 'content_watchlisted',
          content_type: 'tvshow',
          content_id: show.id,
        });
      }
    } catch (e) {
      console.error('Failed to toggle watchlist:', e);
      setInWatchlist(!inWatchlist);
    } finally {
      setIsUpdatingWatchlist(false);
    }
  };

  const handleShare = async () => {
    try {
      if (typeof navigator !== 'undefined' && navigator.clipboard) {
        await navigator.clipboard.writeText(window.location.href);
        setCopiedShare(true);
        setTimeout(() => setCopiedShare(false), 2500);
      }
    } catch {
      // Fallback ignore
    }
  };

  const genres = show.genre_data || [];
  const seasons = show.seasons || [];
  const visibleEpisodes = selectedSeason === 'all'
    ? episodes
    : episodes.filter((episode) => String(episode.season_id || '') === selectedSeason);
  const hasSeasonEpisodeCounts = seasons.length > 0 && seasons.every((season) => season.total_episodes !== undefined);
  const totalEpisodeCount = hasSeasonEpisodeCounts
    ? seasons.reduce((total, season) => total + (season.total_episodes || 0), 0)
    : episodes.length;
  const people = [
    ...(show.casts || []).map((person) => ({ ...person, role: person.role || 'Cast' })),
    ...(show.directors || []).map((person) => ({ ...person, role: person.role || 'Director' })),
  ];
  const accessLabel = show.access === 'paid'
    ? (isPremium ? tr('Included in VIP') : 'Subscription')
    : show.access === 'pay-per-view'
      ? 'Rental'
      : show.access === 'free'
        ? 'Free'
        : null;

  return (
    <div className="min-h-screen pb-24 select-none bg-[#090B0D] text-[#F5F5F5]">
      {/* 1. Immersive Cinema Hero Banner */}
      <div className="tihd-media-scrim relative w-full min-h-[58vh] sm:min-h-[68vh] lg:min-h-[74vh] flex items-end overflow-hidden pb-10 sm:pb-12 pt-20 sm:pt-24 bg-[#090B0D]">
        {/* Dynamic Backdrop */}
        <div className="absolute inset-0 z-0">
          <SafeImage
            src={backdropUrl}
            alt={show.name}
            blurhash={show.blurhash}
            className="w-full h-full object-cover object-center"
          />
          <div className="absolute inset-0 bg-gradient-to-t from-[#090B0D] via-[#090B0D]/60 to-transparent" />
          <div className="hidden sm:block absolute inset-0 bg-gradient-to-r from-[#090B0D]/95 via-[#090B0D]/75 to-transparent w-full md:w-3/5" />
        </div>

        {/* Content Details */}
        <div className="relative z-10 tihd-container w-full">
          <div className="max-w-3xl space-y-4">
            {/* Badges Row */}
            <div className="flex flex-wrap items-center gap-2 text-xs font-semibold">
              {accessLabel && (
                <span
                  className={`inline-flex items-center space-x-1.5 px-2.5 py-0.5 rounded font-bold uppercase tracking-wider text-[11px] ${
                    show.access === 'paid' && isPremium
                      ? 'bg-[#E5B45F]/15 border border-[#E5B45F]/45 text-[#E5B45F]'
                      : 'bg-[#E5B45F] text-[#090B0D]'
                  }`}
                >
                  {show.access === 'paid' && isPremium ? <Crown className="w-3.5 h-3.5" /> : <Tv className="w-3.5 h-3.5" />}
                  <span>{accessLabel}</span>
                </span>
              )}

              {show.imdb_rating && (
                <div className="flex items-center text-[#E5B45F] bg-[#171B20]/90 px-2.5 py-0.5 rounded border border-white/[0.08]">
                  <Star className="w-3.5 h-3.5 fill-current mr-1" />
                  <span className="font-bold">{show.imdb_rating}</span>
                </div>
              )}

              {show.release_year && (
                <div className="flex items-center text-[#A7ADB8]">
                  <Calendar className="w-3.5 h-3.5 mr-1" />
                  <span>{show.release_year}</span>
                </div>
              )}

              {show.content_rating && (
                <span className="text-xs text-[#F5F5F5] border border-white/20 px-2 py-0.5 rounded">{show.content_rating}</span>
              )}
            </div>

            {/* Title */}
            <h1 className="text-3xl sm:text-5xl lg:text-6xl font-bold tracking-tight text-[#F5F5F5] leading-[1.08]">
              {displayName}
            </h1>

            {/* Genres */}
            <div className="flex flex-wrap gap-1.5 sm:gap-2">
              {genres.map((g, idx) => (
                <span
                  key={idx}
                  className="text-xs text-[#A7ADB8] bg-[#171B20] border border-white/[0.08] px-3 py-1 rounded-lg"
                >
                  {g}
                </span>
              ))}
              {show.language && (
                <span className="text-xs text-[#A7ADB8] bg-[#171B20] border border-white/[0.08] px-3 py-1 rounded-lg">
                  {show.language}
                </span>
              )}
            </div>

            {/* Synopsis */}
            {displayDescription && (
              <p className="text-sm sm:text-base text-[#A7ADB8] leading-relaxed max-w-2xl line-clamp-3">
                {displayDescription}
              </p>
            )}

            {/* Primary Action Buttons */}
            <div className="flex flex-wrap items-center gap-3 pt-2">
              {firstEpId && (
                <Link
                  href={`/watch/episode/${firstEpId}`}
                  className="inline-flex items-center space-x-2 bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] font-bold px-6 py-3 min-h-[44px] rounded-lg transition-colors cursor-pointer text-sm"
                >
                  <Play className="w-4 h-4 fill-current" />
                  <span>{tr('Play Episode 1')}</span>
                </Link>
              )}

              <button
                type="button"
                onClick={handleToggleWatchlist}
                disabled={isUpdatingWatchlist}
                className="inline-flex items-center space-x-2 bg-[#171B20] hover:bg-[#20252C] text-[#F5F5F5] px-5 py-3 min-h-[44px] rounded-lg border border-white/[0.12] transition-colors text-sm font-semibold cursor-pointer"
              >
                {inWatchlist ? (
                  <Check className="w-4 h-4 text-[#E5B45F]" />
                ) : (
                  <Plus className="w-4 h-4" />
                )}
                <span>{inWatchlist ? 'In Watchlist' : 'Add to Watchlist'}</span>
              </button>

              <button
                type="button"
                onClick={handleShare}
                className="inline-flex items-center space-x-2 bg-[#171B20] hover:bg-[#20252C] text-[#A7ADB8] hover:text-[#F5F5F5] px-4 py-3 min-h-[44px] rounded-lg border border-white/[0.08] transition-colors text-sm font-medium cursor-pointer"
                title={tr('Share series link')}
              >
                <Share2 className="w-4 h-4" />
                <span>{copiedShare ? 'Link Copied!' : 'Share'}</span>
              </button>
            </div>
          </div>
        </div>
      </div>

      {/* 2. Main Content: Season & Episodes Showcase */}
      <div className="tihd-container mt-8 space-y-12">
        {/* Season Selector & Episodes Header */}
        <div className="border-b border-white/10 pb-6 space-y-4">
          <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div className="flex items-center space-x-3">
              <div className="w-10 h-10 rounded-xl bg-[#E5B869]/15 border border-[#E5B869]/30 flex items-center justify-center text-[#E5B869]">
                <Tv className="w-5 h-5" />
              </div>
              <div>
                <h2 className="text-xl sm:text-2xl font-black text-white tracking-tight">
                  {tr("Episodes & Chapters")}</h2>
                <p className="text-xs text-gray-400">
                  {tr("Select an episode to view synopsis, duration, and begin instant streaming")}</p>
              </div>
            </div>

            <div className="flex items-center space-x-2">
              <span className="text-xs font-semibold text-[#E5B869] bg-[#E5B869]/10 border border-[#E5B869]/30 px-3.5 py-1.5 rounded-full">
                {totalEpisodeCount} {totalEpisodeCount === 1 ? 'Episode' : 'Episodes'}
              </span>
            </div>
          </div>

          {seasons.length > 0 && (
            <div className="flex flex-wrap items-center gap-2 pt-2">
              <button
                type="button"
                onClick={() => setSelectedSeason('all')}
                className={`px-5 py-2 rounded-full text-xs font-bold transition-all ${selectedSeason === 'all' ? 'bg-[#E5B869] text-black' : 'bg-white/5 text-gray-400 border border-white/5'}`}
              >
                {tr("All Episodes")}</button>
              {seasons.map((season, index) => {
                const seasonId = String(season.id);
                const seasonName = season.name || (season.season_number ? `Season ${season.season_number}` : `Season ${index + 1}`);
                return (
                  <button
                    key={seasonId}
                    type="button"
                    onClick={() => setSelectedSeason(seasonId)}
                    className={`px-5 py-2 rounded-full text-xs font-bold transition-all ${selectedSeason === seasonId ? 'bg-[#E5B869] text-black' : 'bg-white/5 text-gray-400 border border-white/5'}`}
                  >
                    {seasonName}
                  </button>
                );
              })}
            </div>
          )}
        </div>

        {/* 3. Cinema-Grade Episode Cards List */}
        {visibleEpisodes.length === 0 ? (
          <div className="py-16 text-center text-gray-400 text-sm bg-white/[0.02] border border-white/5 rounded-3xl p-8">
            <Info className="w-8 h-8 text-gray-500 mx-auto mb-3" />
            <p className="text-white font-semibold">{tr("No episodes are available for this selection.")}</p>
          </div>
        ) : (
          <div className="grid grid-cols-1 gap-4 sm:gap-6">
            {visibleEpisodes.map((ep) => {
              const epThumb =
                (ep.poster_image && ep.poster_image.trim()) ||
                backdropUrl ||
                DEFAULT_FALLBACK_IMAGE;
              const cardClassName = `relative flex flex-col md:flex-row items-stretch gap-5 sm:gap-6 p-4 sm:p-5 rounded-2xl bg-[#0c1218]/90 border border-white/[0.07] transition-all duration-300 shadow-xl overflow-hidden ${ep.playback_available ? 'group hover:border-[#E5B869]/50 hover:bg-[#111922] cursor-pointer' : 'cursor-default opacity-90'}`;

              const cardContent = (
                <>
                  {/* Thumbnail Container (16:9 Cinema Aspect) */}
                  <div className="relative w-full md:w-72 lg:w-80 flex-shrink-0 aspect-video rounded-xl overflow-hidden bg-black/60 border border-white/10 group-hover:border-[#E5B869]/40 transition-colors shadow-inner">
                    <SafeImage
                      src={epThumb}
                      alt={ep.name}
                      blurhash={ep.blurhash}
                      className="w-full h-full object-cover object-center transform transition-transform duration-500 group-hover:scale-105"
                    />

                    {/* Gradient overlay */}
                    <div className="absolute inset-0 bg-gradient-to-t from-black/80 via-black/20 to-transparent pointer-events-none" />

                    {/* Episode Number Pill */}
                    <div className="absolute top-2.5 left-2.5 z-10 bg-black/85 backdrop-blur-md border border-[#E5B869]/40 text-[#E5B869] text-[10px] font-extrabold uppercase px-2.5 py-0.5 rounded-md tracking-wider shadow">
                      {ep.episode_number !== undefined ? `EPISODE ${ep.episode_number}` : 'EPISODE'}
                    </div>

                    {/* Duration Badge */}
                    {ep.duration && (
                      <div className="absolute bottom-2.5 right-2.5 z-10 flex items-center space-x-1 bg-black/80 backdrop-blur-md text-white text-[10px] font-bold px-2 py-0.5 rounded-md border border-white/10 shadow">
                        <Clock className="w-3 h-3 text-[#E5B869]" />
                        <span>{ep.duration}</span>
                      </div>
                    )}

                    {/* Play Overlay Button */}
                    {ep.playback_available && (
                      <div className="absolute inset-0 flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity duration-300 bg-black/40 backdrop-blur-[2px]">
                        <div className="w-12 h-12 rounded-full bg-[#E5B869] text-black flex items-center justify-center shadow-lg shadow-[#E5B869]/40 transform scale-90 group-hover:scale-100 transition-transform">
                          <Play className="w-5 h-5 fill-current ml-0.5" />
                        </div>
                      </div>
                    )}
                  </div>

                  {/* Metadata & Synopsis Column */}
                  <div className="flex-1 flex flex-col justify-between py-1 min-w-0">
                    <div className="space-y-2">
                      <div className="flex items-start justify-between gap-3">
                        <h3 className="text-base sm:text-lg font-black text-white group-hover:text-[#E5B869] transition-colors leading-snug">
                          {ep.name || (ep.episode_number !== undefined ? `Episode ${ep.episode_number}` : 'Episode')}
                        </h3>
                      </div>

                      {ep.description ? (
                        <p className="text-xs sm:text-sm text-gray-300 leading-relaxed font-normal">
                          {ep.description}
                        </p>
                      ) : null}
                    </div>

                    {/* Action & Quality Footer */}
                    <div className="flex items-center justify-between pt-4 mt-2 border-t border-white/5">
                      <div className="flex items-center space-x-3 text-xs text-gray-400">
                        <span className={`inline-flex items-center font-bold ${ep.playback_available ? 'text-[#E5B869] group-hover:underline' : 'text-gray-400'}`}>
                          {ep.playback_available ? <>{tr("Watch Episode")}<ChevronRight className="w-3.5 h-3.5 ml-0.5" /></> : tr("Coming soon · playback unavailable")}
                        </span>
                        {ep.access && <span className="capitalize text-gray-400">{ep.access}</span>}
                      </div>

                      {ep.duration && (
                        <span className="text-xs text-gray-400 font-medium">
                          {ep.duration}
                        </span>
                      )}
                    </div>
                  </div>
                </>
              );

              return ep.playback_available ? (
                <Link key={ep.id} href={`/watch/episode/${ep.id}`} className={cardClassName}>
                  {cardContent}
                </Link>
              ) : (
                <article key={ep.id} className={cardClassName}>
                  {cardContent}
                </article>
              );
            })}
          </div>
        )}

        {people.length > 0 && (
          <section className="pt-6 border-t border-white/10">
            <h2 className="text-xl font-bold text-white mb-4">{tr("Cast & Crew")}</h2>
            <ul className="flex flex-wrap gap-3">
              {people.map((person) => (
                <li key={`${person.role}-${person.id}`} className="px-4 py-2 rounded-xl bg-white/[0.04] border border-white/10">
                  <span className="text-white">{person.name}</span>
                  <span className="ml-2 text-xs text-gray-400">{person.role}</span>
                </li>
              ))}
            </ul>
          </section>
        )}

        {/* 5. Viewer Reviews & Star Ratings */}
        <ReviewSection
          contentId={show.id}
          contentType="tvshow"
          initialReviews={show.reviews}
        />
      </div>
    </div>
  );
}
