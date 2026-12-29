/** Calendar dates are timezone-free; instants are formatted in the account timezone. */

function utcNoon(year: number, month: number, day: number): Date {
  const value = new Date(0);
  value.setUTCHours(12, 0, 0, 0);
  value.setUTCFullYear(year, month - 1, day);
  return value;
}

function parts(date: string): { year: number; month: number; day: number } {
  return {
    year: Number(date.slice(0, 4)),
    month: Number(date.slice(5, 7)),
    day: Number(date.slice(8, 10)),
  };
}

function iso(value: Date): string {
  return value.toISOString().slice(0, 10);
}

export function addCalendarDays(date: string, days: number): string {
  const value = new Date(`${date}T12:00:00Z`);
  value.setUTCDate(value.getUTCDate() + days);
  return value.toISOString().slice(0, 10);
}

export function calendarWeek(date: string): string[] {
  return calendarWeekFrom(date, 1);
}

export function calendarWeekFrom(date: string, firstDay = 1): string[] {
  const day = new Date(`${date}T12:00:00Z`).getUTCDay();
  const monday = addCalendarDays(date, -((day - firstDay + 7) % 7));
  return Array.from({ length: 7 }, (_, index) => addCalendarDays(monday, index));
}

export function daysInMonth(year: number, month: number): number {
  return utcNoon(year, month + 1, 0).getUTCDate();
}

export function monthKey(date: string): string {
  return date.slice(0, 7);
}

export function monthStart(date: string): string {
  return `${date.slice(0, 7)}-01`;
}

export function monthEnd(date: string): string {
  const { year, month } = parts(date);
  return `${date.slice(0, 7)}-${String(daysInMonth(year, month)).padStart(2, '0')}`;
}

/** Add calendar months without letting a short target month overflow into the next one. */
export function addCalendarMonths(date: string, months: number): string {
  const { year, month, day } = parts(date);
  const total = year * 12 + (month - 1) + months;
  const nextYear = Math.floor(total / 12);
  const nextMonth = (((total % 12) + 12) % 12) + 1;
  if (nextYear < 1 || nextYear > 9999) return date;
  return iso(utcNoon(nextYear, nextMonth, Math.min(day, daysInMonth(nextYear, nextMonth))));
}

/** Clamp the day-of-month when moving to another month. */
export function dateInMonth(date: string, month: string): string {
  const { day } = parts(date);
  const year = Number(month.slice(0, 4));
  const value = Number(month.slice(5, 7));
  if (!Number.isInteger(year) || !Number.isInteger(value) || value < 1 || value > 12) return date;
  return `${month}-${String(Math.min(day, daysInMonth(year, value))).padStart(2, '0')}`;
}

/** Fixed six-row month grid; firstDay follows the locale. */
export function calendarMonthWeeks(year: number, month: number, firstDay = 1): string[][] {
  const first = iso(utcNoon(year, month, 1));
  const weekday = new Date(`${first}T12:00:00Z`).getUTCDay();
  const start = addCalendarDays(first, -((weekday - firstDay + 7) % 7));
  return Array.from({ length: 6 }, (_, week) =>
    Array.from({ length: 7 }, (_, day) => addCalendarDays(start, week * 7 + day)),
  );
}

/** The full six-week range rendered by a month grid. */
export function calendarMonthGridRange(
  year: number,
  month: number,
  firstDay = 1,
): { from: string; to: string } {
  const weeks = calendarMonthWeeks(year, month, firstDay);
  return { from: weeks[0]![0]!, to: weeks.at(-1)!.at(-1)! };
}

/** The first and last civil dates belonging to a month. */
export function calendarMonthRange(date: string): { from: string; to: string } {
  return { from: monthStart(date), to: monthEnd(date) };
}

/** Locale week start: 0 Sunday, 1 Monday. `Intl.Locale.weekInfo` covers edge locales. */
export function firstWeekday(locale: string): number {
  try {
    const value = new Intl.Locale(locale) as Intl.Locale & {
      weekInfo?: { firstDay: number };
      getWeekInfo?: () => { firstDay: number };
    };
    const info = value.weekInfo ?? value.getWeekInfo?.();
    if (info) return info.firstDay % 7;
  } catch {
    // Fall through to the stable language defaults below.
  }
  return /^en-(us|ca|ph)|^ja|^zh|^ko|^he/i.test(locale) ? 0 : 1;
}

