'use client';

import React, { useState, useSyncExternalStore } from 'react';
import Image from 'next/image';

interface BrandLoaderProps {
  label?: string;
  fullScreen?: boolean;
  className?: string;
}

const noopSubscribe = () => () => {};

function getPrefersStatic(): boolean {
  try {
    const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    const conn = (navigator as Navigator & { connection?: { saveData?: boolean; effectiveType?: string } }).connection;
    const slowConnection = Boolean(conn?.saveData || conn?.effectiveType === '2g' || conn?.effectiveType === 'slow-2g');
    return Boolean(reducedMotion || slowConnection);
  } catch {
    return false;
  }
}

/**
 * Branded TIHD loading state using the approved seamless animation with
 * instant poster fallback for reduced-motion, constrained connections, or video failure.
 */
export default function BrandLoader({
  label,
  fullScreen = false,
  className = '',
}: BrandLoaderProps) {
  const prefersStatic = useSyncExternalStore(noopSubscribe, getPrefersStatic, () => false);
  const [videoFailed, setVideoFailed] = useState(false);
  const useStaticFallback = prefersStatic || videoFailed;

  return (
    <div
      role="status"
      aria-live="polite"
      className={`flex flex-col items-center justify-center gap-3 ${
        fullScreen ? 'min-h-[70vh] w-full bg-[#090B0D]' : 'py-10 w-full'
      } ${className}`}
    >
      <div className="relative flex items-center justify-center w-24 h-20 rounded-xl overflow-hidden bg-[#090B0D]">
        {useStaticFallback ? (
          <Image
            src="/branding/tihd-monogram.png"
            alt="tihd.tv"
            width={120}
            height={100}
            priority
            className="h-14 w-auto object-contain"
          />
        ) : (
          <video
            src="/branding/tihd-loader.mp4"
            poster="/branding/tihd-monogram.png"
            autoPlay
            muted
            loop
            playsInline
            preload="metadata"
            onError={() => setVideoFailed(true)}
            className="w-full h-full object-contain mix-blend-screen"
            aria-hidden="true"
          />
        )}
      </div>
      {label ? (
        <p className="text-xs sm:text-sm font-medium text-[#A7ADB8]">{label}</p>
      ) : (
        <span className="sr-only">Loading tihd.tv</span>
      )}
    </div>
  );
}
