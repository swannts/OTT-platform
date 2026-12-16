'use client';

import Link from 'next/link';
import { Plan, PlanLimitation } from '@/types';
import { Crown, Check, Sparkles } from 'lucide-react';
import { Heading, Text } from '@/components/ui';
import { useLanguage, useLocaleText } from '@/providers';
import { formatBdt } from '@/lib/format-currency';

interface PricingSectionProps {
  initialPlans: Plan[];
}

export default function PricingSection({ initialPlans }: PricingSectionProps) {
  const tr = useLocaleText();
  const { locale } = useLanguage();
  const plans = initialPlans;
  const getPlanName = (plan: Plan) => plan.name_translations?.[locale] || plan.localized_name || plan.name;

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 select-none bg-[#090B0D]">
      {/* Header */}
      <div className="text-center max-w-3xl mx-auto mb-12 space-y-3">
        <div className="inline-flex items-center space-x-2 bg-[#171B20] border border-white/[0.08] text-[#E5B45F] text-xs font-semibold px-3 py-1 rounded-lg uppercase tracking-wider">
          <Sparkles className="w-3.5 h-3.5" />
          <span>{tr("tihd.tv Membership")}</span>
        </div>
        <Heading as="h1" size="hero" className="tracking-tight text-[#F5F5F5]">
          {tr("Choose Your Plan")}</Heading>
        <Text variant="subtitle" size="base" className="text-[#A7ADB8]">
          {tr("Stream series, documentaries, and live channels in high definition. BDT pricing via SSLCOMMERZ.")}</Text>
      </div>

      {/* Plan Cards Grid */}
      <div className="grid grid-cols-1 md:grid-cols-3 gap-6 max-w-6xl mx-auto items-stretch">
        {plans.map((plan) => {
          const planName = getPlanName(plan);
          const isFeatured = plan.identifier === 'premium' || plan.name?.toLowerCase().includes('vip');
          const currency = (plan as Plan & { currency?: string }).currency || 'BDT';
          return (
            <div
              key={plan.public_id}
              className={`relative rounded-xl p-7 flex flex-col justify-between transition-colors ${
                isFeatured
                  ? 'bg-[#171B20] border-2 border-[#E5B45F]'
                  : 'bg-[#101318] border border-white/[0.08] hover:border-white/[0.16]'
              }`}
            >
              {isFeatured && (
                <div className="absolute -top-3.5 left-1/2 -translate-x-1/2 bg-[#E5B45F] text-[#090B0D] font-bold text-[11px] px-3.5 py-0.5 rounded uppercase tracking-wider">
                  {tr("Featured Plan")}</div>
              )}

              <div>
                <div className="flex items-center justify-between mb-4">
                  <h3 className="text-xl font-bold text-[#F5F5F5]">{planName}</h3>
                  {isFeatured && <Crown className="w-5 h-5 text-[#E5B45F]" />}
                </div>

                <div className="flex items-baseline mb-4">
                  <span className="text-3xl sm:text-4xl font-bold text-[#F5F5F5]">
                    {formatBdt(plan.price, currency)}
                  </span>
                  <span className="text-[#A7ADB8] text-sm ml-2 font-medium">
                    /{plan.duration_value} {plan.duration}
                  </span>
                </div>

                {plan.description && (
                  <p className="text-xs text-[#A7ADB8] mb-6 leading-relaxed">
                    {plan.description}
                  </p>
                )}

                {/* Features List */}
                <ul className="space-y-3 mb-8">
                  {(plan.plan_type || []).map((rawFeat, idx: number) => {
                    const feat = rawFeat as Omit<PlanLimitation, 'limit'> & {
                      slug?: string;
                      limit?: string | Record<string, unknown> | { value?: string } | null;
                      limitation_value?: number | boolean;
                    };
                    const limitText =
                      typeof feat.limit === 'string'
                        ? feat.limit
                        : feat.limit && typeof feat.limit === 'object' && 'value' in feat.limit && typeof feat.limit.value === 'string'
                          ? feat.limit.value
                          : null;
                    const slug = String(feat.slug || '').toLowerCase();
                    const label =
                      feat.limitation_title ||
                      (slug === 'ads'
                        ? Number(feat.limitation_value) === 0
                          ? tr('Ad-free experience')
                          : tr('Standard ads')
                        : slug === 'device-limit'
                          ? `${tr('Devices')}: ${limitText || String(feat.limitation_value ?? 1)}`
                          : slug === 'profile-limit'
                            ? `${tr('Profiles')}: ${limitText || String(feat.limitation_value ?? 1)}`
                            : slug === 'max-video-quality'
                              ? `${tr('Max Quality')}: ${limitText || 'HD'}`
                              : slug
                                  .split('-')
                                  .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
                                  .join(' ') + (limitText ? `: ${limitText}` : ''));
                    return (
                      <li key={idx} className="flex items-center text-xs text-[#F5F5F5]">
                        <div className="w-4 h-4 rounded-full bg-[#E5B45F]/20 text-[#E5B45F] flex items-center justify-center mr-3 flex-shrink-0">
                          <Check className="w-2.5 h-2.5" />
                        </div>
                        <span>{label}</span>
                      </li>
                    );
                  })}
                </ul>
              </div>

              <Link
                href={`/checkout/${plan.public_id}`}
                className={`w-full py-3 min-h-[44px] rounded-lg font-bold text-center text-sm transition-colors flex items-center justify-center cursor-pointer ${
                  isFeatured
                    ? 'bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D]'
                    : 'bg-white/10 hover:bg-white/20 text-white border border-white/10'
                }`}
              >
                {tr("Get Started")}</Link>
            </div>
          );
        })}
      </div>
    </div>
  );
}
