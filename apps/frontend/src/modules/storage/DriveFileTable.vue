<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { AppIcon } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import {
  getAssetFolder,
  isPreviewProcessing,
  didPreviewFail,
  isReady,
  kindIconName,
  kindLabelKey,
  type DriveFolder,
} from './driveModel';

type DriveRow =
  | { type: 'up'; key: 'up' }
  | { type: 'folder'; key: string; folder: DriveFolder }
  | { type: 'asset'; key: string; asset: MediaAsset };

const props = defineProps<{
  folders: DriveFolder[];
  assets: MediaAsset[];
  currentFolder: string;
  selectedIds: string[];
  menuItems: (asset: MediaAsset) => readonly ContextMenuItem[];
}>();

const emit = defineEmits<{
  openFolder: [path: string];
  goUp: [];
  updateSelection: [ids: string[]];
  preview: [asset: MediaAsset];
  download: [asset: MediaAsset];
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
    label: t('drive.fileName'),
    mobile: 'primary',
    value: (row) => (row.type === 'asset' ? row.asset.originalName : ''),
  },
  {
    key: 'kind',
    label: t('drive.fileType'),
    value: (row) => (row.type === 'asset' ? t(kindLabelKey(row.asset.kind)) : ''),
    emptyText: ' ',
    mobile: 'hidden',
  },
  {
    key: 'updatedAt',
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
  const visible = new Set(props.assets.map((asset) => asset.id));
  emit('updateSelection', [
    ...props.selectedIds.filter((key) => !visible.has(key)),
    ...keys.map(String).filter((key) => visible.has(key)),
  ]);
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
    :selectable="assets.length > 0"
    :selected="selectedIds"
    :actions-label="t('admin.actions')"
    mobile-layout="list"
    @update:selected="updateSelection"
    @row-command="selectRowMenu"
  >
    <template #cell-name="{ row }">
      <AppButton
        v-if="row.type === 'up'"
        class="cloud-drive__folder-btn"
        variant="ghost"
        size="s"
        leading-icon="arrow-up"
        @click="emit('goUp')"
      >
        {{ t('drive.parentFolder') }}
      </AppButton>
      <AppButton
        v-else-if="row.type === 'folder'"
        class="cloud-drive__folder-btn"
        variant="ghost"
        size="s"
        leading-icon="folder-open"
        @click="emit('openFolder', row.folder.path)"
      >
        {{ row.folder.name }}
      </AppButton>
      <div
        v-else
        class="drive-file-identity"
      >
        <AppIcon
          :name="kindIconName(row.asset.kind)"
          :size="20"
        />
        <div class="drive-file-identity__text">
          <strong>{{ row.asset.originalName }}</strong>
          <small>
            {{ formatFileSize(row.asset.sizeBytes, locale) }}
            <template v-if="getAssetFolder(row.asset) !== currentFolder">
              ? {{ `/${getAssetFolder(row.asset)}` }}
            </template>
          </small>
          <AppBadge
            v-if="isPreviewProcessing(row.asset)"
            variant="info"
            size="s"
          >
            {{ t('drive.processing') }}
          </AppBadge>
          <AppBadge
            v-else-if="didPreviewFail(row.asset)"
            variant="warning"
            size="s"
          >
            {{ t('drive.processingFailed') }}
          </AppBadge>
        </div>
      </div>
    </template>
    <template #actions="{ row }">
      <template v-if="row.type === 'asset'">
        <AppIconButton
          :label="t('media.preview')"
          size="s"
          :disabled="!isReady(row.asset)"
          @click="emit('preview', row.asset)"
        >
          <AppIcon
            name="eye"
            :size="18"
          />
        </AppIconButton>
        <AppIconButton
          :label="t('drive.download')"
          size="s"
          :disabled="!isReady(row.asset)"
          @click="emit('download', row.asset)"
        >
          <AppIcon
            name="download"
            :size="18"
          />
        </AppIconButton>
      </template>
    </template>
  </AppDataTable>
</template>

<style scoped>
.drive-file-identity {
  display: flex;
  align-items: flex-start;
  gap: var(--space-8);
  min-width: 0;
}

.drive-file-identity > svg {
  flex: none;
}

.drive-file-identity__text {
  min-width: 0;
  display: grid;
  justify-items: start;
  gap: var(--space-4);
  overflow-wrap: anywhere;
}

.drive-file-identity__text small {
  color: var(--text-2);
}
</style>
