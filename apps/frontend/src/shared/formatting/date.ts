function format(
  value: string | null | undefined,
  locale: string | undefined,
  options: Intl.DateTimeFormatOptions,
): string {
  if (value === null || value === undefined || value === '') return '—';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return '—';
  }
  try {
    return new Intl.DateTimeFormat(locale, options).format(date);
  } catch {
    return date.toISOString();
  }
}

/** Display-only date formatting. API values stay ISO-8601 strings. */
export function formatDate(
  value: string | null | undefined,
  locale?: string,
  timeZone?: string,
): string {
  return format(value, locale, { dateStyle: 'medium', timeZone });
}

export function formatDateTime(
  value: string | null | undefined,
  locale?: string,
  timeZone?: string,
): string {
  return format(value, locale, { dateStyle: 'medium', timeStyle: 'short', timeZone });
}
