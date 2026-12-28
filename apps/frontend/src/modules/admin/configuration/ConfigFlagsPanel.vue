<script setup lang="ts">
import { useActionAcknowledgement } from '@/shared/composables/useActionAcknowledgement';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import {
  coreConfiguration,
  machineCode,
  safeKey,
  type CoreFlag,
  type CoreModule,
} from '@/shared/api/core/configuration';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppRange from '@/shared/ui/fields/AppRange.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import { useAdminOperation } from '../useAdminOperation';
import ConfigCollectionPanel, { type ConfigCollectionEntry } from './ConfigCollectionPanel.vue';
import ConfigEditDialog from './ConfigEditDialog.vue';
import ConfigValueEditor from './ConfigValueEditor.vue';
import { useConfigCollection } from './useConfigCollection';
import { draftValue, readObjectDraft } from './valueDraft';

const { t, n } = useI18n();
const auth = useAdminAuthStore();
const canRead = computed(() => auth.can('core.feature_flags.read'));
const canManage = computed(() => auth.can('core.feature_flags.manage'));
const detailGuard = useAdminOperation();
const moduleGuard = useAdminOperation();
const registryGuard = useAdminOperation();
const knownCodes = ref(new Set<string>());
const modules = ref<CoreModule[]>([]);
const moduleError = ref<unknown>(null);
const detailError = ref<unknown>(null);
const detailBusy = ref(false);
const open = ref(false);
const deleting = ref(false);
const selected = ref<CoreFlag | null>(null);
const code = ref('');
const moduleCode = ref('__unbound__');
const enabled = ref(false);
const rollout = ref(0);
const description = ref('');
const draft = ref(draftValue({}));
const ack = useActionAcknowledgement(
  code,
  moduleCode,
  enabled,
  rollout,
  description,
  draft,
  deleting,
);
const snapshot = () =>
  JSON.stringify([
    code.value,
    moduleCode.value,
    enabled.value,
    rollout.value,
    description.value,
    draft.value,
    ack.value,
  ]);
const baseline = ref(snapshot());
const validationError = ref(false);
const collection = useConfigCollection(
  async () => {
    const op = registryGuard.begin();
    const registry = await coreConfiguration.flags();
    if (registryGuard.current(op)) knownCodes.value = new Set(registry.knownCodes);
    return registry.items;
  },
  () => {
    registryGuard.begin();
    knownCodes.value.clear();
    open.value = false;
    selected.value = null;
    modules.value = [];
    draft.value = draftValue({});
    description.value = '';
    detailGuard.begin();
    moduleGuard.begin();
    detailBusy.value = false;
    detailError.value = null;
    moduleError.value = null;
  },
);
const { items, loading, ready, error, busy, actionError, uncertain, saved } = collection;
const entries = computed<ConfigCollectionEntry[]>(() =>
  items.value.map((row) => ({
    key: row.code,
    title: row.code,
    description: knownCodes.value.has(row.code)
      ? row.description
      : [t('configuration.unknownFlag'), row.description].filter(Boolean).join(' '),
    value: row.config,
    badge: {
      label: t(row.enabled ? 'configuration.enabled' : 'configuration.disabled'),
      variant: row.enabled ? 'success' : 'neutral',
    },
    metadata:
      n(row.rolloutPercent / 100, { style: 'percent' }) +
      ' · ' +
      (row.moduleCode ?? t('configuration.allModules')),
    action: canManage.value ? 'edit' : 'details',
  })),
);
const moduleOptions = computed(() => [
  { value: '__unbound__', label: t('configuration.allModules') },
  ...modules.value.map((mod) => ({ value: mod.code, label: mod.name, description: mod.code })),
  ...(selected.value?.moduleCode &&
  !modules.value.some((mod) => mod.code === selected.value?.moduleCode)
    ? [{ value: selected.value.moduleCode, label: selected.value.moduleCode }]
    : []),
]);
const invalidCode = computed(() => !machineCode(code.value) || !safeKey(code.value));
const disabled = computed(() => busy.value || !canManage.value || uncertain.value);

async function loadModules(): Promise<void> {
  moduleError.value = null;
  if (!auth.can('core.modules.read')) return;
  const op = moduleGuard.begin();
  try {
    const data = await coreConfiguration.modules();
    if (moduleGuard.current(op)) modules.value = data;
  } catch (failure) {
    if (moduleGuard.current(op)) moduleError.value = failure;
  }
}

function showEditor(remove = false): void {
  deleting.value = remove;
  ack.value = false;
  validationError.value = false;
  actionError.value = null;
  baseline.value = snapshot();
  open.value = true;
  if (!remove) void loadModules();
}

function create(): void {
  selected.value = null;
  code.value = '';
  moduleCode.value = '__unbound__';
  enabled.value = false;
  rollout.value = 0;
  description.value = '';
  draft.value = draftValue({});
  showEditor();
}

