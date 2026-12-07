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
  const tag = locale === 'bn' ? 'bn-BD' : locale === 'ar' ? 'ar-SA' : 'en-US';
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

  useEffect(() => {
    if (initialChannels.length > 0) {
      dispatch(setInitialLiveTvData(initialChannels));
    }
  }, [dispatch, initialChannels]);

  const channels = reduxChannels.length > 0 ? reduxChannels : initialChannels;
  const activeChannel = selectedChannel || channels[0] || null;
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
      .then((items) => setSchedules(items))
      .catch(() => {
        // Schedules are supplemental EPG metadata; keep player functional if unavailable.
      });
    return () => controller.abort();
  }, []);

  const scheduleByChannel = useMemo(() => {
    const map = new Map<string, { nowPlaying?: LiveTvScheduleItem; upNext?: LiveTvScheduleItem }>();
    const now = Date.now();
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
  }, [schedules]);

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
    <div className="min-h-screen pt-24 px-4 sm:px-6 lg:px-8 max-w-7xl mx-auto pb-20 select-none">
      <div className="flex items-center space-x-3 mb-6">
        <div className="w-10 h-10 rounded-xl bg-[#E5B869]/20 text-[#E5B869] flex items-center justify-center">
          <Radio className="w-5 h-5 animate-pulse" />
        </div>
        <div>
          <h1 className="text-2xl sm:text-3xl font-extrabold text-white">
            {t('live_tv_title', 'Live Islamic Television')}
          </h1>
          <p className="text-xs sm:text-sm text-gray-400">
            {t('live_tv_desc', '24/7 direct sacred broadcasts from Makkah Al-Mukarramah, Madinah Al-Munawwarah, and educational Islamic networks.')}
          </p>
        </div>
      </div>

      {/* Main Grid: Player on left, Channel Selector on right */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-8">
        {/* Live Stream Player */}
        <div className="lg:col-span-2 space-y-4">
          {activeChannel ? (
            <div>
              {!activePlayback ? (
                <div className="aspect-video rounded-2xl bg-[#0c1218] flex items-center justify-center text-gray-400" role="status">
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
              <div className="glass-card mt-4 bg-[#0c1218] border border-white/10 p-5 rounded-2xl space-y-2 shadow-lg" data-testid="channel-details-card">
                <div className="flex items-center justify-between">
                  <h2 className="text-xl font-bold text-white flex items-center space-x-2">
                    <span className="w-2.5 h-2.5 rounded-full bg-red-500 animate-ping inline-block mr-2" />
                    <span>{getChannelName(activeChannel)}</span>
                  </h2>
                  {activeChannel.category && (
                    <span className="text-xs bg-white/10 text-gray-300 px-3 py-1 rounded-full font-medium border border-white/5">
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
          <h3 className="text-sm font-bold text-gray-300 uppercase tracking-wider flex items-center space-x-2">
            <Tv className="w-4 h-4 text-[#E5B869]" />
            <span>{t('channel_guide', 'Channel Guide')} ({channels.length})</span>
          </h3>

          <div className="space-y-3 max-h-[70vh] overflow-y-auto pr-1">
            {channels.map((channel) => {
              const isSelected = activeChannel?.id === channel.id;
              const channelTitle = getChannelName(channel);
              const channelImage = channel.poster_image || channel.thumbnail_image;
              return (
                <button
                  key={channel.id}
                  type="button"
                  onClick={() => dispatch(setSelectedChannel(channel))}
                  className={`w-full text-left p-3 rounded-xl transition-all flex items-center space-x-3.5 border cursor-pointer ${
                    isSelected
                      ? 'bg-[#E5B869]/15 border-[#E5B869]/50 shadow-md'
                      : 'bg-[#0c1218] hover:bg-white/5 border-white/[0.08]'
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
