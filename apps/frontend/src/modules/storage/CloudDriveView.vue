<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { useToast } from '@/shared/composables/useToast';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import { mediaController } from '@/shared/media/mediaController';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useDriveContextMenu } from './useDriveContextMenu';
import { useDrivePreview } from './useDrivePreview';
import { useDriveFiles } from './useDriveFiles';
import { useDriveBrowser } from './useDriveBrowser';
import { useDriveSelection } from './useDriveSelection';
import { useDriveUploads } from './useDriveUploads';
import { useDriveMutations } from './useDriveMutations';
import DriveHeader from './DriveHeader.vue';
import DriveToolbar from './DriveToolbar.vue';
import DriveBulkBar from './DriveBulkBar.vue';
import DriveFileTable from './DriveFileTable.vue';
import DriveFileGrid from './DriveFileGrid.vue';
import DriveNewFolderDialog from './DriveNewFolderDialog.vue';
import DriveRenameDialog from './DriveRenameDialog.vue';
import DriveMoveDialog from './DriveMoveDialog.vue';
import DriveInfoDialog from './DriveInfoDialog.vue';

const props = defineProps<{
  organizationId?: string;
}>();

const { t, locale } = useI18n();
const toast = useToast();
const operations = useOperationsCenter();

const saving = ref(false);
const activeOrgId = computed(() => props.organizationId || operations.organizationId || '');

const files = useDriveFiles({
  activeOrgId: () => activeOrgId.value,
  hasExplicitOrganization: () => Boolean(props.organizationId),
  ensureOrganization: () => operations.ensureOrganization(),
});
const {
  assets,
  loading,
  error,
  loadFiles,
  applyAsset,
  prependAsset,
  removeAssets,
  clear: clearAssets,
  abort: abortList,
} = files;

const browser = useDriveBrowser({ assets });
const {
  currentFolder,
  searchQuery,
  kindFilter,
  sortField,
  sortDir,
  viewMode,
  breadcrumbs,
  childFolders,
  visibleAssets,
  totalBytes,
  openFolder,
  goUpFolder,
  addCreatedFolder,
  resetFolder,
} = browser;

const selection = useDriveSelection(() => visibleAssets.value);
const {
  selectedIds,
  allVisibleSelected,
  toggle,
  toggleAll,
  clear: clearSelection,
  retain,
  remove: removeSelection,
} = selection;

async function reload(): Promise<void> {
  const applied = await loadFiles();
  if (applied) {
    retain(new Set(assets.value.map((asset) => asset.id)));
  }
}

const uploads = useDriveUploads({
  activeOrgId: () => activeOrgId.value,
  currentFolder,
  saving,
  addAsset: prependAsset,
});
const {
  uploadProgress,
  uploadError,
  retryFiles,
  cancelActiveUpload,
  retryUpload,
  handleFilesSelected,
  dispose: disposeUploads,
} = uploads;

const mutations = useDriveMutations({
  activeOrgId: () => activeOrgId.value,
  currentFolder,
  saving,
  applyAsset,
  prependAsset,
  removeAssets,
  addCreatedFolder,
  clearSelection,
  removeSelection,
});
const {
  newFileName,
  showRenameModal,
  openRenameModal,
  handleRenameFile,
  targetMoveFolder,
  showMoveModal,
  openMoveModal,
  handleMoveFiles,
  showDeleteModal,
  openDeleteModal,
  handleDeleteFiles,
  downloadAsset,
  handleCopyFile,
} = mutations;

const showNewFolderModal = ref(false);
const newFolderName = ref('');

const showInfoModal = ref(false);
const infoAsset = ref<MediaAsset | null>(null);

function formatBytes(bytes: number): string {
  return formatFileSize(bytes, locale.value);
}

function navigateTo(path: string): void {
  openFolder(path);
  clearSelection();
}

function goUpAndClear(): void {
  goUpFolder();
  clearSelection();
}

