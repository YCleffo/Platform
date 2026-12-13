import { describe, expect, it } from 'vitest';
import type { Plan } from '@/shared/types';
import { i18n } from '@/shared/i18n';
import { planFeatureLabel, planFeatureValue } from './features';
import { comparisonPair, comparisonRows, latestPlans } from './comparison';

function plan(code: string, version: number, features: Record<string, unknown>): Plan {
  return {
    id: `${code}-${version}`,
    code,
    version,
    name: code,
    prices: [],
    features,
  };
}

describe('plan comparison', () => {
  it('shares translated feature names with usage and keeps extension data intact', () => {
    const rows = comparisonRows([plan('starter', 1, { seats: 2, 'plugin.level': 'Customer label' })]);
    expect(rows[0]?.label).toBe(i18n.global.t('planFeatures.seats'));
    expect(rows[1]?.label).toBe(planFeatureLabel('plugin.level'));
    expect(rows[1]?.label).toContain('plugin.level');
    expect(planFeatureValue('support', 'priority')).toBe(i18n.global.t('planFeatures.supportValues.priority'));
    expect(planFeatureValue('plugin.level', 'Customer label')).toBe('Customer label');
  });

  it('keeps the latest version per plan code', () => {
    const plans = [plan('start', 1, {}), plan('start', 2, {}), plan('business', 1, {})];
    expect(latestPlans(plans).map((item) => `${item.code}@${item.version}`)).toEqual([
      'start@2',
      'business@1',
    ]);
  });

  it('honors the requested pair and falls back to distinct published plans', () => {
    const offers = [plan('start', 1, {}), plan('business', 1, {}), plan('team', 1, {})];
    expect(comparisonPair(offers, 'team', 'start').map((item) => item.code)).toEqual(['team', 'start']);
    expect(comparisonPair(offers, 'business', 'business').map((item) => item.code)).toEqual(['business', 'start']);
    expect(comparisonPair(offers.slice(0, 1), 'missing', 'team')).toEqual([offers[0]]);
    expect(comparisonPair([], 'start', 'business')).toEqual([]);
  });

  it('uses Scale as the default opponent, never as both sides of a comparison', () => {
    const offers = [plan('start', 1, {}), plan('business', 1, {}), plan('scale', 1, {})];
    expect(comparisonPair(offers, 'business', undefined).map((item) => item.code)).toEqual(['business', 'scale']);
    expect(comparisonPair(offers, 'scale', undefined).map((item) => item.code)).toEqual(['scale', 'start']);
    expect(comparisonPair(offers, 'business', 'start').map((item) => item.code)).toEqual(['business', 'start']);
  });

  it('builds a first-seen feature matrix and drops false values', () => {
    const plans = [
      plan('start', 1, { seats: 3, sso: false }),
      plan('business', 1, { seats: 25, analytics: true, sso: true }),
    ];
    const rows = comparisonRows(plans);
    expect(rows.map((row) => row.code)).toEqual(['seats', 'analytics', 'sso']);
    expect(rows[0]?.values.map((value) => value?.value)).toEqual([3, 25]);
    expect(rows[1]?.values.map((value) => value?.kind ?? null)).toEqual([null, 'included']);
    expect(rows[2]?.values.map((value) => value?.kind ?? null)).toEqual([null, 'included']);
  });
});
