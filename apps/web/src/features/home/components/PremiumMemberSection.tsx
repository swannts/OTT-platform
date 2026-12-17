'use client';

import React from 'react';
import Link from 'next/link';
import { Crown, Sparkles, Check, ChevronRight, Bookmark } from 'lucide-react';
import type { MediaItem } from '@/types';
import { MediaRow } from '@/components/shared';
import { useAuth, useLanguage, useLocaleText } from '@/providers';
import { getPremiumSummary } from '@/lib/premium';

interface PremiumMemberSectionProps {
  vipItems: MediaItem[];
}

export default function PremiumMemberSection({ vipItems }: PremiumMemberSectionProps) {
  const { user, subscription } = useAuth();
  const { locale } = useLanguage();
  const tr = useLocaleText();
  const isBn = locale === 'bn';

  const { isPremium, planName, daysRemaining } = getPremiumSummary(user, subscription);
  if (!isPremium) return null;

  const firstName = (user?.name || '').trim().split(/\s+/)[0] || (isBn ? 'সদস্য' : 'Member');

  return (
    <div className="space-y-8 sm:space-y-11">
      {/* Premium Member Lounge Banner */}
      <section className="tihd-vip-lounge relative rounded-xl overflow-hidden bg-gradient-to-r from-[#171B20] via-[#12161C] to-[#0E1116] border border-[#E5B45F]/35 p-5 sm:p-7">
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-5">
          <div className="space-y-2.5">
            <div className="inline-flex items-center gap-2 rounded-full bg-[#E5B45F]/15 border border-[#E5B45F]/40 px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[#E5B45F]">
              <Crown className="w-3.5 h-3.5" />
              <span>{planName}</span>
              {daysRemaining !== null && (
                <span className="text-[#F5F5F5]/80 font-medium normal-case tracking-normal">
                  · {daysRemaining} {isBn ? 'দিন বাকি' : 'days left'}
                </span>
              )}
            </div>

            <h2 className="text-xl sm:text-2xl font-bold text-[#F5F5F5] tracking-tight">
              {isBn ? `স্বাগতম, ${firstName}` : `Welcome back, ${firstName}`}
            </h2>

            <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-[#A7ADB8]">
              <span className="inline-flex items-center gap-1.5">
                <Check className="w-3.5 h-3.5 text-[#E5B45F]" />
                {tr('Ad-free experience')}
              </span>
              <span className="inline-flex items-center gap-1.5">
                <Sparkles className="w-3.5 h-3.5 text-[#E5B45F]" />
                {isBn ? 'সকল ভিআইপি অরিজিনালস আনলকড' : 'All VIP Originals Unlocked'}
              </span>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2.5">
            <Link
              href="/library"
              className="inline-flex items-center gap-2 px-4 py-2.5 min-h-[44px] rounded-lg bg-[#20252C] hover:bg-[#2A3039] border border-white/[0.1] text-xs sm:text-sm font-semibold text-[#F5F5F5] transition-colors"
            >
              <Bookmark className="w-4 h-4 text-[#E5B45F]" />
              <span>{tr('My Library')}</span>
            </Link>
            <Link
              href="/account/billing"
              className="inline-flex items-center gap-1.5 px-4 py-2.5 min-h-[44px] rounded-lg bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] text-xs sm:text-sm font-bold transition-colors"
            >
              <span>{isBn ? 'মেম্বারশিপ পরিচালনা' : 'Manage Membership'}</span>
              <ChevronRight className="w-4 h-4" />
            </Link>
          </div>
        </div>
      </section>

      {/* VIP Included Exclusives Row */}
      {vipItems.length > 0 && (
        <MediaRow
          title={isBn ? 'আপনার ভিআইপি-তে অন্তর্ভুক্ত' : 'Included in Your VIP'}
          items={vipItems}
          moreHref="/movies"
          aspectRatio="poster"
        />
      )}
    </div>
  );
}
