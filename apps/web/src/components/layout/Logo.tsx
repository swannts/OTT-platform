'use client';

import React, { useState, useSyncExternalStore } from 'react';
import Image from 'next/image';

const noopSubscribe = () => () => {};

function getPrefersReducedMotion(): boolean {
  try {
    return Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches);
  } catch {
    return false;
  }
}

export default function Logo({ className = '' }: { className?: string }) {
  const brandName = process.env.NEXT_PUBLIC_APP_NAME || 'tihd.tv';
  const prefersReducedMotion = useSyncExternalStore(noopSubscribe, getPrefersReducedMotion, () => false);
  const [videoFailed, setVideoFailed] = useState(false);

  return (
    <div className={`flex items-center select-none group cursor-pointer ${className}`}>
      {prefersReducedMotion || videoFailed ? (
        <Image
          src="/branding/tihd-monogram.png"
          alt={brandName}
          width={120}
          height={100}
          priority
          className="h-9 sm:h-10 w-auto object-contain transition-transform duration-200 group-hover:scale-[1.03]"
        />
      ) : (
        <video
          src="/branding/tihd-loader.mp4"
          poster="/branding/tihd-monogram.png"
          autoPlay
          muted
          loop
          playsInline
          preload="auto"
          onError={() => setVideoFailed(true)}
          className="h-9 sm:h-10 w-auto object-contain mix-blend-screen transition-transform duration-200 group-hover:scale-[1.03]"
          aria-label={brandName}
        />
      )}
      <span className="sr-only">{brandName}</span>
    </div>
  );
}
