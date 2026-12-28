<script setup lang="ts">
import { useActionAcknowledgement } from '@/shared/composables/useActionAcknowledgement';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import {
  coreConfiguration,
  machineCode,
  safeKey,
  type CoreSetting,
} from '@/shared/api/core/configuration';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import { useAdminOperation } from '../useAdminOperation';
import ConfigCollectionPanel, { type ConfigCollectionEntry } from './ConfigCollectionPanel.vue';
import ConfigEditDialog from './ConfigEditDialog.vue';
import ConfigValueEditor from './ConfigValueEditor.vue';
import { useConfigCollection } from './useConfigCollection';
import { draftValue, readDraft } from './valueDraft';

const props = defineProps<{ moduleCode?: string }>();
const { t } = useI18n();
const auth = useAdminAuthStore();
const canRead = computed(() => auth.can('core.settings.read'));
const canManage = computed(() => auth.can('core.settings.manage'));
const incentiveKey = 'typing.incentive';
const hasTypingIncentive = computed(() => props.moduleCode === 'activity');
const detailGuard = useAdminOperation();
const detailBusy = ref(false);
const detailError = ref<unknown>(null);
const open = ref(false);
const deleting = ref(false);
const selected = ref<CoreSetting | null>(null);
const key = ref('');
const description = ref('');
const isPublic = ref(false);
const draft = ref(draftValue());
const ack = useActionAcknowledgement(
  key,
  description,
  isPublic,
  draft,
  deleting,
  () => props.moduleCode,
);
const snapshot = () =>
  JSON.stringify([key.value, description.value, isPublic.value, draft.value, ack.value]);
const baseline = ref(snapshot());
const validationError = ref(false);
const collection = useConfigCollection(
  () => coreConfiguration.settings(props.moduleCode),
  () => {
    open.value = false;
    selected.value = null;
    draft.value = draftValue();
    key.value = '';
    description.value = '';
    detailGuard.begin();
    detailBusy.value = false;
    detailError.value = null;
  },
);
const { items, loading, ready, error, busy, actionError, uncertain, saved } = collection;
const defaultIncentive = computed(
  () =>
    hasTypingIncentive.value && ready.value && !items.value.some((row) => row.key === incentiveKey),
);
const entries = computed<ConfigCollectionEntry[]>(() => {
  const rows = items.value.map((row): ConfigCollectionEntry => {
    const incentive = hasTypingIncentive.value && row.key === incentiveKey;
    const visibility =
      props.moduleCode === undefined
        ? ({
            label: t(row.isPublic ? 'configuration.public' : 'configuration.private'),
            variant: row.isPublic ? 'info' : 'neutral',
          } as const)
        : undefined;
    return {
      key: row.key,
      title: incentive ? t('configuration.typingIncentive') : row.key,
      description: incentive ? t('configuration.typingIncentiveHint') : row.description,
      value: row.value,
      badge: visibility,
      action: canManage.value ? 'edit' : 'details',
    };
  });
  if (defaultIncentive.value) {
    rows.unshift({
      key: incentiveKey,
      title: t('configuration.typingIncentive'),
      description: t('configuration.typingIncentiveHint'),
      action: canManage.value ? 'edit' : undefined,
      removable: false,
    });
  }
  return rows;
});
const editingIncentive = computed(() => hasTypingIncentive.value && key.value === incentiveKey);
const invalidKey = computed(() => !machineCode(key.value) || !safeKey(key.value));
const confirmation = computed(() =>
  deleting.value || isPublic.value
    ? {
        id: 'config-ack',
        label: t(deleting.value ? 'configuration.deleteAck' : 'configuration.publishAck'),
      }
    : undefined,
);
const disabled = computed(() => busy.value || !canManage.value || uncertain.value);

function showEditor(remove = false): void {
  deleting.value = remove;
  ack.value = false;
  validationError.value = false;
  actionError.value = null;
  baseline.value = snapshot();
  open.value = true;
}

function create(): void {
  selected.value = null;
  key.value = '';
  description.value = '';
  isPublic.value = false;
  draft.value = draftValue();
  showEditor();
}

function openDetails(settingKey: string): void {
  if (settingKey === incentiveKey && defaultIncentive.value) {
    create();
    key.value = incentiveKey;
    description.value = t('configuration.typingIncentive');
    draft.value = draftValue(1);
    baseline.value = snapshot();
  } else {
    void edit(settingKey);
  }
}

async function edit(settingKey: string, remove = false): Promise<void> {
  if (detailBusy.value || busy.value) return;
  const op = detailGuard.begin();
  detailBusy.value = true;
  detailError.value = null;
  selected.value = null;
  open.value = false;
  try {
    const fresh = await coreConfiguration.setting(settingKey, props.moduleCode);
    if (!detailGuard.current(op)) return;
    selected.value = fresh;
    key.value = fresh.key;
    description.value = fresh.description ?? '';
    isPublic.value = fresh.isPublic === true;
    draft.value = draftValue(fresh.value);
    showEditor(remove);
  } catch (failure) {
    if (detailGuard.current(op)) detailError.value = failure;
  } finally {
    if (detailGuard.current(op)) detailBusy.value = false;
  }
}

