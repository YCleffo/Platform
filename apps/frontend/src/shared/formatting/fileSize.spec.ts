import { describe, expect, it } from 'vitest';
import { formatFileSize } from './fileSize';

describe('formatFileSize', () => {
  it('uses binary units with compact precision', () => {
    expect(formatFileSize(0, 'en')).toBe('0 B');
    expect(formatFileSize(1023.4, 'en')).toBe('1,023 B');
    expect(formatFileSize(1024, 'en')).toBe('1 KB');
    expect(formatFileSize(1536, 'en')).toBe('1.5 KB');
    expect(formatFileSize(5 * 1024 * 1024, 'en')).toBe('5 MB');
  });

  it('localizes the numeric part and clamps invalid values', () => {
    expect(formatFileSize(1536, 'ru')).toBe('1,5 KB');
    expect(formatFileSize(Number.NaN, 'en')).toBe('0 B');
    expect(formatFileSize(-1, 'en')).toBe('0 B');
  });
});
