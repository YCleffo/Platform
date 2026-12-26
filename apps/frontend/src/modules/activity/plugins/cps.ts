import { isRecord } from '@/shared/api/guards';
import { formatNumber, formatUnit } from '@/shared/formatting/number';
import type { CpsResult } from '../activityApi';
import { actT } from '../activityI18n';

export function isCpsResult(value: unknown): value is CpsResult {
  return (
    isRecord(value) &&
    (value.mode === 'time' || value.mode === 'clicks') &&
    Number.isInteger(value.target) &&
    Number.isInteger(value.clicks) &&
    Number.isInteger(value.elapsedMs) &&
    typeof value.cps === 'number' &&
    Number.isFinite(value.cps)
  );
}

export function formatCpsGoal(mode: CpsResult['mode'], target: number, locale: string): string {
  return mode === 'time'
    ? formatUnit(target, 'second', locale)
    : actT('cpsClickCount', { count: formatNumber(target, locale) });
}