export function formatCalendarDate(
  date: string,
  locale: string,
  options: Intl.DateTimeFormatOptions = {},
): string {
  return new Intl.DateTimeFormat(locale, { timeZone: 'UTC', ...options }).format(
    new Date(`${date}T12:00:00Z`),
  );
}

export function formatCalendarRange(
  from: string,
  to: string,
  locale: string,
  options: Intl.DateTimeFormatOptions,
): string {
  return new Intl.DateTimeFormat(locale, { ...options, timeZone: 'UTC' }).formatRange(
    new Date(`${from}T12:00:00Z`),
    new Date(`${to}T12:00:00Z`),
  );
}

export function formatCalendarMonth(month: string, locale: string): string {
  return formatCalendarDate(`${month}-01`, locale, { month: 'long', year: 'numeric' });
}

export function formatUtcOffset(instant: string, timezone: string): string {
  const offset = new Intl.DateTimeFormat('en', { timeZone: timezone, timeZoneName: 'shortOffset' })
    .formatToParts(new Date(instant))
    .find(({ type }) => type === 'timeZoneName')?.value;
  return offset?.replace('GMT', 'UTC') ?? timezone;
}

export const isTimeZone = (value: unknown): value is string => {
  if (typeof value !== 'string' || !value) return false;
  try {
    new Intl.DateTimeFormat('en', { timeZone: value });
    return true;
  } catch {
    return false;
  }
};

export function createZonedDateFormatter(
  locale: string,
  timezone?: string,
  weekday?: 'short' | 'long',
): Intl.DateTimeFormat {
  return new Intl.DateTimeFormat(locale, {
    timeZone: timezone,
    day: 'numeric',
    month: 'short',
    weekday,
  });
}

const dayKey = { year: 'numeric', month: '2-digit', day: '2-digit' } as const;

export function createZonedDayKeyFormatter(timezone?: string): Intl.DateTimeFormat {
  return new Intl.DateTimeFormat('en-CA', { timeZone: timezone, ...dayKey });
}

export function createZonedTimeFormatter(locale: string, timezone?: string): Intl.DateTimeFormat {
  return new Intl.DateTimeFormat(locale, {
    timeZone: timezone,
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function formatZonedTime(instant: string, locale: string, timezone?: string): string {
  return createZonedTimeFormatter(locale, timezone).format(new Date(instant));
}

export function formatZonedTimeRange(
  item: { startsAt: string; endsAt: string },
  locale: string,
  timezone: string,
): string {
  const start = formatZonedTime(item.startsAt, locale, timezone);
  if (Date.parse(item.startsAt) === Date.parse(item.endsAt)) return start;
  return `${start}–${formatZonedTime(item.endsAt, locale, timezone)}`;
}

export function isoToZonedDateTime(instant: string, timezone: string): string {
  const parts = Object.fromEntries(
    new Intl.DateTimeFormat('en-CA', {
      timeZone: timezone,
      ...dayKey,
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    })
      .formatToParts(new Date(instant))
      .map((part) => [part.type, part.value]),
  );
  return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

/** Calendar day for an instant in the account timezone. */
export function zonedDay(instant: string, timezone: string): string {
  return isoToZonedDateTime(instant, timezone).slice(0, 10);
}

/** Wall-clock minute of the day for an instant in the account timezone. */
export function zonedMinute(instant: string, timezone: string): number {
  const wall = isoToZonedDateTime(instant, timezone);
  return Number(wall.slice(11, 13)) * 60 + Number(wall.slice(14, 16));
}

/** Reject missing and repeated wall-clock times instead of silently moving a lesson. */
export function zonedDateTimeToIso(local: string, timezone: string): string {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(local))
    throw new RangeError('Invalid local date/time');
  const naive = Date.parse(`${local}:00Z`);
  if (!Number.isFinite(naive)) throw new RangeError('Invalid local date/time');
  const formatter = new Intl.DateTimeFormat('en-CA', {
    timeZone: timezone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
  });
  function wall(value: number): string {
    const parts = Object.fromEntries(
      formatter.formatToParts(value).map((part) => [part.type, part.value]),
    );
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}:${parts.second}`;
  }
  const candidates = new Set<string>();
  for (let hour = -36; hour <= 36; hour += 6) {
    const sample = naive + hour * 3600000;
    const offset = Date.parse(`${wall(sample)}Z`) - sample;
    const candidate = naive - offset;
    if (wall(candidate) === `${local}:00`) candidates.add(new Date(candidate).toISOString());
  }
  if (candidates.size !== 1) throw new RangeError('Ambiguous or nonexistent local time');
  return [...candidates][0]!;
}
