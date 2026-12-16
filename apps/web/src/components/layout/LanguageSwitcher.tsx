'use client';

import React, { useState, useRef, useEffect } from 'react';
import { useRouter } from 'next/navigation';
import { useLanguage , useLocaleText} from '@/providers';
import { Languages, Check, ChevronDown } from 'lucide-react';

interface LanguageSwitcherProps {
  variant?: 'pill' | 'dropdown' | 'compact';
  className?: string;
}

export default function LanguageSwitcher({
  variant = 'compact',
  className = '',
}: LanguageSwitcherProps) {
  const tr = useLocaleText();
  const router = useRouter();
  const { locale, setLocale, availableLocales } = useLanguage();
  const [isOpen, setIsOpen] = useState(false);
  const dropdownRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    function handleClickOutside(event: MouseEvent) {
      if (dropdownRef.current && !dropdownRef.current.contains(event.target as Node)) {
        setIsOpen(false);
      }
    }
    if (isOpen) {
      document.addEventListener('mousedown', handleClickOutside);
    }
    return () => {
      document.removeEventListener('mousedown', handleClickOutside);
    };
  }, [isOpen]);

  const activeLocale = availableLocales.find((l) => l.code === locale) || availableLocales[0];

  function changeLocale(nextLocale: (typeof availableLocales)[number]['code']) {
    setLocale(nextLocale);
    router.refresh();
  }

  if (variant === 'pill') {
    return (
      <div className={`inline-flex items-center p-0.5 rounded-full bg-white/[0.06] border border-white/10 ${className}`}>
        {availableLocales.map((l) => {
          const isActive = l.code === locale;
          return (
            <button
              key={l.code}
              type="button"
              onClick={() => changeLocale(l.code)}
              className={`px-2.5 py-1 text-xs font-semibold rounded-full transition-all cursor-pointer ${
                isActive
                  ? 'bg-[#E5B869] text-black shadow-sm'
                  : 'text-gray-400 hover:text-white'
              }`}
            >
              {l.label}
            </button>
          );
        })}
      </div>
    );
  }

  return (
    <div className={`relative flex-shrink-0 ${className}`} ref={dropdownRef}>
      <button
        type="button"
        onClick={() => setIsOpen(!isOpen)}
        className={`h-9 px-2.5 sm:px-3 rounded-lg flex items-center space-x-1.5 transition-colors cursor-pointer text-xs font-medium border flex-shrink-0 ${
          isOpen
            ? 'bg-[#20252C] border-[#E5B45F]/50 text-[#E5B45F]'
            : 'bg-transparent hover:bg-[#171B20] border-transparent hover:border-white/[0.08] text-[#F5F5F5]'
        }`}
        aria-label={tr("Change Language")}
        aria-expanded={isOpen}
      >
        <Languages className="w-4 h-4 text-[#A7ADB8] flex-shrink-0" strokeWidth={1.8} />
        <span className="font-semibold tracking-wide text-xs">{activeLocale.shortLabel}</span>
        <ChevronDown className={`w-3.5 h-3.5 text-[#A7ADB8] transition-transform ${isOpen ? 'rotate-180' : ''}`} />
      </button>

      {isOpen && (
        <div className="absolute ltr:right-0 rtl:left-0 mt-2 w-40 bg-[#171B20] rounded-xl shadow-2xl border border-white/[0.08] py-1.5 z-50">
          <div className="px-3 py-1 text-[10px] uppercase font-bold text-[#777F89] tracking-wider">
            {tr("Language / ভাষা")}</div>
          {availableLocales.map((l) => {
            const isActive = l.code === locale;
            return (
              <button
                key={l.code}
                type="button"
                onClick={() => {
                  changeLocale(l.code);
                  setIsOpen(false);
                }}
                className={`w-full flex items-center justify-between px-3 py-2 text-xs transition-colors cursor-pointer ${
                  isActive
                    ? 'text-[#E5B45F] bg-[#20252C] font-semibold'
                    : 'text-[#A7ADB8] hover:text-[#F5F5F5] hover:bg-[#20252C]/60'
                }`}
              >
                <div className="flex items-center space-x-2">
                  <span className="text-sm">{l.flag}</span>
                  <span>{l.label}</span>
                </div>
                {isActive && <Check className="w-3.5 h-3.5 text-[#E5B45F]" />}
              </button>
            );
          })}
        </div>
      )}
    </div>
  );
}
