<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { coreConfiguration, type CoreModule } from '@/shared/api/core/configuration';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import { useAdminOperation } from './useAdminOperation';
import { useConfigCollection } from './configuration/useConfigCollection';
import ConfigSettingsPanel from './configuration/ConfigSettingsPanel.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDataTable, {
  type AppDataTableColumn,
  type AppDataTableSort,
} from '@/shared/ui/data/AppDataTable.vue';
import { matchesTableSearch, tableSearchTerms } from '@/shared/ui/data/tableSearch';
import {
  readCollectionPagination,
  readCollectionSort,
} from '@/shared/ui/data/collectionPreferences';
import { useWorkspacePreference } from '@/shared/composables/useWorkspacePreference';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
const { t, locale } = useI18n();
const auth = useAdminAuthStore();
const canRead = computed(() => auth.can('core.modules.read'));
const detailGuard = useAdminOperation();
const search = ref('');
const { value: sort } = useWorkspacePreference<AppDataTableSort | null>(
  () => (canRead.value ? 'collections.admin.modules.sort' : undefined),
  (value) => readCollectionSort(value, ['name', 'code', 'version', 'enabled']),
);
const { value: localPage, ready: preferencesReady } = useWorkspacePreference(
  () => (canRead.value ? 'collections.admin.modules.pagination' : undefined),
  readCollectionPagination,
);
function selectSort(next: AppDataTableSort | null): void {
  sort.value = next;
  if (localPage.value.offset) localPage.value = { size: localPage.value.size, offset: 0 };
}
const code = ref<string | null>(null);
const selected = ref<CoreModule | null>(null);
const metadata = computed(() => {
  const module = selected.value;
  if (!module) return [];
  return [
    { label: t('configuration.code'), value: module.code },
    { label: t('configuration.version'), value: module.version },
    { label: t('configuration.schemaVersion'), value: module.settingsSchemaVersion },
    {
      label: t('configuration.state'),
      value: t(module.enabled ? 'configuration.enabled' : 'configuration.disabled'),
    },
    {
      label: t('configuration.installedAt'),
      value: formatDateTime(module.installedAt, locale.value),
    },
  ];
});
const detailBusy = ref(false);
const detailError = ref<unknown>(null);
const confirm = ref(false);
const ack = ref(false);
const collection = useConfigCollection(
  () => coreConfiguration.modules(),
  () => {
    code.value = null;
    selected.value = null;
    confirm.value = false;
    detailGuard.begin();
    detailBusy.value = false;
    detailError.value = null;
  },
);
const { items, loading, ready, error, busy, actionError, uncertain, saved } = collection;
const canManage = computed(() => auth.can('core.modules.manage'));
const accessDenied = computed(
  () =>
    !canRead.value || (error.value instanceof ApiError && [401, 403].includes(error.value.status)),
);
const columns = computed<AppDataTableColumn<CoreModule>[]>(() => [
  { key: 'name', label: t('workbench.fields.name'), mobile: 'primary', sortable: true },
  { key: 'code', label: t('configuration.code'), mono: true, sortable: true },
  { key: 'version', label: t('configuration.version'), sortable: true },
  {
    key: 'enabled',
    label: t('configuration.state'),
    value: (row) => t(row.enabled ? 'configuration.enabled' : 'configuration.disabled'),
    sortable: true,
  },
]);
const terms = computed(() => tableSearchTerms(search.value, locale.value));
const filtered = computed(() =>
  items.value.filter((m) => matchesTableSearch(terms.value, [m.code, m.name], locale.value)),
);

function rowMenu(): ContextMenuItem[] {
  return ready.value && !busy.value
    ? [{ id: 'open', icon: 'info', label: t('configuration.openModule') }]
    : [];
}

function choose(item: MenuItem, row: CoreModule): void {
  if (item.id === 'open') void detail(row.code);
}

