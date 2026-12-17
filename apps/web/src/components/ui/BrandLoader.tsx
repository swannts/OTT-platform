'use client';

import React from 'react';
import Image from 'next/image';

interface BrandLoaderProps {
  label?: string;
  fullScreen?: boolean;
  className?: string;
}

let appHasBooted = false;

export function markAppBooted() {
  appHasBooted = true;
}

export function getAppHasBooted(): boolean {
  return appHasBooted;
}

/**
 * Branded TIHD loading state using the transparent golden monogram with
 * orbital spinner rings (100% transparent background in both Light & Dark modes).
 */
export default function BrandLoader({
  label,
  fullScreen = false,
  className = '',
}: BrandLoaderProps) {
  if (fullScreen && appHasBooted) {
    return null;
  }

  return (
    <div
      role="status"
      aria-live="polite"
      className={`flex flex-col items-center justify-center gap-5 ${
        fullScreen ? 'tihd-fullscreen-loader fixed inset-0 z-[9999] w-full' : 'py-10 w-full'
      } ${className}`}
    >
      <div className="relative flex items-center justify-center w-40 h-40 sm:w-48 sm:h-48">
        {/* Subtle rotating golden orbital rings */}
        <span
          aria-hidden="true"
          className="absolute inset-0 rounded-full border-2 border-[#E5B45F]/15 border-t-[#E5B45F] animate-spin"
          style={{ animationDuration: '1.4s' }}
        />
        <span
          aria-hidden="true"
          className="absolute inset-3 rounded-full border border-[#E5B45F]/10 border-b-[#E5B45F]/60 animate-spin"
          style={{ animationDuration: '2.4s', animationDirection: 'reverse' }}
        />

        <Image
          src="/branding/tihd-logo-animated.png"
          alt="tihd.tv"
          width={214}
          height={160}
          priority
          unoptimized
          draggable={false}
          className="tihd-animated-logo relative z-10 h-20 sm:h-24 w-auto object-contain pointer-events-none select-none"
        />
      </div>

      {label ? (
        <p className="text-xs sm:text-sm font-medium text-[#A7ADB8]">{label}</p>
      ) : (
        <span className="sr-only">Loading tihd.tv</span>
      )}
    </div>
  );
}
