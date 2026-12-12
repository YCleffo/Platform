<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { useToast } from '@/shared/composables/useToast';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppNameDialog from '@/shared/ui/overlays/AppNameDialog.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppMetadataList, { type AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import { mediaController } from '@/shared/media/mediaController';
import { formatMediaTime } from '@/shared/media/mediaElement';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { getAssetFolder } from './driveModel';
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

const searchActive = computed(
  () => Boolean(searchQuery.value.trim()) || kindFilter.value !== 'all',
);
const showEmpty = computed(
  () =>
    !childFolders.value.length &&
    !visibleAssets.value.length &&
    (!currentFolder.value || searchActive.value),
);

function clearFilters(): void {
  searchQuery.value = '';
  kindFilter.value = 'all';
}

const selection = useDriveSelection();
const { selectedIds, toggle, clear: clearSelection, retain, remove: removeSelection } = selection;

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
  uploadFiles,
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
  reset: resetMutations,
} = mutations;

const showNewFolderModal = ref(false);
const newFolderName = ref('');

const showInfoModal = ref(false);
const infoAsset = ref<MediaAsset | null>(null);
const fileMetadata = computed<AppMetadataItem[]>(() => {
  const asset = infoAsset.value;
  if (!asset) return [];
  return [
    { label: t('drive.fileName'), value: asset.originalName, full: true },
    { label: t('drive.mimeType'), value: asset.verifiedMime || asset.originalMime },
    { label: t('drive.fileSize'), value: formatBytes(asset.sizeBytes) },
    { label: t('drive.folderPath'), value: `/${getAssetFolder(asset)}` },
    { label: t('drive.status'), value: asset.status },
    ...(asset.width && asset.height
      ? [{ label: t('drive.dimensions'), value: `${asset.width} × ${asset.height}` }]
      : []),
    ...(asset.durationSeconds
      ? [{ label: t('drive.duration'), value: formatMediaTime(asset.durationSeconds) }]
      : []),
    { label: t('drive.sha256'), value: asset.sha256, mono: true, full: true },
    { label: t('drive.createdAt'), value: formatDateTime(asset.createdAt, locale.value) },
  ];
});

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

function handleCreateFolder(name: string): void {
  const clean = name.replace(/[/\\]+/g, '');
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
const { items: contextMenuItems, select: handleContextSelect } = contextMenu;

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
  disposeUploads();
  resetMutations();
  showNewFolderModal.value = false;
  newFolderName.value = '';
  showInfoModal.value = false;
  infoAsset.value = null;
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
  resetMutations();
  mediaRealtimeUnsub?.();
  mediaRealtimeUnsub = null;
  if (mediaRealtimeTimer !== null) clearTimeout(mediaRealtimeTimer);
});

let mediaRealtimeUnsub: (() => void) | null = null;
let mediaRealtimeTimer: ReturnType<typeof setTimeout> | null = null;

onMounted(() => {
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
  <AppPage
    class="cloud-drive"
    width="wide"
    data-testid="universal-file-manager"
    :loading="loading && !assets.length"
    :loading-variant="viewMode === 'list' ? 'list' : 'card'"
    :loading-rows="5"
    :error="error || null"
    :empty="
      showEmpty && !searchQuery.trim()
        ? t(searchActive ? 'menus.noResults' : 'drive.noFiles')
        : null
    "
    :search-empty="showEmpty && searchQuery.trim() ? t('menus.noResults') : null"
    @retry="reload"
    @clear-search="clearFilters"
  >
    <template #header>
      <DriveHeader
        v-model:view-mode="viewMode"
        :file-count="assets.length"
        :size-text="formatBytes(totalBytes)"
        @new-folder="openNewFolderModal"
      />
    </template>

    <template #toolbar>
      <div class="cloud-drive__tools">
        <AppFileDropzone
          multiple
          :model-value="uploadFiles"
          :removable="false"
          :label="$t('drive.uploadFile')"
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
      </div>
    </template>

    <template #empty-action>
      <AppButton
        v-if="searchActive"
        variant="secondary"
        @click="clearFilters"
      >
        {{ $t('common.clear') }}
      </AppButton>
    </template>

    <DriveBulkBar
      v-if="selectedIds.length > 0"
      :count="selectedIds.length"
      @move="bulkMoveSelected"
      @delete="bulkDeleteSelected"
      @clear="clearSelection"
    />

    <DriveFileTable
      v-if="viewMode === 'list'"
      :folders="childFolders"
      :assets="visibleAssets"
      :current-folder="currentFolder"
      :selected-ids="selectedIds"
      :menu-items="contextMenuItems"
      @open-folder="navigateTo"
      @go-up="goUpAndClear"
      @update-selection="selectedIds = $event"
      @preview="openPreviewModal"
      @download="downloadAsset"
      @menu-select="handleContextSelect"
    />
    <DriveFileGrid
      v-else
      :folders="childFolders"
      :assets="visibleAssets"
      :current-folder="currentFolder"
      :selected-ids="selectedIds"
      :menu-items="contextMenuItems"
      @open-folder="navigateTo"
      @go-up="goUpAndClear"
      @toggle-select="toggle"
      @preview="openPreviewModal"
      @download="downloadAsset"
      @info="openInfoModal"
      @menu-select="handleContextSelect"
    />
    <template #overlays>
      <AppNameDialog
        v-model:open="showNewFolderModal"
        v-model="newFolderName"
        :title="t('drive.newFolder')"
        :label="t('drive.folderName')"
        :submit-label="t('drive.createFolder')"
        @submit="handleCreateFolder"
      />

      <AppNameDialog
        v-model:open="showRenameModal"
        v-model="newFileName"
        :title="t('drive.renameFile')"
        :label="t('drive.fileName')"
        :busy="saving"
        @submit="handleRenameFile"
      />

      <AppNameDialog
        v-model:open="showMoveModal"
        v-model="targetMoveFolder"
        :title="t('drive.moveFile')"
        :label="t('drive.folderPath')"
        :busy="saving"
        allow-empty
        @submit="handleMoveFiles"
      />

      <AppDialog
        v-model="showInfoModal"
        :title="t('drive.fileInfo')"
        size="m"
      >
        <AppMetadataList :items="fileMetadata" />
      </AppDialog>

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
    </template>
  </AppPage>
</template>

<style scoped>
.cloud-drive__tools {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-12);
}
</style>
