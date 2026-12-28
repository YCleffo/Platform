import { describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { zonedDay } from '@/shared/formatting/calendar';
import { calendarPeriod, calendarQuery, eventLocation } from './educationCalendar';
import { useScheduleInterval } from './useScheduleInterval';
vi.mock('./i18n', () => ({ useEducationI18n: () => ({ t: (key: string) => key }) }));

describe('schedule form', () => {
  it.each(['day', 'agenda'] as const)(
    'returns to the new civil day in %s mode only on success',
    (view) => {
      const date = '2027-01-19';
      const original = calendarPeriod({ date, view }, '2026-12-29');
      const timezone = 'America/Phoenix';
      const { interval } = useScheduleInterval(
        ref('2027-02-23T23:30'),
        ref('2027-02-24T00:15'),
        () => timezone,
      );
      const time = interval()!;
      expect(time.start.slice(0, 10)).toBe('2027-02-24');
      expect(eventLocation(original, zonedDay(time.start, timezone), 'created')).toMatchObject({
        query: { date: '2027-02-23', view },
        hash: '#event-created',
      });
      expect(calendarQuery(original)).toMatchObject({ date, view });
    },
  );
  it('keeps a custom range only when the saved start is visible', () => {
    const period = calendarPeriod({ date: '2027-02-01', end: '2027-02-10' }, '2027-01-01');
    expect(eventLocation(period, '2027-02-10', 'id').query.end).toBe('2027-02-10');
    expect(eventLocation(period, '2027-02-11', 'id').query.end).toBeUndefined();
  });
  it.each(['2027-03-14T02:30', '2027-11-07T01:30'])(
    'rejects missing and repeated %s in the selected timezone',
    (start) => {
      const { interval, startError, endError } = useScheduleInterval(
        ref(start),
        ref(start),
        () => 'America/New_York',
      );
      expect(interval()).toBeNull();
      expect(startError.value).toBe('education.invalidTime');
      expect(endError.value).toBeUndefined();
    },
  );
});
