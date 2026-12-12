type NumericValue = number | string | null | undefined;

function numericValue(value: NumericValue): number {
  if (value == null || (typeof value === 'string' && value.trim() === '')) return NaN;
  return Number(value);
}

export function formatNumber(
  value: NumericValue,
  locale?: string,
  options?: Intl.NumberFormatOptions,
): string {
  const number = numericValue(value);
  if (!Number.isFinite(number)) return '—';
  return new Intl.NumberFormat(locale, options).format(number);
}

/** Use percentage points from the API, e.g. 92.5 for 92.5%. */
export function formatPercent(value: NumericValue, locale?: string): string {
  return formatNumber(numericValue(value) / 100, locale, {
    style: 'percent',
    maximumFractionDigits: 2,
  });
}

export function formatUnit(
  value: number,
  unit: 'day' | 'hour' | 'minute' | 'second',
  locale?: string,
): string {
  return formatNumber(value, locale, { style: 'unit', unit, unitDisplay: 'short' });
}
