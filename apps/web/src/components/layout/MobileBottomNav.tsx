'use client';

import React from 'react';
import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { Home, Compass, Radio, Bookmark, User } from 'lucide-react';
import { useAuth, useLanguage } from '@/providers';

export default function MobileBottomNav() {
  const pathname = usePathname();
  const { user } = useAuth();
  const { t, tr } = useLanguage();

  if (pathname?.startsWith('/watch/')) {
    return null;
  }

  const items = [
    { label: t('nav_home', 'Home'), href: '/', icon: Home, match: (p: string) => p === '/' },
    { label: t('nav_explore', 'Explore'), href: '/explore', icon: Compass, match: (p: string) => p.startsWith('/explore') || p.startsWith('/movies') || p.startsWith('/tv-shows') || p.startsWith('/kids') },
    { label: t('nav_live_tv', 'Live TV'), href: '/live-tv', icon: Radio, match: (p: string) => p.startsWith('/live-tv') },
    { label: t('nav_my_list', 'My List'), href: '/watchlist', icon: Bookmark, match: (p: string) => p.startsWith('/watchlist') || p.startsWith('/library') },
    {
      label: tr('Account'),
      href: user ? '/account' : '/login',
      icon: User,
      match: (p: string) => p.startsWith('/account') || p.startsWith('/profiles') || p.startsWith('/login'),
    },
  ];

  return (
    <nav
      aria-label={tr('Mobile navigation')}
      className="lg:hidden fixed bottom-0 inset-x-0 z-40 border-t border-white/[0.08] bg-[#090B0D]/95 backdrop-blur-md pb-[env(safe-area-inset-bottom)]"
    >
      <div className="grid grid-cols-5 h-16">
        {items.map((item) => {
          const active = item.match(pathname || '/');
          const Icon = item.icon;
          return (
            <Link
              key={item.href}
              href={item.href}
              className={`flex flex-col items-center justify-center gap-1 min-h-[44px] text-[11px] font-medium transition-colors ${
                active ? 'text-[#E5B45F]' : 'text-[#A7ADB8] hover:text-[#F5F5F5]'
              }`}
            >
              <Icon className="w-5 h-5" strokeWidth={active ? 2.2 : 1.8} />
              <span className="truncate max-w-[68px]">{item.label}</span>
            </Link>
          );
        })}
      </div>
    </nav>
  );
}
