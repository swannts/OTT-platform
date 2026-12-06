import { en, type TranslationKey } from './en';
import { bn } from './bn';
import { ar } from './ar';

export type Locale = 'en' | 'bn' | 'ar';

export const locales: Record<Locale, Record<TranslationKey, string>> = {
  en,
  bn,
  ar,
};

export const availableLocales: { code: Locale; label: string; shortLabel: string; flag: string }[] = [
  { code: 'en', label: 'English', shortLabel: 'EN', flag: '🇬🇧' },
  { code: 'bn', label: 'বাংলা', shortLabel: 'BN', flag: '🇧🇩' },
  { code: 'ar', label: 'العربية', shortLabel: 'AR', flag: '🇸🇦' },
];

export { en, bn, ar };
export type { TranslationKey };

