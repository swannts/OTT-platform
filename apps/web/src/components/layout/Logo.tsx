import React from 'react';
import Image from 'next/image';

export default function Logo({ className = '' }: { className?: string }) {
  const brandName = process.env.NEXT_PUBLIC_APP_NAME || 'tihd.tv';

  return (
    <div className={`flex items-center select-none group cursor-pointer ${className}`}>
      <Image
        src="/branding/tihd-monogram.png"
        alt={brandName}
        width={120}
        height={100}
        priority
        className="h-8 sm:h-9 w-auto object-contain transition-transform duration-200 group-hover:scale-[1.03]"
      />
      <span className="sr-only">{brandName}</span>
    </div>
  );
}
