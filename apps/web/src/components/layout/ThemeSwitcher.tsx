'use client';

import React from 'react';
import { Moon, Sun } from 'lucide-react';
import { useTheme, useLocaleText, type ResolvedTheme } from '@/providers';

interface ThemeSwitcherProps {
  variant?: 'radio' | 'pill';
  className?: string;
}

export default function ThemeSwitcher({ variant = 'radio', className = '' }: ThemeSwitcherProps) {
  const { resolvedTheme, setMode } = useTheme();
  const tr = useLocaleText();

  const options: Array<{ value: ResolvedTheme; label: string; Icon: typeof Sun }> = [
    { value: 'light', label: tr('Light'), Icon: Sun },
    { value: 'dark', label: tr('Dark'), Icon: Moon },
  ];

  const isCompact = variant === 'radio';

  return (
    <div
      role="radiogroup"
      aria-label={tr('Theme')}
      className={`inline-flex items-center rounded-lg border border-white/[0.12] bg-[#171B20] p-0.5 gap-0.5 ${className}`}
    >
      {options.map(({ value, label, Icon }) => {
        const active = resolvedTheme === value;
        return (
          <button
            key={value}
            type="button"
            role="radio"
            aria-checked={active}
            aria-label={label}
            title={label}
            onClick={() => setMode(value)}
            className={`inline-flex items-center justify-center rounded-md text-xs font-medium transition-all cursor-pointer ${
              isCompact ? 'w-7 h-7' : 'gap-1.5 px-2.5 py-1.5'
            } ${
              active
                ? 'bg-[#E5B45F] text-[#090B0D] font-bold shadow-sm'
                : 'text-[#A7ADB8] hover:text-[#F5F5F5]'
            }`}
          >
            <Icon className="w-3.5 h-3.5" />
            {!isCompact && <span>{label}</span>}
          </button>
        );
      })}
    </div>
  );
}
