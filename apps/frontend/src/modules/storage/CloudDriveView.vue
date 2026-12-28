<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
import { useWorkspaceResource } from '@/modules/workspace/useWorkspaceResource';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { useWorkspacePreference } from '@/shared/composables/useWorkspacePreference';
import { readCollectionPagination } from '@/shared/ui/data/collectionPreferences';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppNameDialog from '@/shared/ui/overlays/AppNameDialog.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMetadataList, { type AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import { mediaController } from '@/shared/media/mediaController';
import { formatClockDuration } from '@/shared/formatting/duration';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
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
import { MoveFolder, Trash2 } from '@/shared/ui/icons';
import DriveFileTable from './DriveFileTable.vue';
import DriveFileGrid from './DriveFileGrid.vue';

const props = defineProps<{
  organizationId?: string;
}>();

const { t, locale } = useI18n();
const operations = useOperationsCenter();
const auth = useAdminAuthStore();

const saving = ref(false);
const activeOrgId = computed(() => props.organizationId || operations.organizationId || '');
const preferenceOrganization = () => activeOrgId.value || undefined;

const {
  currentFolder,
  searchQuery,
  kindFilter,
  sort,
  selectSort,
  viewMode,
  breadcrumbs,
  folders,
  childFolders,
  openFolder,
  goUpFolder,
  resetFolder,
} = useDriveBrowser(preferenceOrganization);
const offset = ref(0);
const { value: savedPagination, ready: preferencesReady } = useWorkspacePreference(
  () => 'collections.drive.pagination',
  readCollectionPagination,
  preferenceOrganization,
);
const pageSize = computed(() => savedPagination.value.size);
const {
  assets,
  loading,
  error,
  loadFiles,
  total,
  fileCount,
  totalBytes,
  localFiles,
  rememberUpload,
  clear: clearAssets,
  abort: abortList,
} = useDriveFiles({
  activeOrgId: () => activeOrgId.value,
  hasExplicitOrganization: () => Boolean(props.organizationId),
  ensureOrganization: () => operations.ensureOrganization(),
  folders,
  query: () => ({
    folder: currentFolder.value || '/',
    kind: kindFilter.value === 'all' ? undefined : kindFilter.value,
    q: searchQuery.value.trim() || undefined,
    sort: sort.value.key,
    direction: sort.value.direction,
    offset: offset.value,
    limit: pageSize.value,
  }),
});
const pagination = computed(() => ({
  offset: offset.value,
  limit: pageSize.value,
  total: total.value,
  loading: loading.value,
  selectPageSize: true,
}));

const sizeText = computed(() =>
  activeOrgId.value && !error.value && (!loading.value || assets.value.length)
    ? formatBytes(totalBytes.value)
    : null,
);
const searchActive = computed(
  () => Boolean(searchQuery.value.trim()) || kindFilter.value !== 'all',
);
const showEmpty = computed(() => !childFolders.value.length && !assets.value.length);
const emptyFolder = computed(() => showEmpty.value && !searchActive.value && !offset.value);

function clearFilters(): void {
  searchQuery.value = '';
  kindFilter.value = 'all';
}

function goToPage(next: number): void {
  offset.value = next;
  if (!currentFolder.value && !searchActive.value) {
    savedPagination.value = { size: pageSize.value, offset: next };
  }
}

function selectPageSize(size: number): void {
  savedPagination.value = { size, offset: 0 };
}

function changeSort(next: Parameters<typeof selectSort>[0]): void {
  if (savedPagination.value.offset) savedPagination.value = { size: pageSize.value, offset: 0 };
  selectSort(next);
}

const selection = useDriveSelection();
const { selectedIds, toggle, clear: clearSelection, retain, remove: removeSelection } = selection;

const selectionActive = ref(false);
const toolbarSelection = computed(() => ({
  active: selectionActive.value,
  count: selectedIds.value.length,
  disabled: saving.value || (!selectionActive.value && !assets.value.length),
  options: [
    { value: 'move', label: t('drive.moveSelected'), icon: MoveFolder },
    { value: 'delete', label: t('drive.deleteSelected'), icon: Trash2 },
  ],
}));
const selectAll = computed(() =>
  selectionActive.value
    ? {
        checked: !!assets.value.length && selectedIds.value.length === assets.value.length,
        indeterminate:
          selectedIds.value.length > 0 && selectedIds.value.length < assets.value.length,
        disabled: !assets.value.length,
      }
    : undefined,
);

function setSelection(active: boolean): void {
  selectionActive.value = active;
  clearSelection();
}
function toggleAll(): void {
  selectedIds.value = selectAll.value?.checked ? [] : assets.value.map((asset) => asset.id);
}