async function detail(value: string) {
  if (!canRead.value || !ready.value || busy.value) return;
  const op = detailGuard.begin();
  code.value = value;
  selected.value = null;
  detailError.value = null;
  detailBusy.value = true;
  try {
    const row = await coreConfiguration.module(value);
    if (detailGuard.current(op)) selected.value = row;
  } catch (e) {
    if (detailGuard.current(op)) detailError.value = e;
  } finally {
    if (detailGuard.current(op)) detailBusy.value = false;
  }
}
function back() {
  detailGuard.begin();
  code.value = null;
  selected.value = null;
  detailBusy.value = false;
  detailError.value = null;
  confirm.value = false;
}
async function refresh() {
  await collection.load();
  if (code.value && ready.value) await detail(code.value);
}
async function toggle() {
  if (!canRead.value || !canManage.value || !selected.value || !ack.value) return;
  const row = selected.value;
  await collection.mutate(
    () => coreConfiguration.setModule(row.code, !row.enabled),
    (changed) => {
      selected.value = changed;
      confirm.value = false;
    },
  );
}
watch(
  [canRead, coreAdminSessionEpoch],
  ([allowed]) => {
    if (allowed) void collection.load();
    else {
      back();
      items.value = [];
      ready.value = false;
    }
  },
  { immediate: true },
);
</script>
<template>
  <AppCollectionPage
    v-if="!code"
    data-testid="admin-modules"
    width="wide"
    :title="t('admin.modules')"
    :access-denied="accessDenied"
    :access-denied-message="t('configuration.noRead')"
    :show-pagination="false"
  >
    <template
      v-if="saved"
      #status
    >
      <span role="status">{{ t('configuration.saved') }}</span>
    </template>
    <AppErrorState
      v-if="error && filtered.length"
      :message="resolveErrorMessage(error)"
      compact
    />
    <AppDataTable
      :refreshable="{ loading, disabled: busy }"
      v-model:query="search"
      :sort="sort"
      @update:sort="selectSort"
      :label="t('admin.modules')"
      :columns="columns"
      :rows="filtered"
      row-key="code"
      mobile-layout="accordion"
      local-sort
      local-pagination
      :local-page="localPage"
      @update:offset="localPage = { size: localPage.size, offset: $event }"
      @update:page-size="localPage = { size: $event, offset: 0 }"
      :loading="!preferencesReady || (loading && !items.length)"
      :error="error && !filtered.length ? resolveErrorMessage(error) : null"
      :empty="t('configuration.emptyModules')"
      :search-active="Boolean(terms.length)"
      :search-empty="t('workbench.noMatches')"
      :row-menu="rowMenu"
      @clear-search="search = ''"
      @retry="refresh"
      @row-command="choose"
    >
      <template #search>
        <AppSearchField
          id="config-module-search"
          v-model="search"
          :label="t('configuration.searchModules')"
          header-search="local"
        />
      </template>
      <template #cell-enabled="{ row }">
        <AppBadge :variant="row.enabled ? 'success' : 'neutral'">
          {{ t(row.enabled ? 'configuration.enabled' : 'configuration.disabled') }}
        </AppBadge>
      </template>
    </AppDataTable>
  </AppCollectionPage>

  <AppEntityPage
    v-else
    width="wide"
    :title="selected?.name ?? t('admin.modules')"
    :loading="detailBusy"
    back-action
    :back-label="t('configuration.backModules')"
    :back-disabled="busy"
    :access-denied="!canRead"
    :error-kind="resolvePageErrorKind(detailError)"
    @back="back"
    :error="detailError ? resolveErrorMessage(detailError) : null"
    :metadata="metadata"
    @retry="refresh"
  >
    <template
      v-if="selected?.description"
      #description
    >
      {{ selected.description }}
    </template>
    <template #actions>
      <AppButton
        icon="restart"
        :label="t('configuration.refresh')"
        variant="secondary"
        :loading="loading || detailBusy"
        :disabled="busy"
        @click="refresh"
      />
      <AppButton
        v-if="selected && canManage"
        :leading-icon="selected.enabled ? 'lock' : 'check-circle'"
        :variant="selected.enabled ? 'danger' : 'primary'"
        :disabled="!ready || busy || uncertain"
        @click="
          ack = false;
          actionError = null;
          confirm = true;
        "
      >
        {{ t(selected.enabled ? 'configuration.disableModule' : 'configuration.enableModule') }}
      </AppButton>
    </template>
    <p
      v-if="saved"
      role="status"
    >
      {{ t('configuration.saved') }}
    </p>
    <AppErrorState
      v-if="error || uncertain"
      :message="uncertain ? t('configuration.uncertain') : resolveErrorMessage(error)"
      compact
    />
    <ConfigSettingsPanel
      v-if="selected"
      :key="selected.code"
      :module-code="selected.code"
    />
    <template #overlays>
      <AppConfirmDialog
        v-if="selected"
        v-model="confirm"
        :title="t(selected.enabled ? 'configuration.disableModule' : 'configuration.enableModule')"
        :description="t('configuration.moduleChangeHint', { name: selected.name })"
        :confirm-label="t('configuration.confirm')"
        :danger="selected.enabled"
        :busy="busy"
        :confirm-disabled="!canManage || !ack || !ready || uncertain"
        :action-error="
          uncertain
            ? t('configuration.uncertain')
            : actionError
              ? resolveErrorMessage(actionError)
              : null
        "
        @confirm="toggle"
      >
        <AppCheckbox
          id="config-module-ack"
          v-model="ack"
          :label="t('configuration.changeAck')"
          :disabled="busy || uncertain"
        />
      </AppConfirmDialog>
    </template>
  </AppEntityPage>
</template>