function openNewFolderModal(): void {
  newFolderName.value = '';
  showNewFolderModal.value = true;
}

function handleCreateFolder(): void {
  const clean = newFolderName.value.trim().replace(/[/\\]+/g, '');
  if (!clean) return;
  const full = currentFolder.value ? `${currentFolder.value}/${clean}` : clean;
  addCreatedFolder(full);
  showNewFolderModal.value = false;
  toast.success(t('drive.folderCreated'));
}

const preview = useDrivePreview({
  activeOrgId: () => activeOrgId.value,
  visibleAssets,
});
const { openPreviewModal, close: closeViewer } = preview;

function openInfoModal(asset: MediaAsset): void {
  infoAsset.value = asset;
  showInfoModal.value = true;
}

const contextMenu = useDriveContextMenu({
  preview: openPreviewModal,
  download: downloadAsset,
  info: openInfoModal,
  rename: openRenameModal,
  move: (asset) => openMoveModal([asset]),
  copy: handleCopyFile,
  delete: (asset) => openDeleteModal([asset]),
});
const {
  open: assetMenuOpen,
  anchor: assetMenuAnchor,
  point: assetMenuPoint,
  items: contextMenuItems,
  openMenu: openAssetMenu,
  select: handleContextSelect,
} = contextMenu;

function selectedAssets(): MediaAsset[] {
  return assets.value.filter((asset) => selectedIds.value.includes(asset.id));
}

function bulkMoveSelected(): void {
  const targets = selectedAssets();
  if (targets.length > 0) openMoveModal(targets);
}

function bulkDeleteSelected(): void {
  const targets = selectedAssets();
  if (targets.length > 0) openDeleteModal(targets);
}

watch(activeOrgId, (_next, previous) => {
  closeViewer();
  if (previous && props.organizationId) mediaController.reset();
  clearAssets();
  resetFolder();
  clearSelection();
  void reload();
});

onBeforeUnmount(() => {
  closeViewer();
  abortList();
  disposeUploads();
  mediaController.reset();
  mediaRealtimeUnsub?.();
  mediaRealtimeUnsub = null;
  if (mediaRealtimeTimer !== null) clearTimeout(mediaRealtimeTimer);
});

let mediaRealtimeUnsub: (() => void) | null = null;
let mediaRealtimeTimer: ReturnType<typeof setTimeout> | null = null;

onMounted(() => {
  if (window.matchMedia('(max-width: 599px)').matches) viewMode.value = 'grid';
  mediaRealtimeUnsub = realtimeClient.onAnyEvent((event) => {
    if (event.organizationId !== activeOrgId.value) return;
    if (
      event.eventType !== 'media.processing.completed' &&
      event.eventType !== 'media.processing.failed'
    )
      return;
    if (mediaRealtimeTimer !== null) clearTimeout(mediaRealtimeTimer);
    mediaRealtimeTimer = setTimeout(() => {
      mediaRealtimeTimer = null;
      void loadFiles();
    }, 250);
  });
  void reload();
});
</script>

