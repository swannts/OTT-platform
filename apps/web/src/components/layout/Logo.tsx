'use client';

import React from 'react';
import Image from 'next/image';
import { getBrandName } from '@/config/env';

export default function Logo({ className = '' }: { className?: string }) {
  const brandName = getBrandName();

  return (
    <div
      onContextMenu={(e) => e.preventDefault()}
      className={`flex items-center select-none group cursor-pointer ${className}`}
    >
      <Image
        src="/branding/tihd-logo-animated.png"
        alt={brandName}
        width={214}
        height={160}
        priority
        unoptimized
        draggable={false}
        className="tihd-animated-logo h-12 sm:h-14 w-auto object-contain pointer-events-none select-none transition-transform duration-200 group-hover:scale-[1.03]"
      />
      {brandName ? <span className="sr-only">{brandName}</span> : null}
    </div>
  );
}
