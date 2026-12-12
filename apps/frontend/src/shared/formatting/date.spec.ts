import { describe, expect, it } from 'vitest';
import { formatDate, formatDateTime } from './date';

describe('display dates', () => {
  it('shows an absent period without turning null into the Unix epoch', () => {
    for (const value of [null, undefined, '', 'invalid-date']) {
      expect(formatDateTime(value, 'en')).toBe('—');
    }
    expect(formatDateTime('2026-11-03T12:00:00Z', 'en')).not.toBe('—');
  });

  it('formats date-only table cells without a time component', () => {
    expect(formatDate(null, 'en')).toBe('—');
    const formatted = formatDate('2026-11-03T12:00:00Z', 'en');
    expect(formatted).not.toBe('—');
    expect(formatted).not.toMatch(/\d{1,2}:\d{2}/);
  });

  it('uses the caller time zone even when it changes the calendar day', () => {
    const value = '2026-11-03T22:00:00Z';
    expect(formatDate(value, 'en-GB', 'UTC')).toBe('3 Nov 2026');
    expect(formatDate(value, 'en-GB', 'Asia/Yekaterinburg')).toBe('4 Nov 2026');
    expect(formatDateTime(value, 'en-GB', 'UTC')).toContain('22:00');
    expect(formatDateTime(value, 'en-GB', 'Asia/Yekaterinburg')).toContain('03:00');
    expect(formatDateTime(value, 'en-GB', 'invalid-time-zone')).toBe(value.replace('Z', '.000Z'));
  });
});
