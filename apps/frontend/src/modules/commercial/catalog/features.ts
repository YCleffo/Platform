import { i18n } from '@/shared/i18n';
import { codeLabel } from '@/shared/i18n/codeLabel';

export interface PlanFeatureEntry {
  code: string;
  label: string;
  kind: 'included' | 'value';
  value: string | number;
}

export function planFeatureLabel(code: string): string {
  return codeLabel(`planFeatures.${code}`, code, 'common.otherFeature');
}

export function planFeatureValue(code: string, value: string | number): string {
  if (typeof value === 'number') return i18n.global.n(value);
  const key = `planFeatures.${code}Values.${value}`;
  return i18n.global.te(key) ? i18n.global.t(key) : value;
}

/** Normalizes the plan `features` object from the API into ordered display entries. */
export function planFeatureEntries(features: Record<string, unknown>): PlanFeatureEntry[] {
  const entries: PlanFeatureEntry[] = [];
  for (const [code, value] of Object.entries(features)) {
    if (value === false || value === null || value === undefined) {
      continue;
    }
    if (value === true) {
      entries.push({ code, label: planFeatureLabel(code), kind: 'included', value: '' });
      continue;
    }
    if (typeof value === 'number' || (typeof value === 'string' && value.trim())) {
      entries.push({ code, label: planFeatureLabel(code), kind: 'value', value });
    }
  }
  return entries;
}