async function edit(flagCode: string, remove = false): Promise<void> {
  if (detailBusy.value || busy.value) return;
  const op = detailGuard.begin();
  detailBusy.value = true;
  detailError.value = null;
  open.value = false;
  try {
    const fresh = await coreConfiguration.flag(flagCode);
    if (!detailGuard.current(op)) return;
    selected.value = fresh;
    code.value = fresh.code;
    moduleCode.value = fresh.moduleCode ?? '__unbound__';
    enabled.value = fresh.enabled;
    rollout.value = fresh.rolloutPercent;
    description.value = fresh.description ?? '';
    draft.value = draftValue(fresh.config);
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
  draft.value = draftValue({});
}

async function submit(): Promise<void> {
  validationError.value = false;
  if (!canManage.value || !ready.value || !ack.value || invalidCode.value || uncertain.value)
    return;
  const flagCode = code.value;
  if (deleting.value) {
    await collection.mutate(() => coreConfiguration.removeFlag(flagCode), finish);
    return;
  }
  let config: CoreFlag['config'];
  try {
    config = readObjectDraft(draft.value);
  } catch {
    validationError.value = true;
    return;
  }
  await collection.mutate(
    () =>
      coreConfiguration.saveFlag(flagCode, {
        moduleCode: moduleCode.value === '__unbound__' ? null : moduleCode.value,
        enabled: enabled.value,
        rolloutPercent: rollout.value,
        config,
        description: description.value.trim() || null,
      }),
    finish,
  );
}

function refresh(): void {
  if (busy.value || detailBusy.value || loading.value) return;
  detailError.value = null;
  void collection.load();
}

watch(
  canRead,
  (allowed) => {
    if (allowed) void collection.load();
    else {
      registryGuard.begin();
      knownCodes.value.clear();
      detailGuard.begin();
      moduleGuard.begin();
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
    :title="t('admin.featureFlags')"
    :description="t('configuration.flagHint')"
    search-id="config-flag-search"
    :search-label="t('configuration.searchFlags')"
    :empty-label="t('configuration.emptyFlags')"
    :entries="entries"
    :can-read="canRead"
    :add-label="canManage ? t('configuration.addFlag') : undefined"
    :loading="loading"
    :ready="ready"
    :busy="busy || detailBusy"
    :error="error || detailError"
    :uncertain="uncertain"
    :saved="saved"
    @add="create"
    @refresh="refresh"
    @details="edit"
    @remove="edit($event, true)"
  />
  <ConfigEditDialog
    :dirty="baseline !== snapshot()"
    v-model="open"
    v-model:acknowledged="ack"
    :title="
      t(
        deleting
          ? 'configuration.deleteFlag'
          : selected
            ? canManage
              ? 'configuration.editFlag'
              : 'configuration.details'
            : 'configuration.addFlag',
      )
    "
    :editable="canManage"
    :deleting="deleting"
    :record-key="code"
    :busy="busy"
    :disabled="!ready || invalidCode"
    :uncertain="uncertain"
    :validation-error="validationError"
    :action-error="actionError"
    :confirmation="{
      id: 'config-flag-ack',
      label: t(deleting ? 'configuration.deleteAck' : 'configuration.changeAck'),
    }"
    @submit="submit"
  >
    <AppInput
      id="config-flag-code"
      v-model="code"
      :label="t('configuration.code')"
      :maxlength="160"
      required
      :disabled="disabled || !!selected"
      :hint="
        !deleting && !invalidCode && !knownCodes.has(code)
          ? t('configuration.unknownFlag')
          : undefined
      "
      :error="code && invalidCode ? t('configuration.keyInvalid') : undefined"
    />
    <template v-if="!deleting">
      <AppDropdown
        id="config-flag-module"
        v-model="moduleCode"
        :label="t('configuration.relatedModule')"
        :options="moduleOptions"
        searchable
        show-label
        :disabled="disabled"
      />
      <AppErrorState
        v-if="moduleError"
        :message="resolveErrorMessage(moduleError)"
        compact
        :retry="!busy"
        @retry="loadModules"
      />
      <p
        v-if="!auth.can('core.modules.read')"
        class="config-note"
      >
        {{ t('configuration.moduleLookupPermission') }}
      </p>
      <AppSwitch
        id="config-flag-enabled"
        v-model="enabled"
        :label="t('configuration.enabled')"
        :disabled="disabled"
      />
      <AppRange
        id="config-flag-rollout"
        v-model="rollout"
        :label="t('configuration.rollout')"
        :min="0"
        :max="100"
        :default-value="0"
        suffix="%"
        :disabled="disabled"
        :description="t('configuration.rolloutHint')"
      />
      <ConfigValueEditor
        v-model="draft"
        object-only
        :disabled="disabled"
      />
      <AppInput
        id="config-flag-description"
        v-model="description"
        :label="t('configuration.description')"
        :maxlength="1000"
        :disabled="disabled"
      />
    </template>
  </ConfigEditDialog>
</template>