async function reload(): Promise<void> {
  if (!preferencesReady.value) return;
  if (!(await loadFiles())) return;
  if (offset.value > 0 && offset.value >= total.value) {
    offset.value = Math.floor(Math.max(0, total.value - 1) / pageSize.value) * pageSize.value;
    return;
  }
  retain(new Set(assets.value.map((asset) => asset.id)));
}

let dirty = false;
function changed(deletedId?: string): void {
  if (deletedId) localFiles.delete(deletedId);
  dirty = true;
}
watch(saving, (busy) => {
  if (!busy && dirty) {
    dirty = false;
    void reload();
  }
});
watch(
  [
    currentFolder,
    kindFilter,
    () => sort.value.key,
    () => sort.value.direction,
    searchQuery,
    pageSize,
  ],
  () => {
    offset.value = 0;
  },
  { flush: 'sync' },
);
watch(
  [
    currentFolder,
    kindFilter,
    searchQuery,
    () => sort.value.key,
    () => sort.value.direction,
    pageSize,
    offset,
    activeOrgId,
    preferencesReady,
  ],
  (next, previous, cleanup) => {
    clearSelection();
    abortList();
    if (next[2] !== previous[2] && next[2].trim()) {
      const timer = setTimeout(() => void reload(), 220);
      cleanup(() => clearTimeout(timer));
    } else void reload();
  },
);

