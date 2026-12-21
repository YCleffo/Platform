<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreConfiguration } from '@/shared/api/core/configuration';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import { useAdminOperation } from '../useAdminOperation';
import { coreResources } from '../workbench/catalog';
import {
  availableBulkActions,
  bulkActionsSetting,
  enabledBulkKeys,
  readBulkPolicy,
  type BulkActionPolicy,
} from '../workbench/bulkActions';

const { t } = useI18n();
const auth = useAdminAuthStore();
const work = useAdminOperation();
const canManage = computed(() => auth.can('core.settings.manage'));
const key = ref('accounts');
const resource = computed(() => coreResources.find((item) => item.key === key.value)!);
const tables = computed(() =>
  coreResources.map((item) => ({ value: item.key, label: t(item.title) })),
);
const actions = computed(() => availableBulkActions(resource.value));
const policy = ref<BulkActionPolicy | null>(null);
const draft = ref<string[]>([]);
const busy = ref(false);
const error = ref('');
const saved = ref(false);
const original = computed(() =>
  policy.value ? enabledBulkKeys(resource.value, policy.value) : [],
);
const dirty = computed(
  () =>
    original.value.length !== draft.value.length ||
    original.value.some((action) => !draft.value.includes(action)),
);

function syncDraft(): void {
  draft.value = [...original.value];
  saved.value = false;
}

function setAction(action: string, enabled: boolean): void {
  const next = new Set(draft.value);
  if (enabled) next.add(action);
  else next.delete(action);
  draft.value = [...next];
  saved.value = false;
}

async function load(): Promise<void> {
  const version = work.begin();
  busy.value = true;
  error.value = '';
  try {
    const value = await readBulkPolicy();
    if (!work.current(version)) return;
    policy.value = value;
    syncDraft();
  } catch (failure) {
    if (work.current(version)) error.value = resolveErrorMessage(failure);
  } finally {
    if (work.current(version)) busy.value = false;
  }
}

async function save(): Promise<void> {
  if (busy.value || !canManage.value || !policy.value || !dirty.value) return;
  const version = work.begin();
  const current = resource.value;
  const enabled = actions.value
    .map((action) => action.key)
    .filter((action) => draft.value.includes(action));
  busy.value = true;
  error.value = '';
  saved.value = false;
  try {
    const latest = await readBulkPolicy();
    if (!work.current(version) || !canManage.value) return;
    if (JSON.stringify(enabledBulkKeys(current, latest)) !== JSON.stringify(original.value)) {
      policy.value = latest;
      error.value = t('dataTable.bulkSettingsChanged');
      return;
    }
    const value = { ...latest, [current.key]: enabled };
    await coreConfiguration.saveSetting(bulkActionsSetting, {
      value,
      description: t('dataTable.bulkSettingsHint'),
      isPublic: true,
    });
    if (work.current(version)) {
      policy.value = value;
      saved.value = true;
    }
  } catch (failure) {
    if (work.current(version)) error.value = resolveErrorMessage(failure);
  } finally {
    if (work.current(version)) busy.value = false;
  }
}

watch(key, () => {
  error.value = '';
  syncDraft();
});
onMounted(load);
</script>

<template>
  <AppSettingsSection
    :title="t('dataTable.bulkActions')"
    :help="t('dataTable.bulkSettingsHint')"
    :loading="!policy && !error"
    :error="!policy ? error : null"
    retry
    @retry="load"
  >
    <template v-if="policy">
      <AppSettingsRow
        :label="t('dataTable.bulkSettingsTable')"
        label-for="bulk-settings-table"
        control-width="full"
      >
        <AppDropdown
          id="bulk-settings-table"
          :model-value="key"
          :label="t('dataTable.bulkSettingsTable')"
          :options="tables"
          :disabled="busy"
          @update:model-value="typeof $event === 'string' && (key = $event)"
        />
      </AppSettingsRow>
      <AppCheckbox
        v-for="(action, index) in actions"
        :id="`bulk-action-setting-${index}`"
        :key="action.key"
        :label="t(action.label)"
        :model-value="draft.includes(action.key)"
        :disabled="busy || !canManage"
        @update:model-value="setAction(action.key, $event)"
      />
      <AppErrorState
        v-if="error"
        :message="error"
        inline
      />
      <p
        v-if="saved"
        role="status"
      >
        {{ t('workbench.completed') }}
      </p>
    </template>
    <template
      v-if="policy && canManage"
      #footer
    >
      <AppButton
        leading-icon="check"
        :disabled="!dirty"
        :loading="busy"
        @click="save"
      >
        {{ t('common.save') }}
      </AppButton>
      <AppButton
        variant="secondary"
        :disabled="!dirty || busy"
        @click="syncDraft"
      >
        {{ t('common.cancel') }}
      </AppButton>
    </template>
  </AppSettingsSection>
</template>
