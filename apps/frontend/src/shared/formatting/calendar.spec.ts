import { describe, expect, it } from 'vitest';
import {
  addCalendarDays,
  addCalendarMonths,
  calendarMonthGridRange,
  calendarMonthWeeks,
  calendarWeek,
  firstWeekday,
  monthEnd,
  monthStart,
  zonedDateTimeToIso,
  zonedDay,
  zonedMinute,
} from './calendar';

describe('account calendar dates', () => {
  it('keeps Monday weeks and calendar arithmetic independent of the browser timezone', () => {
    expect(calendarWeek('2026-11-01')).toEqual([
      '2026-10-26',
      '2026-10-27',
      '2026-10-28',
      '2026-10-29',
      '2026-10-30',
      '2026-10-31',
      '2026-11-01',
    ]);
    expect(addCalendarDays('2026-12-31', 1)).toBe('2027-01-01');
    expect(addCalendarDays('2024-02-28', 1)).toBe('2024-02-29');
  });

  it('clamps month arithmetic at month and year boundaries', () => {
    expect(addCalendarMonths('2024-01-31', 1)).toBe('2024-02-29');
    expect(addCalendarMonths('2024-02-29', 12)).toBe('2025-02-28');
    expect(addCalendarMonths('2026-12-31', 1)).toBe('2027-01-31');
    expect(addCalendarMonths('2026-01-01', -1)).toBe('2025-12-01');
    expect(monthStart('2026-11-04')).toBe('2026-11-01');
    expect(monthEnd('2024-02-11')).toBe('2024-02-29');
    expect(monthEnd('2026-12-01')).toBe('2026-12-31');
  });

  it('builds fixed six-week month grids for both locale week starts', () => {
    const monday = calendarMonthWeeks(2024, 2, 1);
    expect(monday).toHaveLength(6);
    expect(monday.flat()).toHaveLength(42);
    expect(monday[0]![0]).toBe('2024-01-29');
    expect(monday.at(-1)!.at(-1)).toBe('2024-03-10');

    const sunday = calendarMonthWeeks(2024, 2, 0);
    expect(sunday[0]![0]).toBe('2024-01-28');
    expect(sunday.at(-1)!.at(-1)).toBe('2024-03-09');
    expect(calendarMonthGridRange(2026, 12, 1)).toEqual({
      from: '2026-11-30',
      to: '2027-01-10',
    });
    expect(firstWeekday('en-US')).toBe(0);
    expect(firstWeekday('ru-RU')).toBe(1);
    expect(firstWeekday('en-GB')).toBe(1);
  });

  it('converts the account timezone and rejects nonexistent or repeated DST wall times', () => {
    expect(zonedDateTimeToIso('2026-11-06T10:00', 'Asia/Yekaterinburg')).toBe(
      '2026-11-06T05:00:00.000Z',
    );
    expect(zonedDateTimeToIso('2026-03-08T03:30', 'America/New_York')).toBe(
      '2026-03-08T07:30:00.000Z',
    );
    expect(() => zonedDateTimeToIso('2026-03-08T02:30', 'America/New_York')).toThrow(RangeError);
    expect(() => zonedDateTimeToIso('2026-11-01T01:30', 'America/New_York')).toThrow(RangeError);
    expect(zonedDateTimeToIso('2026-03-29T03:30', 'Europe/Berlin')).toBe(
      '2026-03-29T01:30:00.000Z',
    );
    expect(() => zonedDateTimeToIso('2026-03-29T02:30', 'Europe/Berlin')).toThrow(RangeError);
    expect(() => zonedDateTimeToIso('2026-10-25T02:30', 'Europe/Berlin')).toThrow(RangeError);
    expect(() => zonedDateTimeToIso('2026-03-08T02:30', 'America/Chicago')).toThrow(RangeError);
    expect(() => zonedDateTimeToIso('2026-11-01T01:30', 'America/Chicago')).toThrow(RangeError);
  });

  it('keeps date-only values civil and resolves instants in the account timezone', () => {
    expect(zonedDay('2026-11-04T23:30:00Z', 'Asia/Yekaterinburg')).toBe('2026-11-05');
    expect(zonedDay('2026-11-05T00:30:00Z', 'America/Chicago')).toBe('2026-11-04');
    expect(zonedMinute('2026-11-05T05:07:00Z', 'Asia/Yekaterinburg')).toBe(10 * 60 + 7);
    expect(zonedMinute('2026-11-05T06:07:00Z', 'America/Chicago')).toBe(7);
  });
});
