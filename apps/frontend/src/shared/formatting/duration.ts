import { formatUnit } from './number';

export function formatClockDuration(seconds: number): string {
  const whole = Number.isFinite(seconds) ? Math.max(0, Math.floor(seconds)) : 0;
  return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
}

/** A compact positive countdown for expiry times. */
export function formatRemainingDuration(milliseconds: number, locale: string): string {
  const totalMinutes = Math.floor(milliseconds / 60_000);
  const days = Math.floor(totalMinutes / 1440);
  const hours = Math.floor((totalMinutes % 1440) / 60);
  const minutes = totalMinutes % 60;
  if (days > 0) return `${formatUnit(days, 'day', locale)} ${formatUnit(hours, 'hour', locale)}`;
  if (hours > 0)
    return `${formatUnit(hours, 'hour', locale)} ${formatUnit(minutes, 'minute', locale)}`;
  return formatUnit(Math.max(1, minutes), 'minute', locale);
}

export function formatUpcomingDuration(minutes: number, locale: string): string {
  const relative = new Intl.RelativeTimeFormat(locale, { style: 'short' });
  if (minutes >= 1440) return relative.format(Math.ceil(minutes / 1440), 'day');
  if (minutes % 60 === 0) return relative.format(minutes / 60, 'hour');
  return relative.format(minutes, 'minute');
}
