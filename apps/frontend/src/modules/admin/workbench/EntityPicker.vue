<script setup lang="ts">
import { labelWithCode } from '@/shared/i18n/codeLabel';
import { directoryPersonLabel } from '@/shared/formatting/person';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { entityValue, rowsFrom, type Field } from './form';
const props = defineProps<{ field: Field; path?: string; disabled?: boolean }>();
const model = defineModel<string | string[]>({ required: true });
const { t } = useI18n();
const auth = useAdminAuthStore();
const path = computed(() => props.path ?? '/core/' + props.field.source);
const remote = computed(() => path.value === '/core/accounts');
const query = ref('');
const entries = ref<Record<string, unknown>[]>([]);
const error = ref('');
const loading = ref(false);
const total = ref(0);
const more = computed(() => {
  if (loading.value) return { label: t('common.loading'), disabled: true };
  if (error.value) return { label: t('common.retry'), description: error.value };
  if (entries.value.length >= total.value) return undefined;
  return {
    label: t('workbench.loadMore'),
    description: t(remote.value ? 'workbench.resultsLoaded' : 'workbench.loaded', {
      count: entries.value.length,
      total: total.value,
    }),
  };
});
const manualValue = ref('');
function addManual(): void {
  const value = manualValue.value.trim();
  const values = Array.isArray(model.value) ? model.value : [];
  if (value && !values.includes(value)) {
    model.value = [...values, value];
    manualValue.value = '';
  }
}
let generation = 0;
let controller: AbortController | undefined;
let searchTimer: ReturnType<typeof setTimeout> | undefined;
const permissions: Record<string, string> = {
  persons: 'core.persons.read',
  accounts: 'core.accounts.read',
  roles: 'core.rbac.read',
  permissions: 'core.rbac.read',
};
const canLoad = computed(() =>
  props.field.permission
    ? auth.can(props.field.permission)
    : props.field.source
      ? auth.can(permissions[props.field.source]!)
      : true,
);
const options = computed(() =>
  entries.value.flatMap((row) => {
    if (props.field.blocked?.(row)) return [];
    const value = entityValue(props.field, row);
    return value
      ? [
          {
            value,
            label:
              props.field.source === 'persons'
                ? directoryPersonLabel(row, true)
                : props.field.source === 'roles' && row.name && row.code
                  ? labelWithCode(String(row.name), row.code)
                  : String(
                      row.displayName ||
                        row.name ||
                        row.label ||
                        row.code ||
                        row.contactType ||
                        value,
                    ),
            description: props.field.source === 'persons' ? undefined : value,
          },
        ]
      : [];
  }),
);
async function load(): Promise<void> {
  if (!canLoad.value || controller) return;
  const version = ++generation;
  const epoch = coreAdminSessionEpoch.value;
  const request = new AbortController();
  controller = request;
  loading.value = true;
  error.value = '';
  const paged =
    ['persons', 'accounts', 'roles', 'permissions'].includes(props.field.source ?? '') ||
    path.value.includes('/privacy/work-items/');
  const params = new URLSearchParams({ limit: '100', offset: String(entries.value.length) });
  if (remote.value && query.value) params.set('q', query.value);
  const timeout = setTimeout(() => request.abort(), 10000);
  try {
    const data = await coreAdminHttp.get<unknown>(
      path.value + (paged ? '?' + params : ''),
      request.signal,
    );
    if (version !== generation || epoch !== coreAdminSessionEpoch.value) return;
    const result = rowsFrom(data);
    entries.value = [...entries.value, ...result.items];
    total.value = result.total;
  } catch (e) {
    if (version === generation)
      error.value = request.signal.aborted ? t('errors.network') : resolveErrorMessage(e);
  } finally {
    clearTimeout(timeout);
    if (version === generation) {
      controller = undefined;
      loading.value = false;
    }
  }
}
function clearResults(): void {
  generation++;
  clearTimeout(searchTimer);
  controller?.abort();
  controller = undefined;
  loading.value = false;
  entries.value = [];
  error.value = '';
  total.value = 0;
}
function search(value: string): void {
  if (!remote.value || query.value === value.trim()) return;
  clearResults();
  query.value = value.trim();
  loading.value = true;
  searchTimer = setTimeout(load, query.value ? 250 : 0);
}
watch(
  [path, canLoad, coreAdminSessionEpoch],
  () => {
    clearResults();
    query.value = '';
    void load();
  },
  { immediate: true },
);
onBeforeUnmount(clearResults);
</script>
<template>
  <div class="wb-picker">
    <AppDropdown
      v-if="canLoad"
      :key="coreAdminSessionEpoch + path"
      show-label
      :model-value="model"
      @update:model-value="model = $event"
      :label="t('workbench.fields.' + field.name)"
      :options="options"
      :multiple="field.kind === 'multi'"
      :searchable="remote ? 'remote' : true"
      :search-max-length="remote ? 160 : undefined"
      :clearable="field.optional"
      :disabled="disabled"
      :more="more"
      @search="search"
      @more="load"
    />
    <div
      v-else-if="field.kind === 'multi'"
      class="wb-picker"
    >
      <AppInput
        :id="'wb-manual-' + field.name"
        v-model="manualValue"
        :label="t('workbench.fields.' + field.name)"
        :disabled="disabled"
        @keydown.enter.prevent="addManual"
      />
      <p>{{ t('workbench.manualValues') }}</p>
      <AppButton
        leading-icon="plus"
        type="button"
        variant="secondary"
        :disabled="disabled"
        @click="addManual"
      >
        {{ t('workbench.add') }}
      </AppButton>
      <ul>
        <li
          v-for="value in Array.isArray(model) ? model : []"
          :key="value"
        >
          <span>{{ value }}</span>
          <AppButton
            type="button"
            size="s"
            variant="secondary"
            :disabled="disabled"
            @click="model = (Array.isArray(model) ? model : []).filter((v) => v !== value)"
          >
            {{ t('workbench.removeValue', { value }) }}
          </AppButton>
        </li>
      </ul>
    </div>
    <AppInput
      v-else
      :id="'wb-manual-' + field.name"
      :model-value="String(model)"
      @update:model-value="model = String($event)"
      :label="t('workbench.fields.' + field.name)"
      :hint="t('workbench.manualId')"
      :disabled="disabled"
    />
  </div>
</template>
<style scoped>
.wb-picker {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
}
</style>
