'use client';

import React, { createContext, useContext, useEffect, useCallback, useMemo, useSyncExternalStore } from 'react';
import { en, locales, type Locale, type TranslationKey, availableLocales } from '@/locales';
import { bnPhrases } from '@/locales/phrases';
import { api } from '@/lib/api';

interface LanguageContextType {
  locale: Locale;
  setLocale: (newLocale: Locale) => void;
  t: (key: TranslationKey, defaultText?: string) => string;
  tr: (englishText: string) => string;
  availableLocales: typeof availableLocales;
  isBangla: boolean;
}

const LanguageContext = createContext<LanguageContextType | undefined>(undefined);

const STORAGE_KEY = 'noor_locale';
const LOCALE_CHANGE_EVENT = 'noor-locale-change';
const englishTextKeys = new Map(
  Object.entries(en).map(([key, value]) => [value, key as TranslationKey]),
);

function subscribeToLocaleChanges(onChange: () => void) {
  window.addEventListener('storage', onChange);
  window.addEventListener(LOCALE_CHANGE_EVENT, onChange);
  return () => {
    window.removeEventListener('storage', onChange);
    window.removeEventListener(LOCALE_CHANGE_EVENT, onChange);
  };
}

function getStoredLocale(): Locale {
  try {
    const savedLocale = localStorage.getItem(STORAGE_KEY);
    if (savedLocale === 'en' || savedLocale === 'bn' || savedLocale === 'ar') return savedLocale;
  } catch {
    // Fall back to the cookie when localStorage is unavailable.
  }

  const cookieLocale = document.cookie.match(/(?:^|;\s*)noor_locale=(en|bn|ar)(?:;|$)/)?.[1];
  if (cookieLocale === 'en' || cookieLocale === 'ar') return cookieLocale;
  return 'bn';
}

function getDefaultLocale(): Locale {
  return 'bn';
}

export function LanguageProvider({ children }: { children: React.ReactNode }) {
  const locale = useSyncExternalStore(subscribeToLocaleChanges, getStoredLocale, getDefaultLocale);

  useEffect(() => {
    api.setLocale(locale);
    document.documentElement.lang = locale;
    document.documentElement.dir = locale === 'ar' ? 'rtl' : 'ltr';
  }, [locale]);

  const setLocale = useCallback((newLocale: Locale) => {
    api.setLocale(newLocale);
    document.documentElement.lang = newLocale;
    document.documentElement.dir = newLocale === 'ar' ? 'rtl' : 'ltr';

    try {
      localStorage.setItem(STORAGE_KEY, newLocale);
    } catch {
      // Cookie persistence can still work when localStorage is unavailable.
    }
    document.cookie = `${STORAGE_KEY}=${newLocale}; path=/; max-age=31536000; SameSite=Lax`;
    window.dispatchEvent(new Event(LOCALE_CHANGE_EVENT));
  }, []);

  const t = useCallback(
    (key: TranslationKey, defaultText?: string): string => {
      const activeDictionary = locales[locale];
      return activeDictionary?.[key] || defaultText || locales.en[key] || key;
    },
    [locale]
  );

  const tr = useCallback(
    (englishText: string): string => {
      if (locale === 'en') return englishText;
      const key = englishTextKeys.get(englishText);
      if (key && locales[locale]?.[key]) return locales[locale][key];
      if (locale === 'bn') return bnPhrases[englishText] || englishText;
      return englishText;
    },
    [locale],
  );

  const value = useMemo(
    () => ({
      locale,
      setLocale,
      t,
      tr,
      availableLocales,
      isBangla: locale === 'bn',
    }),
    [locale, setLocale, t, tr]
  );

  return (
    <LanguageContext.Provider value={value}>
      {children}
    </LanguageContext.Provider>
  );
}

export function useLanguage(): LanguageContextType {
  const context = useContext(LanguageContext);
  if (!context) {
    throw new Error('useLanguage must be used within a LanguageProvider');
  }
  return context;
}

export function useLocaleText(): (englishText: string) => string {
  return useLanguage().tr;
}
