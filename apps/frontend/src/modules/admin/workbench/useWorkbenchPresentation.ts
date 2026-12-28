import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber } from '@/shared/formatting/number';
import { labelWithCode } from '@/shared/i18n/codeLabel';
import { errorMessageKey } from '@/shared/errors/humanize';

function canonical(key: string): string {
  return key.replace(/_([a-z])/g, (_, letter: string) => letter.toUpperCase());
}

export function isWorkbenchDate(name: string): boolean {
  return ['createdAt', 'updatedAt', 'archivedAt', 'occurredAt', 'releasedAt'].includes(
    canonical(name),
  );
}

export function useWorkbenchPresentation() {
  const { t, te, locale } = useI18n();
  function label(key: string): string {
    const name = canonical(key);
    return te('workbench.fields.' + name)
      ? t('workbench.fields.' + name)
      : name.replace(/([a-z])([A-Z])/g, '$1 $2');
  }
  function option(key: string, fallback = 'common.otherCategory'): string {
    return te('workbench.options.' + key)
      ? t('workbench.options.' + key)
      : labelWithCode(t(fallback), key);
  }
  function display(value: unknown, field?: string): string {
    if (value == null) return '—';
    if (typeof value === 'boolean') return t(value ? 'configuration.yes' : 'configuration.no');
    if (typeof value === 'number') return formatNumber(value, locale.value);
    if (typeof value !== 'string' || !field) return String(value);
    const name = canonical(field);
    if (isWorkbenchDate(name)) return formatDateTime(value, locale.value);
    if (name === 'errorCode') {
      return value ? labelWithCode(t(errorMessageKey(value) ?? 'common.otherReason'), value) : '—';
    }
    if (name === 'actorType' && te('workbench.actors.' + value))
      return t('workbench.actors.' + value);
    if (/(status|state|type|kind)$/i.test(name)) {
      if (te('operator.states.' + value)) return t('operator.states.' + value);
      return option(
        value,
        /(status|state)$/i.test(name) ? 'common.otherStatus' : 'common.otherCategory',
      );
    }
    return value;
  }
  return { label, option, display };
}