<template>
  <div
    class="cloud-drive"
    data-testid="universal-file-manager"
  >
    <DriveHeader
      v-model:view-mode="viewMode"
      @new-folder="openNewFolderModal"
    />

    <AppCard class="cloud-drive__summary-card">
      <div class="cloud-drive__quota-header">
        <span class="cloud-drive__quota-title">{{ $t('drive.storageSpace') }}</span>
        <span class="cloud-drive__quota-stats">
          {{ assets.length }} · {{ formatBytes(totalBytes) }}
        </span>
      </div>
    </AppCard>

    <AppFileDropzone
      multiple
      :label="$t('drive.uploadFile')"
      :hint="$t('drive.dropToUpload')"
      :busy="saving"
      :progress="uploadProgress"
      :cancellable="saving"
      :error="uploadError"
      :retryable="retryFiles.length > 0"
      :retry-label="$t('drive.retryUpload')"
      @select="handleFilesSelected"
      @cancel="cancelActiveUpload"
      @retry="retryUpload"
    />

    <DriveToolbar
      v-model:search="searchQuery"
      v-model:kind="kindFilter"
      v-model:sort="sortField"
      v-model:sort-dir="sortDir"
      :breadcrumbs="breadcrumbs"
      :current-folder="currentFolder"
      @open-folder="navigateTo"
    />

    <DriveBulkBar
      v-if="selectedIds.length > 0"
      :count="selectedIds.length"
      @move="bulkMoveSelected"
      @delete="bulkDeleteSelected"
      @clear="clearSelection"
    />

    <AppErrorState
      v-if="error"
      :message="error"
      :action-label="$t('common.retry')"
      @action="reload"
    />

    <AppCard
      v-else-if="loading"
      class="cloud-drive__card"
    >
      <AppSkeleton
        variant="table"
        :rows="5"
        :columns="5"
      />
    </AppCard>

    <div
      v-else-if="childFolders.length > 0 || visibleAssets.length > 0 || currentFolder"
      class="cloud-drive__table-wrapper"
    >
      <DriveFileTable
        v-if="viewMode === 'list'"
        :folders="childFolders"
        :assets="visibleAssets"
        :current-folder="currentFolder"
        :selected-ids="selectedIds"
        :all-visible-selected="allVisibleSelected"
        @open-folder="navigateTo"
        @go-up="goUpAndClear"
        @toggle-select-all="toggleAll"
        @toggle-select="toggle"
        @preview="openPreviewModal"
        @download="downloadAsset"
        @menu="openAssetMenu"
      />
      <DriveFileGrid
        v-else
        :folders="childFolders"
        :assets="visibleAssets"
        :current-folder="currentFolder"
        :selected-ids="selectedIds"
        @open-folder="navigateTo"
        @go-up="goUpAndClear"
        @toggle-select="toggle"
        @preview="openPreviewModal"
        @download="downloadAsset"
        @info="openInfoModal"
        @menu="openAssetMenu"
      />
    </div>

    <AppEmptyState
      v-else
      :title="$t('drive.noFiles')"
      :description="$t('drive.subtitle')"
    />

    <DriveNewFolderDialog
      v-model:open="showNewFolderModal"
      v-model="newFolderName"
      @submit="handleCreateFolder"
    />

    <DriveRenameDialog
      v-model:open="showRenameModal"
      v-model="newFileName"
      :busy="saving"
      @submit="handleRenameFile"
    />

    <DriveMoveDialog
      v-model:open="showMoveModal"
      v-model="targetMoveFolder"
      :busy="saving"
      @submit="handleMoveFiles"
    />

    <DriveInfoDialog
      v-model:open="showInfoModal"
      :asset="infoAsset"
    />

    <AppConfirmDialog
      v-model="showDeleteModal"
      :title="$t('drive.deleteSelected')"
      :description="$t('drive.deleteConfirm')"
      :confirm-label="$t('admin.delete')"
      :cancel-label="$t('common.cancel')"
      :busy="saving"
      danger
      @confirm="handleDeleteFiles"
    />

    <AppMenu
      v-model="assetMenuOpen"
      :items="contextMenuItems"
      :label="$t('admin.actions')"
      :anchor="assetMenuAnchor"
      :point="assetMenuPoint"
      @select="handleContextSelect"
    />
  </div>
</template>

<style scoped>
.cloud-drive {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  max-width: 1200px;
  margin: 0 auto;
  width: 100%;
}

.cloud-drive__quota-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
}

.cloud-drive__quota-title {
  font-weight: var(--type-body-medium-emphasis-weight);
  color: var(--text-1);
}

.cloud-drive__quota-stats {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.cloud-drive__table-wrapper {
  overflow-x: auto;
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--card);
}
</style>
