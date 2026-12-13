<script setup lang="ts">
import { computed, ref, nextTick } from 'vue';
import { useI18n } from 'vue-i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppDataTable, {
  type AppDataTableColumn,
  type AppDataTableSort,
} from '@/shared/ui/data/AppDataTable.vue';
import { tableRowCommand } from '@/shared/ui/data/tableCommands';
import { useCopyTableValues } from '@/shared/ui/data/useCopyTableValues';
import { useTableRowClipboard } from '@/shared/ui/data/useTableRowClipboard';
import { useToast } from '@/shared/composables/useToast';
import { Copy } from '@/shared/ui/icons';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';

const { t } = useI18n();
const toast = useToast();
const copyTableValues = useCopyTableValues();
const props = defineProps<{ languages: readonly { value: string; label: string }[] }>();

const tableSort = ref<AppDataTableSort | null>(null);
const tableQuery = ref('');
const tableFilter = ref('all');
const tableSelecting = ref(false);
const tableSelected = ref<Array<string | number>>([]);
const tableLanguages = ref(props.languages.slice(0, 3).map((row) => ({ ...row, id: row.value })));
type TableLanguage = (typeof tableLanguages.value)[number];
const tableEditOpen = ref(false);
const tableDeleteOpen = ref(false);
const tableDraft = ref<TableLanguage>({ id: '', label: '', value: '' });
const rowToDelete = ref<TableLanguage | null>(null);
let nextDemoRow = 0;
const rowClipboard = useTableRowClipboard({
  rows: tableLanguages,
  key: (row) => row.id,
  snapshot: (row) => ({ ...row }),
  clone: (row) => ({ ...row, id: `new-language-${++nextDemoRow}` }),
});
const tableFilters = computed(() => [
  { value: 'all', label: t('controls.adaptiveTableAllLanguages') },
  ...tableLanguages.value.map(({ id, label }) => ({ value: id, label })),
]);
const tableColumns = computed<AppDataTableColumn<TableLanguage>[]>(() => [
  { key: 'label', label: t('menus.language'), sortable: true, mobile: 'primary' },
  { key: 'value', label: t('configuration.code'), sortable: true, mobile: 'secondary' },
]);
const tableRows = computed(() =>
  tableLanguages.value.filter((row) => tableFilter.value === 'all' || row.id === tableFilter.value),
);
function setTableSelection(active: boolean): void {
  tableSelecting.value = active;
  tableSelected.value = [];
}

async function copyTableCodes(): Promise<void> {
  const selected = new Set(tableSelected.value);
  await copyTableValues(
    tableRows.value.filter((row) => selected.has(row.id)).map((row) => row.value),
  );
}
const canSaveTableRow = computed(() =>
  Boolean(tableDraft.value.label.trim() && tableDraft.value.value.trim()),
);

function editTableRow(row: TableLanguage): void {
  tableDraft.value = { ...row };
  tableEditOpen.value = true;
}

function createTableRow(): void {
  tableDraft.value = { id: '', label: '', value: '' };
  tableEditOpen.value = true;
}

function saveTableRow(): void {
  if (!canSaveTableRow.value) return;
  const { id, label, value } = tableDraft.value;
  const row = {
    id: id || `new-language-${++nextDemoRow}`,
    label: label.trim(),
    value: value.trim(),
  };
  if (id) {
    tableLanguages.value = tableLanguages.value.map((item) => (item.id === id ? row : item));
  } else {
    tableLanguages.value = [...tableLanguages.value, row];
    tableFilter.value = 'all';
    tableQuery.value = '';
  }
  tableEditOpen.value = false;
  toast.success(t('dataTable.rowSaved'));
}

function askToDeleteTableRow(row: TableLanguage): void {
  rowToDelete.value = row;
  tableDeleteOpen.value = true;
}

function demoTableMenu(row: TableLanguage): readonly ContextMenuItem[] {
  return [
    tableRowCommand('edit', t),
    tableRowCommand('duplicate', t),
    { id: 'clipboard-divider', kind: 'separator', label: '' },
    tableRowCommand('copy', t),
    tableRowCommand('cut', t),
    tableRowCommand('paste', t, !rowClipboard.canPaste(row)),
    { id: 'delete-divider', kind: 'separator', label: '' },
    tableRowCommand('delete', t),
  ];
}

