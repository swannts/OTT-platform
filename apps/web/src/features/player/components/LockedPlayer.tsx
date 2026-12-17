'use client';

import React from 'react';
import Link from 'next/link';
import Image from 'next/image';
import { Lock, Sparkles, ShieldCheck } from 'lucide-react';
import { useLocaleText } from '@/providers';

interface LockedPlayerProps {
  title: string;
  poster?: string;
  access?: string;
  rentHref?: string;
  onSubscribeClick?: () => void;
}

export default function LockedPlayer({ title, poster, access, rentHref }: LockedPlayerProps) {
  const tr = useLocaleText();
  const isPpv = access === 'pay-per-view' || access === 'unlock';
  return (
    <div
      className="relative min-h-[300px] sm:min-h-0 sm:aspect-video w-full max-h-[85vh] bg-[#101318] rounded-2xl overflow-hidden flex items-center justify-center py-5 sm:py-0 border border-[#E5B869]/30 shadow-xl select-none"
      role="region"
      aria-label={tr("Locked Content Player")}
    >
      {/* Background Poster with Subtle Ambient Tint */}
      {poster && (
        <div className="absolute inset-0 pointer-events-none">
          <Image
            src={poster}
            alt={title}
            fill
            sizes="100vw"
            className="w-full h-full object-cover opacity-15 filter blur-md scale-105"
          />
          <div className="absolute inset-0 bg-[#090B0D]/60" />
        </div>
      )}

      {/* Golden Geometric Ambient Halo */}
      <div className="absolute w-72 h-72 rounded-full bg-[#E5B869]/15 filter blur-3xl pointer-events-none animate-pulse" />

      {/* Lock Card */}
      <div className="relative z-10 w-full max-w-md mx-3 sm:mx-4 p-4 sm:p-7 text-center space-y-3 sm:space-y-4 bg-[#171B20]/95 backdrop-blur-xl border border-[#E5B869]/35 rounded-2xl shadow-lg">
        <div className="w-11 h-11 sm:w-14 sm:h-14 rounded-xl sm:rounded-2xl bg-gradient-to-br from-[#E5B869]/25 to-[#E5B869]/10 border border-[#E5B869]/40 text-[#E5B869] flex items-center justify-center mx-auto">
          <Lock className="w-5 h-5 sm:w-7 sm:h-7" />
        </div>

        <div className="space-y-1.5 sm:space-y-2">
          <span className="inline-flex items-center space-x-1.5 px-2.5 sm:px-3 py-0.5 rounded-full text-[10px] sm:text-[11px] font-bold bg-[#E5B869]/15 text-[#E5B869] border border-[#E5B869]/35 uppercase tracking-wider">
            <Sparkles className="w-3 h-3 fill-current" />
            <span>{isPpv ? tr("Pay-Per-View Release") : tr("VIP Exclusive Content")}</span>
          </span>
          <h3 className="text-lg sm:text-2xl font-black text-[#F5F5F5] tracking-tight">
            {isPpv ? tr("Rental or Purchase Required") : tr("Subscription Required")}</h3>
          <p className="text-xs sm:text-sm text-[#A7ADB8] leading-relaxed max-w-sm mx-auto line-clamp-3 sm:line-clamp-none">
            &ldquo;{title}&rdquo; {isPpv
              ? tr("is available as a Pay-Per-View title. Complete your one-time BDT checkout with SSLCOMMERZ to unlock playback.")
              : tr("is reserved for tihd.tv VIP members. Unlock ad-free live broadcasts, 4K resolution, and exclusive documentary series.")}</p>
        </div>

        <div className="pt-1 sm:pt-2 flex flex-col sm:flex-row items-center justify-center gap-2.5 sm:gap-3">
          {isPpv && rentHref ? (
            <Link
              href={rentHref}
              className="w-full sm:w-auto flex-1 inline-flex items-center justify-center space-x-2 bg-gradient-to-r from-[#E5B869] to-[#d4a048] hover:from-[#f0c57d] hover:to-[#e5b869] text-[#090B0D] font-extrabold text-sm py-3 px-6 rounded-xl shadow-lg shadow-[#E5B869]/25 hover:shadow-[#E5B869]/40 transition-all duration-200 transform hover:scale-[1.02] active:scale-[0.98] cursor-pointer"
            >
              <Sparkles className="w-4 h-4 fill-current" />
              <span>{tr("Rent / Unlock Now")}</span>
            </Link>
          ) : (
            <Link
              href="/pricing"
              className="w-full sm:w-auto flex-1 inline-flex items-center justify-center space-x-2 bg-gradient-to-r from-[#E5B869] to-[#d4a048] hover:from-[#f0c57d] hover:to-[#e5b869] text-[#090B0D] font-extrabold text-sm py-3 px-6 rounded-xl shadow-lg shadow-[#E5B869]/25 hover:shadow-[#E5B869]/40 transition-all duration-200 transform hover:scale-[1.02] active:scale-[0.98] cursor-pointer"
            >
              <Sparkles className="w-4 h-4 fill-current" />
              <span>{tr("Upgrade to VIP")}</span>
            </Link>
          )}
          <div className="flex items-center space-x-1 text-xs text-[#777F89]">
            <ShieldCheck className="w-3.5 h-3.5 text-emerald-500" />
            <span>{isPpv ? tr("Instant BDT checkout") : tr("Cancel anytime")}</span>
          </div>
        </div>
      </div>
    </div>
  );
}
