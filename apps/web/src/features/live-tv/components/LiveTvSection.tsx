'use client';

import React, { useEffect, useState, useMemo } from 'react';
import Image from 'next/image';
import { useAppDispatch, useAppSelector } from '@/store/hooks';
import {
  setSelectedChannel,
  setInitialLiveTvData,
  selectLiveTvState,
} from '@/store/slices/liveTvSlice';
import { VideoPlayer } from '@/features/player';
import { Radio, Tv, Clock } from 'lucide-react';
import { LiveChannel, LiveTvScheduleItem } from '@/types';
import { api } from '@/lib/api';
import { useLanguage , useLocaleText} from '@/providers';

function formatScheduleTime(iso: string, locale: string): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  const tag = locale === 'bn' ? 'bn-BD' : 'en-US';
  return date.toLocaleTimeString(tag, { hour: '2-digit', minute: '2-digit' });
}

interface LiveTvSectionProps {
  initialChannels: LiveChannel[];
}

export default function LiveTvSection({ initialChannels }: LiveTvSectionProps) {
  const tr = useLocaleText();
  const dispatch = useAppDispatch();
  const { t, locale } = useLanguage();
  const { channels: reduxChannels, selectedChannel } = useAppSelector(selectLiveTvState);
  const [playback, setPlayback] = useState<{ channelId: string | number; url: string; urlType: string; hasAccess: boolean } | null>(null);
  const [schedules, setSchedules] = useState<LiveTvScheduleItem[]>([]);
  const [scheduleTimestamp, setScheduleTimestamp] = useState<number>(0);

  const [selectedCategory, setSelectedCategory] = useState<string>('all');
  const [channelQuery, setChannelQuery] = useState('');

  useEffect(() => {
    if (initialChannels.length > 0) {
      dispatch(setInitialLiveTvData(initialChannels));
    }
  }, [dispatch, initialChannels]);

  const channels = useMemo(
    () => (reduxChannels.length > 0 ? reduxChannels : initialChannels),
    [reduxChannels, initialChannels]
  );

  useEffect(() => {
    try {
      const channelParam = new URLSearchParams(window.location.search).get('channel');
      if (channelParam && channels.length > 0) {
        const matched = channels.find((c) => String(c.id) === channelParam);
        if (matched) dispatch(setSelectedChannel(matched));
      }
    } catch {
      // Ignore query parsing issues
    }
  }, [channels, dispatch]);

  const channelCategories = useMemo(() => {
    const cats = Array.from(
      new Set(channels.map((ch) => String(ch.category || '').trim()).filter(Boolean))
    ).sort((a, b) => a.localeCompare(b));
    return ['all', ...cats];
  }, [channels]);

  const filteredChannels = useMemo(() => {
    return channels.filter((ch) => {
      if (selectedCategory !== 'all' && String(ch.category || '') !== selectedCategory) return false;
      if (channelQuery.trim()) {
        const name = String(ch.name_bn || ch.name_en || ch.name || '').toLowerCase();
        if (!name.includes(channelQuery.trim().toLowerCase())) return false;
      }
      return true;
    });
  }, [channels, selectedCategory, channelQuery]);

  const activeChannel = selectedChannel || filteredChannels[0] || channels[0] || null;
  const activeChannelId = activeChannel?.id;

  useEffect(() => {
    let cancelled = false;
    if (activeChannelId === undefined) return;

    api.getLiveTvDetails(activeChannelId)
      .then((result) => {
        if (cancelled) return;
        setPlayback({
          channelId: activeChannelId,
          url: result.video_qualities[0]?.url || result.details.server_url || '',
          urlType: result.video_qualities[0]?.url_type || result.details.stream_type || 'YouTube',
          hasAccess: result.details.has_content_access === true || result.details.has_content_access === 1,
        });
      })
      .catch(() => {
        if (!cancelled) setPlayback({ channelId: activeChannelId, url: '', urlType: 'YouTube', hasAccess: false });
      });

    return () => { cancelled = true; };
  }, [activeChannelId]);

  useEffect(() => {
    const controller = new AbortController();
    api.getLiveTvSchedules(undefined, controller.signal)
      .then((items) => {
        setScheduleTimestamp(Date.now());
        setSchedules(items);
      })
      .catch(() => {
        // Schedules are supplemental EPG metadata; keep player functional if unavailable.
      });
    return () => controller.abort();
  }, []);

  const scheduleByChannel = useMemo(() => {
    const map = new Map<string, { nowPlaying?: LiveTvScheduleItem; upNext?: LiveTvScheduleItem }>();
    const now = scheduleTimestamp;
    const sorted = [...schedules].sort(
      (a, b) => new Date(a.starts_at).getTime() - new Date(b.starts_at).getTime()
    );

    for (const item of sorted) {
      const key = String(item.channel_id);
      const entry = map.get(key) ?? {};
      const startMs = new Date(item.starts_at).getTime();
      const endMs = new Date(item.ends_at).getTime();

      if (!entry.nowPlaying && (item.status === 'live' || (startMs <= now && endMs > now))) {
        entry.nowPlaying = item;
      } else if (!entry.upNext && item.id !== entry.nowPlaying?.id && startMs > now) {
        entry.upNext = item;
      }
      map.set(key, entry);
    }
    return map;
  }, [schedules, scheduleTimestamp]);

  const activeEpg = activeChannelId !== undefined ? scheduleByChannel.get(String(activeChannelId)) : undefined;

  const getScheduleTitle = (item: LiveTvScheduleItem) => {
    return locale === 'bn' ? (item.title_bn || item.title) : item.title;
  };

  const activePlayback = playback?.channelId === activeChannel?.id ? playback : null;

  const getChannelName = (ch: LiveChannel) => {
    return locale === 'bn' ? (ch.name_bn || ch.name) : (ch.name_en || ch.name);
  };

  const getChannelDescription = (ch: LiveChannel) => {
    return locale === 'bn' ? (ch.description_bn || ch.description) : (ch.description_en || ch.description);
  };

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 select-none bg-[#090B0D]">
      <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-6">
        <div className="flex items-center space-x-3">
          <div className="w-10 h-10 rounded-lg bg-[#171B20] border border-white/[0.08] text-[#E5B45F] flex items-center justify-center">
            <Radio className="w-5 h-5" />
          </div>
          <div>
            <h1 className="text-2xl sm:text-3xl font-bold text-[#F5F5F5]">
              {t('live_tv_title', 'Live TV')}
            </h1>
            <p className="text-xs sm:text-sm text-[#A7ADB8]">
              {t('live_tv_desc', '24/7 live broadcasts and scheduled programming on tihd.tv.')}
            </p>
          </div>
        </div>

        <input
          type="text"
          value={channelQuery}
          onChange={(e) => setChannelQuery(e.target.value)}
          placeholder={tr('Filter channels...')}
          aria-label={tr('Filter channels')}
          className="w-full sm:w-56 h-10 px-3 rounded-lg bg-[#171B20] border border-white/[0.08] focus:border-[#E5B45F] text-xs text-[#F5F5F5] placeholder-[#777F89]"
        />
      </div>

      {channelCategories.length > 1 && (
        <div className="flex items-center gap-2 overflow-x-auto no-scrollbar pb-4">
          {channelCategories.map((cat) => {
            const active = selectedCategory === cat;
            return (
              <button
                key={cat}
                type="button"
                onClick={() => setSelectedCategory(cat)}
                className={`px-3.5 py-2 min-h-[38px] rounded-lg text-xs font-semibold whitespace-nowrap transition-colors cursor-pointer ${
                  active
                    ? 'bg-[#E5B45F] text-[#090B0D]'
                    : 'bg-[#171B20] hover:bg-[#20252C] text-[#A7ADB8] border border-white/[0.08]'
                }`}
              >
                {cat === 'all' ? tr('All Channels') : cat}
              </button>
            );
          })}
        </div>
      )}

      {/* Main Grid: Player on left, Channel Selector on right */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6 lg:gap-8">
        {/* Live Stream Player */}
        <div className="lg:col-span-2 space-y-4">
          {activeChannel ? (
            <div>
              {!activePlayback ? (
                <div className="aspect-video rounded-xl bg-[#101318] border border-white/[0.08] flex items-center justify-center text-[#A7ADB8]" role="status">
                  {t('loading_channel', 'Loading channel…')}
                </div>
              ) : <VideoPlayer
                key={`livetv:${activeChannel.id}`}
                contentId={activeChannel.id}
                contentType="livetv"
                title={getChannelName(activeChannel)}
                videoUrl={activePlayback?.url || ''}
                urlType={activePlayback?.urlType || 'YouTube'}
                hasAccess={activePlayback?.hasAccess === true}
                poster={activeChannel.poster_image}
                isLive={true}
              />}
              <div className="mt-4 bg-[#101318] border border-white/[0.08] p-4 sm:p-5 rounded-xl space-y-3" data-testid="channel-details-card">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <h2 className="text-base sm:text-xl font-bold text-[#F5F5F5] flex items-center gap-2 min-w-0">
                    <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-[#EF4444] text-white text-[10px] font-bold uppercase flex-shrink-0">
                      <span className="w-1.5 h-1.5 rounded-full bg-white animate-pulse" />
                      {tr('LIVE')}
                    </span>
                    <span className="truncate">{getChannelName(activeChannel)}</span>
                  </h2>
                  {activeChannel.category && (
                    <span className="text-xs bg-[#171B20] text-[#A7ADB8] px-3 py-1 rounded-lg font-medium border border-white/[0.08] whitespace-nowrap flex-shrink-0">
                      {activeChannel.category}
                    </span>
                  )}
                </div>
                {getChannelDescription(activeChannel) && (
                  <p className="text-xs sm:text-sm text-gray-300 leading-relaxed">
                    {getChannelDescription(activeChannel)}
                  </p>
                )}

                {(activeEpg?.nowPlaying || activeEpg?.upNext) && (
                  <div className="pt-3 mt-3 border-t border-white/10 grid grid-cols-1 sm:grid-cols-2 gap-3" data-testid="epg-now-next">
                    {activeEpg.nowPlaying && (
                      <div className="p-3 rounded-xl bg-emerald-500/10 border border-emerald-500/25 space-y-1">
                        <div className="flex items-center justify-between gap-2">
                          <span className="inline-flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-emerald-400">
                            <span className="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse" />
                            {tr("Now Playing")}
                          </span>
                          <span className="text-[11px] font-mono text-gray-300 flex items-center gap-1">
                            <Clock className="w-3 h-3 text-emerald-400" />
                            {formatScheduleTime(activeEpg.nowPlaying.starts_at, locale)} – {formatScheduleTime(activeEpg.nowPlaying.ends_at, locale)}
                          </span>
                        </div>
                        <p className="text-sm font-semibold text-white truncate">
                          {getScheduleTitle(activeEpg.nowPlaying)}
                        </p>
                      </div>
                    )}

                    {activeEpg.upNext && (
                      <div className="p-3 rounded-xl bg-white/[0.04] border border-white/10 space-y-1">
                        <div className="flex items-center justify-between gap-2">
                          <span className="text-[10px] font-bold uppercase tracking-wider text-[#E5B869]">
                            {tr("Up Next")}
                          </span>
                          <span className="text-[11px] font-mono text-gray-400 flex items-center gap-1">
                            <Clock className="w-3 h-3 text-[#E5B869]" />
                            {formatScheduleTime(activeEpg.upNext.starts_at, locale)}
                          </span>
                        </div>
                        <p className="text-sm font-semibold text-gray-200 truncate">
                          {getScheduleTitle(activeEpg.upNext)}
                        </p>
                      </div>
                    )}
                  </div>
                )}
              </div>
            </div>
          ) : (
            <div className="aspect-video bg-[#0c1218] border border-white/10 rounded-2xl flex items-center justify-center text-gray-400">
              {t('select_channel', 'Select a channel to start streaming')}
            </div>
          )}
        </div>

        {/* Live Channel Guide Rail */}
        <div className="space-y-4">
          <h3 className="text-sm font-bold text-[#A7ADB8] uppercase tracking-wider flex items-center space-x-2">
            <Tv className="w-4 h-4 text-[#E5B45F]" />
            <span>{t('channel_guide', 'Channel Guide')} ({filteredChannels.length})</span>
          </h3>

          <div className="space-y-2.5 max-h-[70vh] overflow-y-auto pr-1">
            {filteredChannels.map((channel) => {
              const isSelected = activeChannel?.id === channel.id;
              const channelTitle = getChannelName(channel);
              const channelImage = channel.poster_image || channel.thumbnail_image;
              return (
                <button
                  key={channel.id}
                  type="button"
                  onClick={() => dispatch(setSelectedChannel(channel))}
                  className={`w-full text-left p-3 min-h-[68px] rounded-xl transition-colors flex items-center space-x-3.5 border cursor-pointer ${
                    isSelected
                      ? 'bg-[#20252C] border-[#E5B45F]/60'
                      : 'bg-[#101318] hover:bg-[#171B20] border-white/[0.08]'
                  }`}
                >
                  {channelImage ? (
                    <Image
                      src={channelImage}
                      alt={channelTitle}
                      width={56}
                      height={56}
                      sizes="56px"
                      className="w-14 h-14 rounded-lg object-cover flex-shrink-0 bg-neutral-900 border border-white/10"
                    />
                  ) : (
                    <span className="w-14 h-14 rounded-lg flex items-center justify-center flex-shrink-0 bg-neutral-900 border border-white/10 text-[#E5B869]" aria-hidden="true">
                      <Radio className="w-6 h-6" />
                    </span>
                  )}
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center space-x-1.5">
                      <span className="w-1.5 h-1.5 rounded-full bg-red-500 animate-pulse" />
                      <span className="text-[10px] text-red-400 font-bold uppercase tracking-wider">
                        {tr("Live")}</span>
                    </div>
                    <h4 className="text-sm font-semibold text-white truncate mt-0.5">
                      {channelTitle}
                    </h4>
                    {channel.category && (
                      <span className="text-[10px] text-gray-400 truncate block">
                        {channel.category}
                      </span>
                    )}
                    {scheduleByChannel.get(String(channel.id))?.nowPlaying && (
                      <span className="text-[10px] text-[#E5B869] truncate block mt-0.5">
                        {tr("Now:")} {getScheduleTitle(scheduleByChannel.get(String(channel.id))!.nowPlaying!)}
                      </span>
                    )}
                  </div>
                </button>
              );
            })}
          </div>
        </div>
      </div>
    </div>
  );
}
