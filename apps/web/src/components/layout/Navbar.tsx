'use client';

import React, { useState, useEffect, useRef } from 'react';
import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import { useAuth, useLanguage, useLocaleText } from '@/providers';
import { api, normalizeMediaItem } from '@/lib/api';
import type { MediaItem } from '@/types';
import Logo from './Logo';
import NotificationDropdown from './NotificationDropdown';
import UserProfileDropdown from './UserProfileDropdown';
import LanguageSwitcher from './LanguageSwitcher';
import ThemeSwitcher from './ThemeSwitcher';
import { SafeImage } from '@/components/ui';
import { getPremiumSummary } from '@/lib/premium';
import {
  Search,
  ChevronDown,
  Tv,
  Menu,
  X,
  Film,
  Radio,
  BookOpen,
  Compass,
  Smile,
  Flame,
  Clock,
  LogIn,
  UserPlus,
  LogOut,
  Bookmark,
  Crown,
} from 'lucide-react';

const RECENT_SEARCHES_KEY = 'tihd_recent_searches';

export default function Navbar() {
  const tr = useLocaleText();
  const pathname = usePathname();
  const router = useRouter();
  const { user, subscription, logout } = useAuth();
  const { t, locale } = useLanguage();

  const [isScrolled, setIsScrolled] = useState(false);
  const [searchQuery, setSearchQuery] = useState('');
  const [searchFocused, setSearchFocused] = useState(false);
  const [suggestions, setSuggestions] = useState<MediaItem[]>([]);
  const [recentSearches, setRecentSearches] = useState<string[]>([]);
  const [isExploreOpen, setIsExploreOpen] = useState(false);
  const [isMobileMenuOpen, setIsMobileMenuOpen] = useState(false);
  const exploreTimeoutRef = useRef<NodeJS.Timeout | null>(null);
  const searchBoxRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    let ticking = false;
    const handleScroll = () => {
      if (!ticking) {
        window.requestAnimationFrame(() => {
          const currentY = window.scrollY;
          setIsScrolled((prev) => {
            if (!prev && currentY > 24) return true;
            if (prev && currentY < 10) return false;
            return prev;
          });
          ticking = false;
        });
        ticking = true;
      }
    };
    window.addEventListener('scroll', handleScroll, { passive: true });
    handleScroll();
    return () => window.removeEventListener('scroll', handleScroll);
  }, []);

  useEffect(() => {
    const timer = setTimeout(() => {
      try {
        const saved = JSON.parse(localStorage.getItem(RECENT_SEARCHES_KEY) || '[]');
        if (Array.isArray(saved)) setRecentSearches(saved.slice(0, 5));
      } catch {
        // Ignore storage read failures
      }
    }, 0);
    return () => clearTimeout(timer);
  }, []);

  useEffect(() => {
    const onClickOutside = (event: MouseEvent) => {
      if (searchBoxRef.current && !searchBoxRef.current.contains(event.target as Node)) {
        setSearchFocused(false);
      }
    };
    document.addEventListener('mousedown', onClickOutside);
    return () => document.removeEventListener('mousedown', onClickOutside);
  }, []);

  useEffect(() => {
    const q = searchQuery.trim();
    if (!searchFocused || q.length < 2) {
      return;
    }
    const timer = setTimeout(async () => {
      try {
        const raw = (await api.search(q)) as unknown as Record<string, unknown>;
        const collect = (bucket: unknown, fallbackType: string): MediaItem[] =>
          Array.isArray(bucket)
            ? (bucket as Record<string, unknown>[]).map((item) =>
                normalizeMediaItem({ ...item, type: (item.type as string) || fallbackType })
              )
            : [];
        const items: MediaItem[] = Array.isArray(raw)
          ? (raw as Record<string, unknown>[]).map((item) => normalizeMediaItem(item))
          : Array.isArray(raw?.data)
            ? (raw.data as Record<string, unknown>[]).map((item) => normalizeMediaItem(item))
            : [
                ...collect(raw?.movieList, 'movie'),
                ...collect(raw?.tvshowList, 'tvshow'),
                ...collect(raw?.videoList, 'video'),
                ...collect(raw?.movies, 'movie'),
                ...collect(raw?.tvshows, 'tvshow'),
              ];
        setSuggestions(items.slice(0, 5));
      } catch {
        setSuggestions([]);
      }
    }, 220);
    return () => clearTimeout(timer);
  }, [searchQuery, searchFocused]);

  const saveRecentSearch = (term: string) => {
    try {
      const next = [term, ...recentSearches.filter((r) => r !== term)].slice(0, 5);
      setRecentSearches(next);
      localStorage.setItem(RECENT_SEARCHES_KEY, JSON.stringify(next));
    } catch {
      // Ignore storage errors
    }
  };

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    const trimmed = searchQuery.trim();
    if (trimmed) {
      saveRecentSearch(trimmed);
      setSearchFocused(false);
      setIsMobileMenuOpen(false);
      router.push(`/search?q=${encodeURIComponent(trimmed)}`);
    }
  };

  const handleExploreEnter = () => {
    if (exploreTimeoutRef.current) clearTimeout(exploreTimeoutRef.current);
    setIsExploreOpen(true);
  };

  const handleExploreLeave = () => {
    exploreTimeoutRef.current = setTimeout(() => {
      setIsExploreOpen(false);
    }, 150);
  };

  const primaryDesktopLinks = [
    { label: t('nav_home', 'Home'), href: '/', match: (p: string) => p === '/' },
    { label: t('nav_tv_shows', 'TV Shows'), href: '/tv-shows', match: (p: string) => p.startsWith('/tv-shows') },
    { label: t('nav_movies', 'Movies'), href: '/movies', match: (p: string) => p.startsWith('/movies') },
    { label: t('nav_explore', 'Explore'), href: '/explore', hasDropdown: true, match: (p: string) => p.startsWith('/explore') || p.startsWith('/videos') || p.startsWith('/blog') },
    { label: t('nav_live_tv', 'Live TV'), href: '/live-tv', match: (p: string) => p.startsWith('/live-tv') },
    { label: tr('Kids'), href: '/kids', match: (p: string) => p.startsWith('/kids') },
  ];

  const exploreCategories = [
    {
      title: t('nav_curated_library', 'Cinema & Series'),
      items: [
        { label: t('nav_movies', 'Movies'), href: '/movies', icon: Film, desc: tr('Feature films & documentaries') },
        { label: t('nav_tv_shows', 'TV Shows'), href: '/tv-shows', icon: Tv, desc: tr('Multi-episode series') },
        { label: tr('Explore All'), href: '/explore', icon: Compass, desc: tr('Browse by genre & topic') },
        { label: tr('Coming Soon'), href: '/coming-soon', icon: Clock, desc: tr('Upcoming releases') },
      ],
    },
    {
      title: t('spiritual_wisdom', 'Knowledge & Family'),
      items: [
        { label: t('nav_waz', 'Waz & Bayan'), href: '/videos', icon: Flame, desc: tr('Scholar lectures & talks') },
        { label: t('nav_podcasts', 'Educational'), href: '/videos', icon: Radio, desc: tr('Learning & reflections') },
        { label: t('nav_kids', 'Kids & Family'), href: '/kids', icon: Smile, desc: tr('Age-appropriate family titles') },
        { label: t('nav_journal', 'Journal'), href: '/blog', icon: BookOpen, desc: tr('Editorial stories & articles') },
      ],
    },
  ];

  const mobileNavLinks = [
    { label: t('nav_home', 'Home'), href: '/' },
    { label: t('nav_tv_shows', 'TV Shows'), href: '/tv-shows' },
    { label: t('nav_movies', 'Movies'), href: '/movies' },
    { label: t('nav_explore', 'Explore'), href: '/explore' },
    { label: t('nav_live_tv', 'Live TV'), href: '/live-tv' },
    { label: tr('Kids'), href: '/kids' },
    { label: t('nav_waz', 'Waz & Bayan'), href: '/videos' },
    { label: t('nav_journal', 'Journal'), href: '/blog' },
    { label: t('nav_pricing', 'Plans'), href: '/pricing' },
    { label: t('nav_watchlist', 'My List'), href: '/watchlist' },
  ];

  const getSuggestionHref = (item: MediaItem) => {
    if (item.type === 'movie') return `/movies/${item.id}`;
    if (item.type === 'tvshow') return `/tv-shows/${item.id}`;
    return `/watch/${item.type || 'video'}/${item.id}`;
  };

  const isHeroOverlay = (pathname === '/' || pathname === '') && !isScrolled;

  return (
    <nav
      className={`${
        isHeroOverlay
          ? 'tihd-navbar-hero bg-gradient-to-b from-black/65 via-black/30 to-transparent'
          : 'tihd-navbar bg-[#090B0D]/95 shadow-[0_4px_20px_rgba(0,0,0,0.2)]'
      } fixed top-0 left-0 right-0 z-50 py-3 transition-colors duration-200`}
    >
      <div className="tihd-container">
        <div className={`flex items-center justify-between gap-4 ${isHeroOverlay ? 'tihd-media-scrim' : ''}`}>
          {/* Left: TIHD Golden Monogram + Primary Navigation */}
          <div className="flex items-center gap-6 xl:gap-8 min-w-0">
            <Link href="/" className="flex-shrink-0 flex items-center cursor-pointer">
              <Logo />
            </Link>

            <div
              className={`hidden lg:flex items-center gap-5 xl:gap-6 text-sm font-medium ${
                isHeroOverlay
                  ? 'rounded-full bg-black/35 backdrop-blur-md border border-white/15 px-5 py-1.5 shadow-lg'
                  : ''
              }`}
            >
              {primaryDesktopLinks.map((link) => {
                const isActive = link.match(pathname || '/');
                if (link.hasDropdown) {
                  return (
                    <div
                      key={link.href}
                      className="relative flex-shrink-0"
                      onMouseEnter={handleExploreEnter}
                      onMouseLeave={handleExploreLeave}
                    >
                      <Link
                        href={link.href}
                        onClick={() => setIsExploreOpen(false)}
                        className={`relative py-2 inline-flex items-center gap-1 whitespace-nowrap transition-colors ${
                          isActive || isExploreOpen ? 'text-[#E5B45F] font-semibold' : 'text-[#A7ADB8] hover:text-[#F5F5F5]'
                        }`}
                      >
                        <span>{link.label}</span>
                        <ChevronDown className={`w-3.5 h-3.5 transition-transform ${isExploreOpen ? 'rotate-180' : ''}`} />
                        {isActive && <span className="absolute bottom-0 left-0 right-0 h-0.5 bg-[#E5B45F] rounded-full" />}
                      </Link>

                      {isExploreOpen && (
                        <div className="absolute top-full -left-8 w-[480px] bg-[#171B20] rounded-xl p-5 shadow-2xl border border-white/[0.08] z-50 mt-2">
                          <div className="flex items-center justify-between pb-3 mb-3 border-b border-white/[0.08]">
                            <span className="text-xs font-semibold uppercase tracking-wider text-[#E5B45F]">
                              {t('nav_curated_library', 'Browse TIHD')}
                            </span>
                            <Link
                              href="/library"
                              onClick={() => setIsExploreOpen(false)}
                              className="inline-flex items-center gap-1.5 text-xs text-[#A7ADB8] hover:text-[#F5F5F5]"
                            >
                              <Bookmark className="w-3.5 h-3.5 text-[#E5B45F]" />
                              <span>{tr('My Library')}</span>
                            </Link>
                          </div>

                          <div className="grid grid-cols-2 gap-4">
                            {exploreCategories.map((cat) => (
                              <div key={cat.title} className="space-y-1">
                                <p className="text-[11px] font-semibold text-[#777F89] uppercase tracking-wider px-2.5 mb-1.5">
                                  {cat.title}
                                </p>
                                {cat.items.map((sub) => {
                                  const IconComponent = sub.icon;
                                  return (
                                    <Link
                                      key={sub.label}
                                      href={sub.href}
                                      onClick={() => setIsExploreOpen(false)}
                                      className="group flex items-start gap-2.5 p-2 rounded-lg hover:bg-[#20252C] transition-colors"
                                    >
                                      <div className="w-7 h-7 rounded-lg bg-[#101318] flex items-center justify-center flex-shrink-0 text-[#A7ADB8] group-hover:text-[#E5B45F]">
                                        <IconComponent className="w-3.5 h-3.5" />
                                      </div>
                                      <div className="min-w-0">
                                        <p className="text-xs font-semibold text-[#F5F5F5] group-hover:text-[#E5B45F] truncate">
                                          {sub.label}
                                        </p>
                                        <p className="text-[11px] text-[#777F89] truncate mt-0.5">{sub.desc}</p>
                                      </div>
                                    </Link>
                                  );
                                })}
                              </div>
                            ))}
                          </div>
                        </div>
                      )}
                    </div>
                  );
                }

                return (
                  <Link
                    key={link.href}
                    href={link.href}
                    className={`relative py-2 whitespace-nowrap transition-colors ${
                      isActive ? 'text-[#E5B45F] font-semibold' : 'text-[#A7ADB8] hover:text-[#F5F5F5]'
                    }`}
                  >
                    <span>{link.label}</span>
                    {isActive && <span className="absolute bottom-0 left-0 right-0 h-0.5 bg-[#E5B45F] rounded-full" />}
                  </Link>
                );
              })}
            </div>
          </div>

          {/* Right: Search, Language, Notifications, Profile, Subscribe */}
          <div className="flex items-center gap-2 sm:gap-3 flex-shrink-0">
            <div ref={searchBoxRef} className="relative hidden lg:block">
              <form onSubmit={handleSearchSubmit} className="relative group">
                <input
                  type="text"
                  value={searchQuery}
                  onFocus={() => setSearchFocused(true)}
                  onChange={(e) => {
                    const nextVal = e.target.value;
                    setSearchQuery(nextVal);
                    if (nextVal.trim().length < 2) setSuggestions([]);
                  }}
                  placeholder={t('search_placeholder', 'Search movies, series...')}
                  className="w-40 lg:w-48 focus:w-64 bg-[#171B20]/90 focus:bg-[#171B20] border border-white/[0.08] focus:border-[#E5B45F]/60 text-[#F5F5F5] placeholder-[#777F89] text-xs rounded-lg pl-9 pr-7 py-2 transition-all duration-200"
                />
                <Search className="w-4 h-4 text-[#A7ADB8] group-focus-within:text-[#E5B45F] absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                {searchQuery && (
                  <button
                    type="button"
                    onClick={() => {
                      setSearchQuery('');
                      setSuggestions([]);
                    }}
                    className="absolute right-2 top-1/2 -translate-y-1/2 text-[#777F89] hover:text-[#F5F5F5]"
                    aria-label={tr('Clear search')}
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                )}
              </form>

              {searchFocused && (suggestions.length > 0 || (searchQuery.trim().length < 2 && recentSearches.length > 0)) && (
                <div className="absolute right-0 mt-2 w-80 bg-[#171B20] border border-white/[0.08] rounded-xl shadow-2xl p-2 z-50">
                  {searchQuery.trim().length >= 2 && suggestions.length > 0 ? (
                    <div className="space-y-1">
                      <div className="px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wider text-[#777F89]">
                        {tr('Top matches')}
                      </div>
                      {suggestions.map((item) => {
                        const title = locale === 'bn' ? item.name_bn || item.name : item.name_en || item.name;
                        const img = item.poster_image || item.thumbnail_image || item.banner_image || '';
                        return (
                          <Link
                            key={`${item.type}-${item.id}`}
                            href={getSuggestionHref(item)}
                            onClick={() => {
                              saveRecentSearch(title || searchQuery.trim());
                              setSearchFocused(false);
                            }}
                            className="flex items-center gap-3 p-2 rounded-lg hover:bg-[#20252C] transition-colors"
                          >
                            <div className="w-12 h-8 rounded bg-[#101318] overflow-hidden flex-shrink-0">
                              {img ? (
                                <SafeImage src={img} alt={title || ''} className="w-full h-full object-cover" />
                              ) : null}
                            </div>
                            <div className="min-w-0">
                              <p className="text-xs font-medium text-[#F5F5F5] truncate">{title}</p>
                              <p className="text-[11px] text-[#777F89] capitalize truncate">{item.type}</p>
                            </div>
                          </Link>
                        );
                      })}
                    </div>
                  ) : (
                    <div className="space-y-1">
                      <div className="px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wider text-[#777F89]">
                        {tr('Recent searches')}
                      </div>
                      {recentSearches.map((term) => (
                        <button
                          key={term}
                          type="button"
                          onClick={() => {
                            setSearchQuery(term);
                            setSearchFocused(false);
                            router.push(`/search?q=${encodeURIComponent(term)}`);
                          }}
                          className="w-full flex items-center gap-2 px-2.5 py-1.5 rounded-lg text-xs text-[#A7ADB8] hover:text-[#F5F5F5] hover:bg-[#20252C] text-left"
                        >
                          <Clock className="w-3.5 h-3.5 text-[#777F89]" />
                          <span className="truncate">{term}</span>
                        </button>
                      ))}
                    </div>
                  )}
                </div>
              )}
            </div>

            <Link
              href="/search"
              className="lg:hidden w-10 h-10 rounded-lg flex items-center justify-center text-[#A7ADB8] hover:text-[#F5F5F5] hover:bg-[#171B20]"
              aria-label={tr('Search')}
            >
              <Search className="w-5 h-5" />
            </Link>

            <div className="hidden sm:block flex-shrink-0">
              <ThemeSwitcher variant="radio" />
            </div>

            <div className="hidden sm:block flex-shrink-0">
              <LanguageSwitcher />
            </div>

            <div className="hidden sm:block flex-shrink-0">
              <NotificationDropdown />
            </div>

            {user ? (
              <div className="flex-shrink-0">
                <UserProfileDropdown />
              </div>
            ) : (
              <Link
                href="/login"
                className="hidden sm:inline-flex items-center gap-1.5 h-9 px-3.5 rounded-lg border border-white/[0.12] bg-[#171B20] hover:bg-[#20252C] text-[#F5F5F5] text-xs font-semibold whitespace-nowrap"
              >
                <LogIn className="w-3.5 h-3.5" />
                <span>{t('sign_in', 'Sign In')}</span>
              </Link>
            )}

            {getPremiumSummary(user, subscription).isPremium ? (
              <Link
                href="/account/billing"
                className="hidden sm:inline-flex items-center gap-1.5 h-9 px-3 rounded-lg bg-[#E5B45F]/15 hover:bg-[#E5B45F]/25 border border-[#E5B45F]/45 text-[#E5B45F] text-xs font-bold transition-colors whitespace-nowrap flex-shrink-0"
                title={tr('Manage Membership')}
              >
                <Crown className="w-3.5 h-3.5" />
                <span>{getPremiumSummary(user, subscription).planName}</span>
              </Link>
            ) : (
              <Link
                href="/pricing"
                className="hidden sm:inline-flex items-center justify-center h-9 px-4 rounded-lg bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] text-xs font-bold transition-colors whitespace-nowrap flex-shrink-0"
              >
                {t('subscribe', 'Subscribe')}
              </Link>
            )}

            <button
              type="button"
              onClick={() => setIsMobileMenuOpen(!isMobileMenuOpen)}
              className="lg:hidden w-10 h-10 rounded-lg flex items-center justify-center bg-[#171B20] border border-white/[0.08] text-[#F5F5F5] cursor-pointer flex-shrink-0"
              aria-label={tr('Toggle Navigation Menu')}
              aria-expanded={isMobileMenuOpen}
            >
              {isMobileMenuOpen ? <X className="w-5 h-5" /> : <Menu className="w-5 h-5" />}
            </button>
          </div>
        </div>

        {/* Mobile Secondary Drawer */}
        {isMobileMenuOpen && (
          <div className="lg:hidden mt-3 pt-4 border-t border-white/[0.08] bg-[#101318] rounded-xl p-4 space-y-3 shadow-2xl">
            {!user ? (
              <div className="grid grid-cols-2 gap-2 pb-3 border-b border-white/[0.08]">
                <Link
                  href="/login"
                  onClick={() => setIsMobileMenuOpen(false)}
                  className="flex items-center justify-center gap-1.5 bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] font-bold text-xs py-2.5 min-h-[44px] rounded-lg"
                >
                  <LogIn className="w-3.5 h-3.5" />
                  <span>{t('sign_in', 'Sign In')}</span>
                </Link>
                <Link
                  href="/register"
                  onClick={() => setIsMobileMenuOpen(false)}
                  className="flex items-center justify-center gap-1.5 bg-[#171B20] border border-white/[0.12] text-[#F5F5F5] font-semibold text-xs py-2.5 min-h-[44px] rounded-lg"
                >
                  <UserPlus className="w-3.5 h-3.5 text-[#E5B45F]" />
                  <span>{t('sign_up', 'Sign Up')}</span>
                </Link>
              </div>
            ) : (
              <div className="flex items-center justify-between pb-3 border-b border-white/[0.08]">
                <div className="min-w-0">
                  <div className="flex items-center gap-2">
                    <p className="text-xs font-bold text-[#F5F5F5] truncate">{user.name || tr('Account')}</p>
                    {getPremiumSummary(user, subscription).isPremium && (
                      <span className="inline-flex items-center gap-1 rounded bg-[#E5B45F]/20 border border-[#E5B45F]/40 px-1.5 py-0.5 text-[10px] font-bold text-[#E5B45F] uppercase">
                        <Crown className="w-2.5 h-2.5" />
                        VIP
                      </span>
                    )}
                  </div>
                  <p className="text-[11px] text-[#777F89] truncate">{user.email}</p>
                </div>
                <div className="flex items-center gap-3">
                  <Link href="/account" onClick={() => setIsMobileMenuOpen(false)} className="text-xs font-semibold text-[#E5B45F]">
                    {tr('Account')}
                  </Link>
                  <button
                    type="button"
                    onClick={async () => {
                      setIsMobileMenuOpen(false);
                      await logout();
                      router.push('/');
                    }}
                    className="p-2 text-[#A7ADB8] hover:text-[#EF4444]"
                    aria-label={tr('Sign Out')}
                  >
                    <LogOut className="w-4 h-4" />
                  </button>
                </div>
              </div>
            )}

            <div className="flex items-center justify-between pb-2 border-b border-white/[0.08]">
              <span className="text-xs text-[#A7ADB8] font-medium">{t('language', 'Language')}</span>
              <LanguageSwitcher variant="pill" />
            </div>

            <div className="flex items-center justify-between pb-2 border-b border-white/[0.08]">
              <span className="text-xs text-[#A7ADB8] font-medium">{tr('Theme')}</span>
              <ThemeSwitcher variant="pill" />
            </div>

            <div className="grid grid-cols-2 gap-1.5">
              {mobileNavLinks.map((link) => (
                <Link
                  key={link.href}
                  href={link.href}
                  onClick={() => setIsMobileMenuOpen(false)}
                  className="block px-3 py-2.5 min-h-[44px] flex items-center text-xs font-medium text-[#A7ADB8] hover:text-[#E5B45F] hover:bg-[#171B20] rounded-lg"
                >
                  {link.label}
                </Link>
              ))}
            </div>

            {!subscription?.has_active_subscription && (
              <Link
                href="/pricing"
                onClick={() => setIsMobileMenuOpen(false)}
                className="flex items-center justify-center w-full bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D] text-xs font-bold py-3 min-h-[44px] rounded-lg"
              >
                {t('subscribe', 'Subscribe')}
              </Link>
            )}
          </div>
        )}
      </div>
    </nav>
  );
}
