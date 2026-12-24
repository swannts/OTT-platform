'use client';

import React from 'react';
import Link from 'next/link';
import Logo from './Logo';
import LanguageSwitcher from './LanguageSwitcher';
import ThemeSwitcher from './ThemeSwitcher';
import { getBrandName } from '@/config/env';
import { useLanguage, useLocaleText } from '@/providers';

interface FooterProps {
  cmsPages?: Array<{ id: number | string; slug: string; name: string; name_bn?: string | null }>;
  siteName?: string;
}

export default function Footer({ cmsPages = [], siteName = '' }: FooterProps) {
  const tr = useLocaleText();
  const { t, locale } = useLanguage();
  const displaySiteName = siteName.trim() || getBrandName();

  const socialLinks = [
    { label: 'YouTube', href: process.env.NEXT_PUBLIC_YOUTUBE_URL || '' },
    { label: 'Facebook', href: process.env.NEXT_PUBLIC_FACEBOOK_URL || '' },
    { label: 'Instagram', href: process.env.NEXT_PUBLIC_INSTAGRAM_URL || '' },
    { label: 'X', href: process.env.NEXT_PUBLIC_X_URL || '' },
  ].filter((item) => Boolean(item.href.trim()));

  return (
    <footer className="border-t border-white/[0.08] bg-[#090B0D] pt-10 pb-24 lg:pb-12 text-[#A7ADB8] text-xs mt-4 select-none">
      <div className="tihd-container space-y-10">
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-12 gap-8">
          {/* Brand Info */}
          <div className="col-span-2 sm:col-span-3 lg:col-span-4 space-y-3">
            <Link href="/" className="inline-block">
              <Logo />
            </Link>
            <p className="text-[#A7ADB8] leading-relaxed max-w-sm text-xs">
              {t(
                'tagline',
                displaySiteName
                  ? `${displaySiteName} is a streaming platform for Islamic, educational, and family-safe entertainment, live broadcasts, and curated series.`
                  : 'A streaming platform for Islamic, educational, and family-safe entertainment, live broadcasts, and curated series.'
              )}
            </p>
          </div>

          {/* Explore */}
          <div className="lg:col-span-2">
            <h4 className="text-[#F5F5F5] font-semibold mb-3 text-sm">{tr('Explore')}</h4>
            <ul className="space-y-2.5">
              <li><Link href="/tv-shows" className="hover:text-[#E5B45F] transition-colors">{t('nav_tv_shows', 'TV Shows')}</Link></li>
              <li><Link href="/movies" className="hover:text-[#E5B45F] transition-colors">{t('nav_movies', 'Movies')}</Link></li>
              <li><Link href="/live-tv" className="hover:text-[#E5B45F] transition-colors">{t('nav_live_tv', 'Live TV')}</Link></li>
              <li><Link href="/kids" className="hover:text-[#E5B45F] transition-colors">{tr('Kids')}</Link></li>
              <li><Link href="/explore" className="hover:text-[#E5B45F] transition-colors">{t('nav_explore', 'Explore')}</Link></li>
            </ul>
          </div>

          {/* Help & Account */}
          <div className="lg:col-span-2">
            <h4 className="text-[#F5F5F5] font-semibold mb-3 text-sm">{tr('Help')}</h4>
            <ul className="space-y-2.5">
              <li><Link href="/pricing" className="hover:text-[#E5B45F] transition-colors">{t('nav_pricing', 'Plans & Pricing')}</Link></li>
              <li><Link href="/coming-soon" className="hover:text-[#E5B45F] transition-colors">{tr('Coming Soon')}</Link></li>
              <li><Link href="/blog" className="hover:text-[#E5B45F] transition-colors">{t('nav_journal', 'Journal')}</Link></li>
              <li><Link href="/library" className="hover:text-[#E5B45F] transition-colors">{tr('My Library')}</Link></li>
              <li><Link href="/pages/help-center" className="hover:text-[#E5B45F] transition-colors">{tr('Help Center')}</Link></li>
              <li><Link href="/pages/faq" className="hover:text-[#E5B45F] transition-colors">{tr('FAQ')}</Link></li>
            </ul>
          </div>

          {/* Legal */}
          <div className="lg:col-span-2">
            <h4 className="text-[#F5F5F5] font-semibold mb-3 text-sm">{tr('Legal')}</h4>
            <ul className="space-y-2.5">
              {cmsPages.map((p) => (
                <li key={p.id}>
                  <Link href={`/pages/${p.slug}`} className="hover:text-[#E5B45F] transition-colors">
                    {locale === 'bn' ? p.name_bn || p.name : p.name}
                  </Link>
                </li>
              ))}
              <li>
                <button
                  type="button"
                  onClick={() => window.dispatchEvent(new Event('noor-analytics-settings-open'))}
                  className="hover:text-[#E5B45F] transition-colors text-left cursor-pointer"
                >
                  {tr('Analytics preferences')}
                </button>
              </li>
            </ul>
          </div>

          {/* Follow Us (only rendered when configured) */}
          {socialLinks.length > 0 && (
            <div className="lg:col-span-2">
              <h4 className="text-[#F5F5F5] font-semibold mb-3 text-sm">{tr('Follow Us')}</h4>
              <ul className="space-y-2.5">
                {socialLinks.map((social) => (
                  <li key={social.label}>
                    <a
                      href={social.href}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="hover:text-[#E5B45F] transition-colors"
                    >
                      {social.label}
                    </a>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>

        {/* Bottom Copyright, Theme & Language Selector */}
        <div className="pt-6 border-t border-white/[0.08] flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <p className="text-[#777F89]">
            © {new Date().getFullYear()}
            {displaySiteName ? ` ${displaySiteName}.` : ''}{' '}
            {t('rights_reserved', 'All rights reserved.')}
          </p>
          <div className="flex flex-wrap items-center gap-3">
            <ThemeSwitcher variant="pill" />
            <LanguageSwitcher />
          </div>
        </div>
      </div>
    </footer>
  );
}
