import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { createIdempotencyKey } from '@/shared/api/idempotency';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { operatorEpoch, operatorIdentity } from './session';

interface Configuration {
  provider: string;
  revision: number;
}

export function useIntegrationSettings<T extends Configuration, Input>(
  area: 'finance' | 'privacy',
  list: (signal: AbortSignal) => Promise<{ items: T[] }>,
  update: (provider: string, input: Input, key: string, signal: AbortSignal) => Promise<T>,
  errorLabel: (error: ApiError) => string | null,
) {
  const { t } = useI18n();
  const items = shallowRef<T[]>([]);
  const provider = ref('');
  const selected = computed(() => items.value.find((item) => item.provider === provider.value));
  const allowed = computed(() => operatorIdentity.value?.[area] === true);
  const loading = ref(false);
  const busy = ref(false);
  const error = ref<string | null>(null);
  const actionError = ref<string | null>(null);
  const success = ref<string | null>(null);
  const reauth = ref(false);
  let controller = new AbortController();
  let key = createIdempotencyKey();

  function clearFeedback() {
    actionError.value = null;
    success.value = null;
    key = createIdempotencyKey();
  }

  function message(reason: unknown): string {
    if (reason instanceof ApiError) {
      if (
        [
          'mfa_enrollment_required',
          'recent_authentication_required',
          'recent_mfa_required',
        ].includes(reason.code)
      ) {
        reauth.value = true;
      }
      const label = errorLabel(reason);
      if (label) return t(label);
    }
    return resolveErrorMessage(reason);
  }

  async function load() {
    controller.abort();
    controller = new AbortController();
    const { signal } = controller;
    items.value = [];
    provider.value = '';
    clearFeedback();
    error.value = null;
    reauth.value = false;
    busy.value = false;
    loading.value = allowed.value;
    if (!allowed.value) return;
    try {
      const result = await list(signal);
      if (!signal.aborted) {
        items.value = result.items;
        provider.value = result.items[0]?.provider ?? '';
      }
    } catch (reason) {
      if (!signal.aborted) error.value = message(reason);
    } finally {
      if (!signal.aborted) loading.value = false;
    }
  }

  async function save(input: Input, label: string) {
    const { signal } = controller;
    const record = selected.value;
    if (!allowed.value || !record || busy.value) return;
    busy.value = true;
    actionError.value = null;
    success.value = null;
    try {
      const next = await update(record.provider, input, key, signal);
      if (signal.aborted) return;
      items.value = items.value.map((item) => (item.provider === next.provider ? next : item));
      success.value = t(label);
      key = createIdempotencyKey();
    } catch (reason) {
      if (!signal.aborted) actionError.value = message(reason);
    } finally {
      if (!signal.aborted) busy.value = false;
    }
  }
  watch([allowed, operatorEpoch], load, { immediate: true });
  onBeforeUnmount(() => controller.abort());
  return {
    items,
    provider,
    selected,
    allowed,
    loading,
    busy,
    error,
    actionError,
    success,
    reauth,
    load,
    save,
    clearFeedback,
  };
}