const uploads = useDriveUploads({
  activeOrgId: () => activeOrgId.value,
  currentFolder,
  saving,
  addAsset: (asset, file) => {
    rememberUpload(asset, file);
    changed();
  },
});
const {
  uploading,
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
  // listAssets only returns files owned by the current person and organization.
  isCurrentAsset: (asset) => !loading.value && assets.value.includes(asset),
  currentFolder,
  saving,
  changed,
  goUp: goUpAndClear,
  clearSelection,
  removeSelection,
});
const {
  showNewFolderModal,
  newFolderName,
  openNewFolderModal,
  handleCreateFolder,
  showDeleteFolderModal,
  handleDeleteFolder,
  newFileName,
  showRenameModal,
  openRenameModal,
  handleRenameFile,
  targetMoveFolder,
  canMove,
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
      ? [{ label: t('drive.duration'), value: formatClockDuration(asset.durationSeconds) }]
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

const preview = useDrivePreview({
  activeOrgId: () => activeOrgId.value,
  visibleAssets: assets,
});
const { openPreviewModal, close: closeViewer } = preview;
useWorkspaceResource(
  'drive',
  'assetId',
  activeOrgId,
  async (org, id, signal) => {
    const asset = await mediaApi.getAsset(org, id, signal);
    if (signal.aborted) return;
    if (asset.status === 'READY') openPreviewModal(asset);
    else openInfoModal(asset);
  },
  () => (showInfoModal.value ? infoAsset.value?.id : preview.currentId()),
  () => {
    closeViewer();
    showInfoModal.value = false;
    infoAsset.value = null;
  },
);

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
  canReprocess: mutations.canReprocess,
  reprocess: mutations.handleReprocess,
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

watch(
  activeOrgId,
  (_next, previous) => {
    disposeUploads();
    resetMutations();
    showInfoModal.value = false;
    infoAsset.value = null;
    closeViewer();
    if (previous && props.organizationId) mediaController.reset();
    dirty = false;
    clearAssets();
    resetFolder();
    clearFilters();
    offset.value = 0;
    setSelection(false);
  },
  { flush: 'sync' },
);

watch(
  [activeOrgId, preferencesReady],
  ([org, ready]) => {
    if (org && ready) offset.value = savedPagination.value.offset;
  },
  { immediate: true, flush: 'sync' },
);

onBeforeUnmount(() => {
  closeViewer();
  abortList();
  disposeUploads();
  resetMutations();
});

watch(
  [activeOrgId, () => auth.identity?.account.personId, coreAdminSessionEpoch],
  ([organizationId, personId], _, onCleanup) => {
    if (!organizationId || !personId) return;
    let timer: ReturnType<typeof setTimeout> | undefined;
    function scheduleRefresh() {
      clearTimeout(timer);
      timer = setTimeout(() => {
        if (saving.value) changed();
        else void reload();
      }, 250);
    }
    const unsubscribe = subscribeUserEvents(
      { organizationId, personId },
      (event) => {
        if (
          event.eventType === 'media.processing.completed' ||
          event.eventType === 'media.processing.failed'
        )
          scheduleRefresh();
      },
      scheduleRefresh,
    );
    onCleanup(() => {
      unsubscribe();
      clearTimeout(timer);
    });
  },
  { immediate: true },
);

onMounted(() => void reload());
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
      !activeOrgId
        ? t('workspace.noOrganization')
        : emptyFolder
          ? t(currentFolder ? 'drive.emptyFolder' : 'drive.noFiles')
          : null
    "
    :search-empty="showEmpty && searchActive ? t('menus.noResults') : null"
    @retry="reload"
    @clear-search="clearFilters"
  >
    <template #header>
      <DriveHeader
        v-model:view-mode="viewMode"
        :empty="emptyFolder"
        :file-count="fileCount"
        :size-text="sizeText"
        :busy="saving"
        @new-folder="openNewFolderModal"
      />
    </template>

    <template
      v-if="activeOrgId"
      #toolbar
    >
      <div class="cloud-drive__tools">
        <AppFileDropzone
          compact
          multiple
          :model-value="uploadFiles"
          :removable="false"
          :label="$t('drive.uploadFile')"
          :disabled="saving && !uploading"
          :busy="uploading"
          :progress="uploadProgress"
          :cancellable="uploading"
          :error="uploadError"
          :retryable="retryFiles.length > 0"
          :retry-label="$t('drive.retryUpload')"
          @select="handleFilesSelected"
          @cancel="cancelActiveUpload"
          @retry="retryUpload"
        />

        <DriveToolbar
          v-if="!emptyFolder || currentFolder"
          :empty="emptyFolder"
          v-model:search="searchQuery"
          v-model:kind="kindFilter"
          :sort="sort"
          :pagination="pagination"
          :selection="toolbarSelection"
          :select-all="selectAll"
          @selection="setSelection"
          @select-all="toggleAll"
          @bulk-action="
            (action) =>
              action === 'move' ? bulkMoveSelected() : action === 'delete' && bulkDeleteSelected()
          "
          @refresh="reload"
          @offset="goToPage"
          @page-size="selectPageSize"
          @sort="changeSort"
          :breadcrumbs="breadcrumbs"
          @open-folder="navigateTo"
        />
      </div>
    </template>

    <template
      v-if="activeOrgId"
      #empty-action
    >
      <AppButton
        icon="restart"
        show-label
        :label="t('common.refresh')"
        variant="secondary"
        @click="reload"
      />
      <AppButton
        v-if="currentFolder && emptyFolder"
        icon="trash"
        show-label
        :label="$t('drive.deleteFolder')"
        :disabled="saving"
        variant="secondary"
        data-testid="drive-delete-folder-btn"
        @click="showDeleteFolderModal = true"
      />
    </template>

    <DriveFileTable
      v-if="viewMode === 'list'"
      :folders="childFolders"
      :assets="assets"
      :local-files="localFiles"
      :selection-active="selectionActive"
      :toolbar-selection="toolbarSelection"
      @set-selection="setSelection"
      :current-folder="currentFolder"
      :selected-ids="selectedIds"
      :menu-items="contextMenuItems"
      @open-folder="navigateTo"
      @go-up="goUpAndClear"
      :sort="sort"
      :pagination="pagination"
      @sort="changeSort"
      @exit-selection="setSelection(false)"
      @update-selection="selectedIds = $event"
      @preview="openPreviewModal"
      @menu-select="handleContextSelect"
    />
    <DriveFileGrid
      v-else
      :folders="childFolders"
      :assets="assets"
      :local-files="localFiles"
      :selection-active="selectionActive"
      :current-folder="currentFolder"
      :selected-ids="selectedIds"
      :menu-items="contextMenuItems"
      @open-folder="navigateTo"
      @go-up="goUpAndClear"
      @toggle-select="toggle"
      @preview="openPreviewModal"
      @menu-select="handleContextSelect"
    />
    <template #overlays>
      <AppNameDialog
        v-model:open="showNewFolderModal"
        v-model="newFolderName"
        :title="t('drive.newFolder')"
        :label="t('drive.folderName')"
        :submit-label="t('drive.createFolder')"
        :busy="saving"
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
        :submit-disabled="!canMove"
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
        v-model="showDeleteFolderModal"
        :title="$t('drive.deleteFolder')"
        :description="$t('drive.deleteFolderConfirm', { name: currentFolder })"
        :confirm-label="$t('admin.delete')"
        :cancel-label="$t('common.cancel')"
        :busy="saving"
        danger
        @confirm="handleDeleteFolder"
      />

      <AppConfirmDialog
        v-model="showDeleteModal"
        :title="$t('drive.deleteSelected')"
        :description="$t('drive.deleteConfirm')"
        :confirm-label="$t('drive.deleteSelected')"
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
