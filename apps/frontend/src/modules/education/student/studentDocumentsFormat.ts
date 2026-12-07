export function formatBytes(value: number): string {
  return value < 1024
    ? `${value} B`
    : value < 1024 * 1024
      ? `${Math.round(value / 1024)} KB`
      : `${Math.round(value / 1024 / 1024)} MB`;
}

export function formatDate(value: string | null, locale: string): string {
  return value ? new Date(value).toLocaleString(locale) : '—';
}
