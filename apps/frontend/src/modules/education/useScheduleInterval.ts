import { computed, nextTick, ref, watch, type Ref } from 'vue';
import { zonedDateTimeToIso } from '@/shared/formatting/calendar';
import { useEducationI18n } from './i18n';

export function useScheduleInterval(
  startsAt: Ref<string>,
  endsAt: Ref<string>,
  timezone: () => string | undefined,
) {
  const { t } = useEducationI18n();
  const startField = ref<{ focus(): void }>();
  const endField = ref<{ focus(): void }>();
  const invalid = ref<'start' | 'end' | 'order' | 'duration'>();
  const startError = computed(() =>
    invalid.value === 'start' ? t('education.invalidTime') : undefined,
  );
  const endError = computed(() => {
    if (invalid.value === 'order') return t('education.endAfterStart');
    if (invalid.value === 'duration') return t('education.maxDay');
    if (invalid.value === 'end') return t('education.invalidTime');
    return undefined;
  });
  watch(
    [startsAt, endsAt, timezone],
    () => {
      invalid.value = undefined;
    },
    { flush: 'sync' },
  );
  function fail(reason: NonNullable<typeof invalid.value>) {
    invalid.value = reason;
    void nextTick(() => (reason === 'start' ? startField : endField).value?.focus?.());
    return null;
  }
  function interval(startOnly = false) {
    invalid.value = undefined;
    const zone = timezone();
    if (!zone) return fail('start');
    let start: string;
    try {
      start = zonedDateTimeToIso(startsAt.value, zone);
    } catch {
      return fail('start');
    }
    if (startOnly) return { start, end: '' };
    let end: string;
    try {
      end = zonedDateTimeToIso(endsAt.value, zone);
    } catch {
      return fail('end');
    }
    const duration = Date.parse(end) - Date.parse(start);
    if (duration <= 0) return fail('order');
    if (duration > 86400000) return fail('duration');
    return { start, end };
  }
  return { interval, startError, endError, startField, endField };
}