function finish(): void {
  open.value = false;
  selected.value = null;
  draft.value = draftValue();
}

async function submit(): Promise<void> {
  validationError.value = false;
  if (
    !canManage.value ||
    !ready.value ||
    uncertain.value ||
    invalidKey.value ||
    (confirmation.value && !ack.value)
  )
    return;
  const settingKey = key.value;
  const module = props.moduleCode;
  if (deleting.value) {
    await collection.mutate(() => coreConfiguration.removeSetting(settingKey, module), finish);
    return;
  }
  let value: CoreSetting['value'];
  try {
    value = readDraft(draft.value);
    if (
      editingIncentive.value &&
      (typeof value !== 'number' || !Number.isInteger(value) || value < 0 || value > 100)
    )
      throw new TypeError();
  } catch {
    validationError.value = true;
    return;
  }
  await collection.mutate(
    () =>
      coreConfiguration.saveSetting(
        settingKey,
        {
          value,
          description: description.value.trim() || null,
          ...(module === undefined ? { isPublic: isPublic.value } : {}),
        },
        module,
      ),
    finish,
  );
}

function refresh(): void {
  if (busy.value || detailBusy.value || loading.value) return;
  detailError.value = null;
  void collection.load();
}

watch(
  () => props.moduleCode,
  () => {
    detailGuard.begin();
    detailBusy.value = false;
    open.value = false;
    items.value = [];
    if (canRead.value) void collection.load();
  },
);
watch(
  canRead,
  (allowed) => {
    if (allowed) void collection.load();
    else {
      detailGuard.begin();
      detailBusy.value = false;
      items.value = [];
      ready.value = false;
      open.value = false;
    }
  },
  { immediate: true },
);
</script>

<template>
  <ConfigCollectionPanel
    :title="t(moduleCode ? 'configuration.moduleSettings' : 'configuration.systemSettings')"
    :description="t(moduleCode ? 'configuration.moduleSettingHint' : 'configuration.settingHint')"
    search-id="config-setting-search"
    :search-label="t('configuration.searchSettings')"
    :empty-label="t('configuration.emptySettings')"
    :entries="entries"
    :can-read="canRead"
    :add-label="canManage ? t('configuration.addSetting') : undefined"
    :loading="loading"
    :ready="ready"
    :busy="busy || detailBusy"
    :error="error || detailError"
    :uncertain="uncertain"
    :saved="saved"
    @add="create"
    @refresh="refresh"
    @details="openDetails"
    @remove="edit($event, true)"
  />
  <ConfigEditDialog
    :dirty="baseline !== snapshot()"
    v-model="open"
    v-model:acknowledged="ack"
    :title="
      t(
        deleting
          ? 'configuration.deleteSetting'
          : selected
            ? canManage
              ? 'configuration.editSetting'
              : 'configuration.details'
            : 'configuration.addSetting',
      )
    "
    :editable="canManage"
    :deleting="deleting"
    :record-key="key"
    :busy="busy"
    :disabled="!ready || invalidKey"
    :uncertain="uncertain"
    :validation-error="validationError"
    :action-error="actionError"
    :confirmation="confirmation"
    @submit="submit"
  >
    <AppInput
      id="config-key"
      v-model="key"
      :label="t('configuration.key')"
      :disabled="disabled || !!selected"
      :error="key && invalidKey ? t('configuration.keyInvalid') : undefined"
      :maxlength="160"
      required
    />
    <template v-if="!deleting">
      <AppInput
        v-if="editingIncentive"
        id="config-typing-incentive"
        :label="t('configuration.typingIncentive')"
        :hint="t('configuration.typingIncentiveHint')"
        :model-value="draft.text"
        type="number"
        min="0"
        max="100"
        step="1"
        stepper
        required
        :disabled="disabled"
        @update:model-value="
          (value) => {
            draft.kind = 'number';
            draft.text = String(value);
          }
        "
      />
      <ConfigValueEditor
        v-else
        v-model="draft"
        :disabled="disabled"
      />
      <AppInput
        id="config-description"
        v-model="description"
        :label="t('configuration.description')"
        :maxlength="1000"
        :disabled="disabled"
      />
      <AppSwitch
        v-if="moduleCode === undefined"
        id="config-public"
        v-model="isPublic"
        :label="t('configuration.publish')"
        :description="t('configuration.publishHint')"
        :disabled="disabled"
      />
    </template>
  </ConfigEditDialog>
</template>
