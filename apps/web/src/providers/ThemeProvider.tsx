'use client';

import React, { createContext, useCallback, useContext, useEffect, useState } from 'react';

export type ThemeMode = 'system' | 'light' | 'dark';
export type ResolvedTheme = 'light' | 'dark';

export const THEME_STORAGE_KEY = 'tihd_theme_mode';

interface ThemeContextValue {
  mode: ThemeMode;
  resolvedTheme: ResolvedTheme;
  setMode: (mode: ThemeMode) => void;
  cycleMode: () => void;
}

const ThemeContext = createContext<ThemeContextValue | undefined>(undefined);

function isValidThemeMode(value: string | null): value is ThemeMode {
  return value === 'system' || value === 'light' || value === 'dark';
}

function getSystemTheme(): ResolvedTheme {
  if (typeof window === 'undefined') return 'dark';
  return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
}

function applyThemeClass(resolved: ResolvedTheme) {
  if (typeof document === 'undefined') return;
  const root = document.documentElement;
  root.classList.remove('light', 'dark');
  root.classList.add(resolved);
  root.style.colorScheme = resolved;
}

export function ThemeProvider({ children }: { children: React.ReactNode }) {
  const [mode, setModeState] = useState<ThemeMode>('system');
  const [resolvedTheme, setResolvedTheme] = useState<ResolvedTheme>('dark');

  useEffect(() => {
    let active = true;

    const syncFromStorageAndMedia = () => {
      let stored: ThemeMode = 'system';
      try {
        const raw = window.localStorage.getItem(THEME_STORAGE_KEY);
        if (isValidThemeMode(raw)) stored = raw;
      } catch {
        // Ignore storage errors in restricted contexts
      }

      const resolved = stored === 'system' ? getSystemTheme() : stored;
      applyThemeClass(resolved);

      Promise.resolve().then(() => {
        if (!active) return;
        setModeState(stored);
        setResolvedTheme(resolved);
      });
    };

    syncFromStorageAndMedia();

    const mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');
    const handleMediaChange = () => {
      let currentStored: ThemeMode = 'system';
      try {
        const raw = window.localStorage.getItem(THEME_STORAGE_KEY);
        if (isValidThemeMode(raw)) currentStored = raw;
      } catch {
        // Ignore
      }
      if (currentStored !== 'system') return;
      const nextResolved = mediaQuery.matches ? 'dark' : 'light';
      applyThemeClass(nextResolved);
      setResolvedTheme(nextResolved);
    };

    mediaQuery.addEventListener('change', handleMediaChange);
    return () => {
      active = false;
      mediaQuery.removeEventListener('change', handleMediaChange);
    };
  }, []);

  const setMode = useCallback((nextMode: ThemeMode) => {
    try {
      window.localStorage.setItem(THEME_STORAGE_KEY, nextMode);
    } catch {
      // Ignore storage errors
    }
    const nextResolved = nextMode === 'system' ? getSystemTheme() : nextMode;
    applyThemeClass(nextResolved);
    setModeState(nextMode);
    setResolvedTheme(nextResolved);
  }, []);

  const cycleMode = useCallback(() => {
    const order: ThemeMode[] = ['system', 'light', 'dark'];
    const idx = order.indexOf(mode);
    const next = order[(idx + 1) % order.length];
    setMode(next);
  }, [mode, setMode]);

  return (
    <ThemeContext.Provider value={{ mode, resolvedTheme, setMode, cycleMode }}>
      {children}
    </ThemeContext.Provider>
  );
}

export function useTheme(): ThemeContextValue {
  const ctx = useContext(ThemeContext);
  if (!ctx) {
    throw new Error('useTheme must be used within a ThemeProvider');
  }
  return ctx;
}
