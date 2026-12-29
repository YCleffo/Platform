export const SUPPORTED_LOCALES = ['en', 'ru'] as const;
export type SupportedLocale = (typeof SUPPORTED_LOCALES)[number];
export const LOCALE_NATIVE_NAMES = {
  en: 'English',
  ru: 'Русский',
} as const satisfies Record<SupportedLocale, string>;

export const LOCALE_TAGS = {
  en: 'en-US',
  ru: 'ru-RU',
} as const satisfies Record<SupportedLocale, string>;
