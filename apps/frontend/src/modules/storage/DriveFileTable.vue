<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatFileSize } from '@/shared/formatting/fileSize';
import DriveFileLink from './DriveFileLink.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import { kindLabelKey, type DriveFolder } from './driveModel';
import type {
  AppTableSort,
  AppTablePagination,
  AppTableSelection,
} from '@/shared/ui/data/AppTableToolbar.vue';

type DriveRow =
  | { type: 'up'; key: 'up' }
  | { type: 'folder'; key: string; folder: DriveFolder }
  | { type: 'asset'; key: string; asset: MediaAsset };

const props = defineProps<{
  folders: DriveFolder[];
  assets: MediaAsset[];
  currentFolder: string;
  selectedIds: string[];
  selectionActive: boolean;
  toolbarSelection: AppTableSelection;
  localFiles: ReadonlyMap<string, File>;
  sort: AppTableSort;
  pagination: AppTablePagination;
  menuItems: (asset: MediaAsset) => readonly ContextMenuItem[];
}>();

const emit = defineEmits<{
  openFolder: [path: string];
  goUp: [];
  updateSelection: [ids: string[]];
  setSelection: [active: boolean];
  preview: [asset: MediaAsset];
  sort: [sort: AppTableSort | null];
  exitSelection: [];
  menuSelect: [item: MenuItem, asset: MediaAsset];
}>();
const { t, locale } = useI18n();

const rows = computed<DriveRow[]>(() => [
  ...(props.currentFolder ? [{ type: 'up', key: 'up' } as const] : []),
  ...props.folders.map(
    (folder) => ({ type: 'folder', key: `folder-${folder.path}`, folder }) as const,
  ),
  ...props.assets.map((asset) => ({ type: 'asset', key: asset.id, asset }) as const),
]);
const columns = computed<AppDataTableColumn<DriveRow>[]>(() => [
  {
    key: 'name',
    sortable: true,
    label: t('drive.fileName'),
    mobile: 'primary',
    value: (row) => (row.type === 'asset' ? row.asset.originalName : ''),
  },
  {
    key: 'kind',
    sortable: true,
    label: t('drive.fileType'),
    value: (row) => (row.type === 'asset' ? t(kindLabelKey(row.asset.kind)) : ''),
    emptyText: ' ',
    mobile: 'hidden',
  },
  {
    key: 'size',
    sortable: true,
    label: t('drive.fileSize'),
    value: (row) => (row.type === 'asset' ? formatFileSize(row.asset.sizeBytes, locale.value) : ''),
    emptyText: ' ',
    mobile: 'hidden',
  },
  {
    key: 'date',
    sortable: true,
    label: t('drive.lastModified'),
    value: (row) => (row.type === 'asset' ? (row.asset.updatedAt ?? row.asset.createdAt) : null),
    format: 'datetime',
    emptyText: ' ',
    mobile: 'hidden',
  },
]);

function rowAttrs(row: DriveRow): Record<string, unknown> {
  return row.type === 'asset' ? { 'data-testid': 'drive-file-row' } : {};
}

function selectRowMenu(item: MenuItem, row: DriveRow): void {
  if (row.type === 'asset') emit('menuSelect', item, row.asset);
}

function updateSelection(keys: (string | number)[]): void {
  emit('updateSelection', keys.map(String));
}
</script>

<template>
  <AppDataTable
    :label="t('drive.title')"
    :rows="rows"
    :columns="columns"
    row-key="key"
    :row-attrs="rowAttrs"
    :row-menu="(row) => (row.type === 'asset' ? menuItems(row.asset) : [])"
    :row-selectable="(row) => row.type === 'asset'"
    :row-selection-label="
      (row) => (row.type === 'asset' ? `${t('common.select')} ${row.asset.originalName}` : '')
    "
    external-toolbar
    animated-selection
    :pagination="pagination"
    :sort="sort"
    :selectable="selectionActive"
    :toolbar-selection="toolbarSelection"
    @update:selection="emit('setSelection', $event)"
    @exit-selection="emit('exitSelection')"
    @update:sort="emit('sort', $event)"
    :selected="selectedIds"
    mobile-layout="list"
    @update:selected="updateSelection"
    @row-command="selectRowMenu"
  >
    <template #cell-name="{ row }">
      <AppButton
        v-if="row.type === 'up'"
        class="cloud-drive__folder-btn"
        variant="text"
        size="s"
        leading-icon="arrow-up"
        @click="emit('goUp')"
      >
        {{ t('drive.parentFolder') }}
      </AppButton>
      <AppButton
        v-else-if="row.type === 'folder'"
        class="cloud-drive__folder-btn"
        variant="text"
        size="s"
        leading-icon="folder-open"
        @click="emit('openFolder', row.folder.path)"
      >
        {{ row.folder.name }}
      </AppButton>
      <DriveFileLink
        v-else
        :asset="row.asset"
        :local-file="localFiles.get(row.asset.id)"
        :current-folder="currentFolder"
        @preview="emit('preview', $event)"
      />
    </template>
  </AppDataTable>
</template>
