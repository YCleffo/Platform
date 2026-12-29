import type { SupportedLocale } from './locales';

// This module also runs in the classic Web Push worker, without Vue or browser storage.
export const fallbackLocale = 'en';
export const notificationReceived = {
  en: 'You have a new notification',
  ru: 'У вас новое уведомление',
} as const satisfies Record<SupportedLocale, string>;

export function supportedLocale(value: string | null | undefined): SupportedLocale | undefined {
  if (!value) return;
  try {
    const language = new Intl.Locale(value).language;
    if (language === 'en' || language === 'ru') return language;
  } catch {
    // Unsupported or invalid locale tags fall through to the next source.
  }
}

export function readDeviceLocale(): SupportedLocale {
  const navigator = globalThis.navigator;
  for (const value of [navigator?.language, ...(navigator?.languages ?? [])]) {
    const locale = supportedLocale(value);
    if (locale) return locale;
  }
  return fallbackLocale;
}
