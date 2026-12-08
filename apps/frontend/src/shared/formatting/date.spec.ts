import { describe, expect, it } from 'vitest';
import { formatDate, formatDateTime } from './date';

describe('optional billing dates', () => {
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
});
