'use client';

import { useEffect, useRef, useState } from 'react';
import Hls from 'hls.js';
import type { DrmConfig } from '@/types';
import { api } from '@/lib/api';

interface UseHlsStreamOptions {
  src: string;
  autoPlay?: boolean;
  drm?: DrmConfig;
  onReady?: () => void;
  onError?: (err: unknown) => void;
}

export function useHlsStream(
  videoRef: React.RefObject<HTMLVideoElement | null>,
  { src, autoPlay = false, drm, onReady, onError }: UseHlsStreamOptions
) {
  const hlsRef = useRef<Hls | null>(null);
  const [activeHlsSource, setActiveHlsSource] = useState<string | null>(null);
  const isHlsActive = activeHlsSource === src;

  useEffect(() => {
    const video = videoRef.current;
    if (!video || !src) return;

    // Clean up previous HLS instance if any
    if (hlsRef.current) {
      hlsRef.current.destroy();
      hlsRef.current = null;
    }

    const isM3U8 = src.includes('.m3u8');

    // 1. Try Hls.js library if supported and stream is M3U8
    if (isM3U8 && Hls.isSupported()) {
      const hasDrm = Boolean(drm?.enabled && drm.license_url && drm.entitlement_token);
      const hls = new Hls({
        enableWorker: true,
        lowLatencyMode: true,
        backBufferLength: 90,
        ...(hasDrm && drm?.license_url && drm?.entitlement_token
          ? {
              emeEnabled: true,
              drmSystems: {
                'com.widevine.alpha': {
                  licenseUrl: drm.license_url,
                },
              },
              licenseXhrSetup: (xhr: XMLHttpRequest) => {
                xhr.setRequestHeader('X-DRM-Entitlement-Token', drm.entitlement_token!);
                const token = api.getBearerToken();
                if (token) {
                  xhr.setRequestHeader('Authorization', `Bearer ${token}`);
                }
              },
            }
          : {}),
      });

      hlsRef.current = hls;

      hls.loadSource(src);
      hls.attachMedia(video);

      hls.on(Hls.Events.MEDIA_ATTACHED, () => {
        setActiveHlsSource(src);
      });

      hls.on(Hls.Events.MANIFEST_PARSED, () => {
        onReady?.();
        if (autoPlay) {
          video.play().catch(() => {});
        }
      });

      hls.on(Hls.Events.ERROR, (_, data) => {
        if (data.fatal) {
          switch (data.type) {
            case Hls.ErrorTypes.NETWORK_ERROR:
              hls.startLoad();
              break;
            case Hls.ErrorTypes.MEDIA_ERROR:
              hls.recoverMediaError();
              break;
            default:
              hls.destroy();
              setActiveHlsSource(null);
              onError?.(data);
              break;
          }
        }
      });

      return () => {
        hls.destroy();
        hlsRef.current = null;
      };
    }

    // 2. Native HLS support (Safari iOS/macOS) or direct MP4/WebM file
    video.src = src;
    if (autoPlay) {
      video.play().catch(() => {});
    }

    return () => {
      video.src = '';
    };
  }, [src, autoPlay, drm, onReady, onError, videoRef]);

  return {
    isHlsActive,
  };
}
