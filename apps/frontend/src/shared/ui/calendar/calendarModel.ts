import type { RouteLocationRaw } from 'vue-router';
import {
  addCalendarDays,
  addCalendarMonths,
  calendarMonthGridRange,
  calendarMonthRange,
  calendarWeek,
  formatCalendarDate,
  formatCalendarRange,
  monthKey,
  zonedDay,
} from '@/shared/formatting/calendar';

export const calendarModes = ['day', 'week', 'month', 'year', 'agenda'] as const;
export type AppCalendarMode = (typeof calendarModes)[number];
export interface AppCalendarPeriod {
  date: string;
  mode: AppCalendarMode;
  /** Inclusive end of an explicitly chosen range. */
  end?: string;
}

export interface AppCalendarItem {
  id: string;
  title: string;
  startsAt: string;
  endsAt: string;
  to?: RouteLocationRaw;
  movable?: boolean;
  label?: string;
  detail?: string;
  location?: string;
  tone?: 'accent' | 'neutral' | 'success' | 'muted';
}

export function calendarIncludesToday(period: AppCalendarPeriod, today: string): boolean {
  if (period.end) return period.date <= today && today <= period.end;
  if (period.mode === 'week') return calendarDays(period).includes(today);
  if (period.mode === 'year') return period.date.slice(0, 4) === today.slice(0, 4);
  if (period.mode === 'month' || period.mode === 'agenda')
    return monthKey(period.date) === monthKey(today);
  return period.date === today;
}

export function calendarMaxEnd(date: string, maxRangeDays?: number): string {
  return maxRangeDays === undefined
    ? addCalendarMonths(date, 3)
    : addCalendarDays(date, Math.max(0, Math.floor(maxRangeDays) - 1));
}

export function calendarDays(period: AppCalendarPeriod): string[] {
  return period.mode === 'week' ? calendarWeek(period.date) : [period.date];
}

/** The full month grid includes visible dates from neighboring months. */
export function calendarFetchRange(period: AppCalendarPeriod): { from: string; to: string } {
  const { date, end, mode } = period;
  if (end) return { from: date, to: end };
  if (mode === 'day') return { from: date, to: date };
  if (mode === 'week') {
    const days = calendarDays(period);
    return { from: days[0]!, to: days.at(-1)! };
  }
  if (mode === 'year')
    return { from: `${date.slice(0, 4)}-01-01`, to: `${date.slice(0, 4)}-12-31` };
  if (mode === 'agenda') return calendarMonthRange(date);
  return calendarMonthGridRange(Number(date.slice(0, 4)), Number(date.slice(5, 7)));
}

export function calendarPeriodLabel(
  period: AppCalendarPeriod,
  locale: string,
  compact = false,
): string {
  const { date, end, mode } = period;
  if (end || mode === 'week') {
    const { from, to } = calendarFetchRange(period);
    if (!compact) return formatCalendarRange(from, to, locale, { dateStyle: 'medium' });
    if (from.slice(0, 4) !== to.slice(0, 4)) {
      const options = { day: 'numeric', month: 'numeric', year: '2-digit' } as const;
      return `${formatCalendarDate(from, locale, options)} – ${formatCalendarDate(to, locale, options)}`;
    }
    return formatCalendarRange(from, to, locale, {
      day: 'numeric',
      month: monthKey(from) === monthKey(to) ? 'short' : 'numeric',
    });
  }
  if (mode === 'year') return formatCalendarDate(date, locale, { year: 'numeric' });
  if (mode === 'day')
    return formatCalendarDate(date, locale, { dateStyle: compact ? 'short' : 'full' });
  return formatCalendarDate(`${monthKey(date)}-01`, locale, {
    month: compact ? 'short' : 'long',
    year: 'numeric',
  });
}

export function shiftCalendarPeriod(
  period: AppCalendarPeriod,
  direction: -1 | 1,
  maxRangeDays?: number,
): AppCalendarPeriod {
  const { date, end, mode } = period;
  if (end) {
    const span = Math.round((Date.parse(end) - Date.parse(date)) / 86_400_000);
    const from = addCalendarDays(date, direction * (span + 1));
    const to = addCalendarDays(from, span);
    const max = calendarMaxEnd(from, maxRangeDays);
    return { date: from, mode, end: to <= max ? to : max };
  }
  return {
    mode,
    date:
      mode === 'day' || mode === 'week'
        ? addCalendarDays(date, direction * (mode === 'week' ? 7 : 1))
        : addCalendarMonths(date, direction * (mode === 'year' ? 12 : 1)),
  };
}

/** Without a provided set of days, an agenda displays each item on its starting date. */
/** Timed events end exclusively, so a lesson ending at midnight belongs to the previous day. */
export function calendarEventDays(
  item: Pick<AppCalendarItem, 'startsAt' | 'endsAt'>,
  timezone: string,
) {
  const start = Date.parse(item.startsAt);
  const end = Date.parse(item.endsAt);
  if (!Number.isFinite(start) || !Number.isFinite(end) || end < start) return null;
  const first = zonedDay(item.startsAt, timezone);
  const last = end > start ? zonedDay(new Date(end - 1).toISOString(), timezone) : first;
  return { first, last, start };
}

export function calendarItemsByDay(
  items: readonly AppCalendarItem[],
  timezone: string,
  days?: readonly string[],
): Map<string, AppCalendarItem[]> {
  const groups = new Map<string, AppCalendarItem[]>();
  const ordered = items
    .flatMap((item) => {
      const range = calendarEventDays(item, timezone);
      return range ? [{ item, ...range }] : [];
    })
    .sort((a, b) => a.start - b.start || a.item.id.localeCompare(b.item.id));
  for (const { item, first, last } of ordered) {
    for (const day of days ?? [first]) {
      if (day < first || day > last) continue;
      const group = groups.get(day);
      if (group) group.push(item);
      else groups.set(day, [item]);
    }
  }
  return groups;
}