function runDemoTableCommand(item: MenuItem, row: TableLanguage): void {
  if (item.id === 'edit') editTableRow(row);
  if (item.id === 'delete') askToDeleteTableRow(row);
  if (item.id === 'copy' || item.id === 'cut') {
    rowClipboard[item.id](row);
    toast.success(t(item.id === 'copy' ? 'dataTable.rowCopied' : 'dataTable.rowCut'));
  }
  if (
    (item.id === 'duplicate' && rowClipboard.duplicate(row)) ||
    (item.id === 'paste' && rowClipboard.paste(row))
  ) {
    tableSort.value = null;
    tableFilter.value = 'all';
    toast.success(t(item.id === 'duplicate' ? 'dataTable.rowDuplicated' : 'dataTable.rowPasted'));
  }
}

async function deleteTableRow(): Promise<void> {
  const id = rowToDelete.value?.id;
  if (!id || !tableLanguages.value.some((row) => row.id === id)) return;
  tableLanguages.value = tableLanguages.value.filter((row) => row.id !== id);
  tableSelected.value = tableSelected.value.filter((selected) => selected !== id);
  if (!tableLanguages.value.length) setTableSelection(false);
  if (tableFilter.value === id) tableFilter.value = 'all';
  tableDeleteOpen.value = false;
  await nextTick();
  toast.success(t('dataTable.rowDeleted'));
  document.getElementById('demo-table-filter')?.focus({ preventScroll: true });
}
</script>
<template>
  <AppPageSection
    :title="$t('controls.adaptiveTable')"
    :help="$t('controls.adaptiveTableHint')"
  >
    <AppDataTable
      id="demo-adaptive-list"
      v-model:query="tableQuery"
      v-model:sort="tableSort"
      :columns="tableColumns"
      :rows="tableRows"
      :label="$t('controls.adaptiveTable')"
      :empty="$t('controls.adaptiveTableEmpty')"
      :search-active="tableFilter !== 'all'"
      @clear-search="tableFilter = 'all'"
      :row-menu="demoTableMenu"
      local-search
      local-sort
      local-pagination
      animated-selection
      :selectable="tableSelecting"
      :selected="tableSelected"
      :row-selection-label="(row) => t('dataTable.selectRow', { row: row.label })"
      :toolbar-selection="{
        active: tableSelecting,
        count: tableSelected.length,
        options: [{ value: 'copy.codes', label: t('dataTable.copyCodes'), icon: Copy }],
      }"
      @update:selection="setTableSelection"
      @update:selected="tableSelected = $event"
      @exit-selection="setTableSelection(false)"
      @bulk-action="copyTableCodes"
      @row-command="runDemoTableCommand"
      row-key="id"
      mobile-layout="accordion"
    >
      <template #filters>
        <AppDropdown
          id="demo-table-filter"
          v-model="tableFilter"
          :options="tableFilters"
          :label="$t('menus.language')"
        />
      </template>
      <template #toolbar-actions="{ compact }">
        <AppButton
          icon="plus"
          :show-label="compact"
          :label="$t('admin.create')"
          @click="createTableRow"
        />
      </template>
    </AppDataTable>
  </AppPageSection>
  <AppDialog
    v-model="tableEditOpen"
    :title="$t(tableDraft.id ? 'controls.adaptiveTableEditTitle' : 'admin.create')"
    size="s"
  >
    <form
      id="demo-table-edit-form"
      class="app-field-stack"
      @submit.prevent="saveTableRow"
    >
      <AppInput
        id="demo-table-edit-name"
        v-model="tableDraft.label"
        :label="$t('menus.language')"
        maxlength="64"
        required
        autofocus
      />
      <AppInput
        id="demo-table-edit-code"
        v-model="tableDraft.value"
        :label="$t('configuration.code')"
        maxlength="20"
        required
      />
    </form>
    <template #footer="{ requestClose }">
      <AppButton
        variant="secondary"
        @click="requestClose"
      >
        {{ $t('common.cancel') }}
      </AppButton>
      <AppButton
        form="demo-table-edit-form"
        type="submit"
        :disabled="!canSaveTableRow"
      >
        {{ $t('common.save') }}
      </AppButton>
    </template>
  </AppDialog>
  <AppConfirmDialog
    v-model="tableDeleteOpen"
    :title="$t('controls.adaptiveTableDeleteRow', { name: rowToDelete?.label ?? '' })"
    :confirm-label="$t('controls.adaptiveTableDeleteAction')"
    danger
    @confirm="deleteTableRow"
  />
</template>
