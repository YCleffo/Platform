<script setup lang="ts">
import { AppIcon } from '@/shared/ui/icons';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { computeBlobSha256, mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { ArrowUp, FolderOpen } from '@/shared/ui/icons';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import {
  useOperationsCenter,
  type UploadTrackerHandle,
} from '@/modules/workspace/useOperationsCenter';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import { mediaController } from '@/shared/media/mediaController';
import { assetPlayback, isPlayableMedia } from '@/shared/media/assetPlayback';
import { useFileViewer, type ViewerFile } from '@/shared/media/fileViewer';
import type { MediaKind } from '@/shared/ui/media/types';

const props = defineProps<{
  organizationId?: string;
}>();

type SortField = 'name' | 'size' | 'date';
type SortDir = 'asc' | 'desc';
type KindFilter = 'all' | 'image' | 'video' | 'audio' | 'document';

const { t, locale } = useI18n();
const toast = useToast();
const operations = useOperationsCenter();

const loading = ref(true);
const error = ref('');
const saving = ref(false);
const assets = ref<MediaAsset[]>([]);

// Navigation, search, filter, sort
const currentFolder = ref('');
const createdFolders = ref<string[]>([]);
const searchQuery = ref('');
const kindFilter = ref<KindFilter>('all');
const sortField = ref<SortField>('date');
const sortDir = ref<SortDir>('desc');
const viewMode = ref<'list' | 'grid'>('list');

// Multi-selection
const selectedIds = ref<string[]>([]);

// Upload state
const uploadProgress = ref<number | null>(null);
const uploadError = ref('');
const retryFiles = ref<File[]>([]);
let uploadController: AbortController | null = null;
let currentUploadHandle: UploadTrackerHandle | null = null;

// Modals
const showNewFolderModal = ref(false);
const newFolderName = ref('');

const showRenameModal = ref(false);
const renamingAsset = ref<MediaAsset | null>(null);
const newFileName = ref('');

const showMoveModal = ref(false);
const movingAssets = ref<MediaAsset[]>([]);
const targetMoveFolder = ref('');

const showInfoModal = ref(false);
const infoAsset = ref<MediaAsset | null>(null);

const showDeleteModal = ref(false);
const deletingAssets = ref<MediaAsset[]>([]);

const viewer = useFileViewer();
let listRequest: AbortController | null = null;

// Context menu
const contextTarget = ref<MediaAsset | null>(null);
const assetMenuOpen = ref(false);
const assetMenuAnchor = ref<HTMLElement | null>(null);
const assetMenuPoint = ref<{ x: number; y: number } | null>(null);

const activeOrgId = computed(() => props.organizationId || operations.organizationId || '');
function getAssetFolder(asset: MediaAsset): string {
  const raw = asset.metadata?.folderPath;
  return typeof raw === 'string' ? raw.replace(/^\/+|\/+$/g, '') : '';
}

function inferKind(file: File): MediaKind {
  const mime = (file.type || '').toLowerCase();
  if (mime.startsWith('image/')) return 'image';
  if (mime.startsWith('video/')) return 'video';
  if (mime.startsWith('audio/')) return 'audio';
  return 'document';
}

function formatBytes(bytes: number): string {
  return formatFileSize(bytes, locale.value);
}

function kindLabel(kind: string): string {
  if (kind === 'image') return t('drive.kindImage');
  if (kind === 'video') return t('drive.kindVideo');
  if (kind === 'audio' || kind === 'voice') return t('drive.kindAudio');
  return t('drive.kindDocument');
}

function kindIcon(kind: string): string {
  if (kind === 'image') return 'image';
  if (kind === 'video') return 'video-camera';
  if (kind === 'audio' || kind === 'voice') return 'volume';
  return 'file-text';
}

function isReady(asset: MediaAsset): boolean {
  return asset.status === 'READY';
}

const breadcrumbs = computed(() => {
  if (!currentFolder.value) return [];
  const parts = currentFolder.value.split('/').filter(Boolean);
  return parts.map((name, idx) => ({
    name,
    path: parts.slice(0, idx + 1).join('/'),
  }));
});

const allKnownFolders = computed<string[]>(() => {
  const set = new Set<string>();
  const addAncestors = (folder: string) => {
    const parts = folder.split('/').filter(Boolean);
    for (let i = 1; i <= parts.length; i += 1) {
      set.add(parts.slice(0, i).join('/'));
    }
  };
  for (const f of createdFolders.value) addAncestors(f);
  for (const asset of assets.value) {
    const f = getAssetFolder(asset);
    if (f) addAncestors(f);
  }
  return Array.from(set).sort();
});

const childFolders = computed<Array<{ name: string; path: string }>>(() => {
  const prefix = currentFolder.value ? `${currentFolder.value}/` : '';
  const needle = searchQuery.value.trim().toLowerCase();
  const seen = new Set<string>();
  const result: Array<{ name: string; path: string }> = [];

  for (const fullPath of allKnownFolders.value) {
    if (!fullPath.startsWith(prefix)) continue;
    const rest = fullPath.slice(prefix.length);
    if (!rest || rest.includes('/')) continue;
    if (needle && !rest.toLowerCase().includes(needle)) continue;
    if (!seen.has(fullPath)) {
      seen.add(fullPath);
      result.push({ name: rest, path: fullPath });
    }
  }
  return result.sort((a, b) => a.name.localeCompare(b.name));
});

const visibleAssets = computed<MediaAsset[]>(() => {
  const needle = searchQuery.value.trim().toLowerCase();
  const filtered = assets.value.filter((asset) => {
    if (!needle && getAssetFolder(asset) !== currentFolder.value) {
      return false;
    }
    if (needle && !asset.originalName.toLowerCase().includes(needle)) {
      return false;
    }
    if (kindFilter.value !== 'all') {
      const k = asset.kind;
      if (kindFilter.value === 'audio' && k !== 'audio' && k !== 'voice') return false;
      if (kindFilter.value === 'video' && k !== 'video' && k !== 'video_note') return false;
      if (kindFilter.value !== 'audio' && kindFilter.value !== 'video' && k !== kindFilter.value) {
        return false;
      }
    }
    return true;
  });

  const dir = sortDir.value === 'asc' ? 1 : -1;
  return [...filtered].sort((a, b) => {
    if (sortField.value === 'name') {
      return a.originalName.localeCompare(b.originalName) * dir;
    }
    if (sortField.value === 'size') {
      return (a.sizeBytes - b.sizeBytes) * dir;
    }
    const ta = Date.parse(a.updatedAt ?? a.createdAt) || 0;
    const tb = Date.parse(b.updatedAt ?? b.createdAt) || 0;
    return (ta - tb) * dir;
  });
});

const allVisibleSelected = computed(
  () =>
    visibleAssets.value.length > 0 &&
    visibleAssets.value.every((a) => selectedIds.value.includes(a.id)),
);

const totalBytes = computed(() => assets.value.reduce((sum, a) => sum + (a.sizeBytes || 0), 0));

const contextMenuItems = computed<MenuItem[]>(() => {
  const asset = contextTarget.value;
  const ready = asset ? isReady(asset) : false;
  return [
    { id: 'preview', label: t('media.preview'), disabled: !ready },
    { id: 'download', label: t('drive.download'), disabled: !ready },
    { id: 'info', label: t('drive.fileInfo') },
    { id: 'sep-1', label: '', kind: 'separator' },
    { id: 'rename', label: t('drive.renameFile') },
    { id: 'move', label: t('drive.moveFile') },
    { id: 'copy', label: t('drive.copyFile') },
    { id: 'sep-2', label: '', kind: 'separator' },
    { id: 'delete', label: t('drive.deleteSelected') },
  ];
});

function openAssetMenu(asset: MediaAsset, event?: MouseEvent): void {
  contextTarget.value = asset;
  assetMenuAnchor.value = null;
  assetMenuPoint.value = null;
  if (event?.type === 'contextmenu') {
    assetMenuPoint.value = { x: event.clientX, y: event.clientY };
  } else if (event?.currentTarget instanceof HTMLElement) {
    assetMenuAnchor.value = event.currentTarget;
  }
  assetMenuOpen.value = true;
}

const kindOptions = computed(() => [
  { value: 'all', label: t('drive.filterAll') },
  { value: 'document', label: t('drive.filterDocuments') },
  { value: 'image', label: t('drive.filterImages') },
  { value: 'video', label: t('drive.filterVideos') },
  { value: 'audio', label: t('drive.filterAudio') },
]);

const sortOptions = computed(() => [
  { value: 'date', label: t('drive.sortDate') },
  { value: 'name', label: t('drive.sortName') },
  { value: 'size', label: t('drive.sortSize') },
]);

async function loadFiles(): Promise<void> {
  listRequest?.abort();
  const request = new AbortController();
  listRequest = request;
  loading.value = true;
  error.value = '';
  try {
    if (!props.organizationId) {
      await operations.ensureOrganization();
    }
    if (request.signal.aborted) return;
    const orgId = activeOrgId.value;
    if (!orgId) {
      assets.value = [];
      return;
    }
    const res = await mediaApi.listAssets(orgId, { signal: request.signal });
    if (request.signal.aborted || orgId !== activeOrgId.value) return;
    assets.value = res.items ?? [];
    selectedIds.value = selectedIds.value.filter((id) =>
      assets.value.some((asset) => asset.id === id),
    );
  } catch (caught) {
    if (!request.signal.aborted) error.value = resolveErrorMessage(caught);
  } finally {
    if (listRequest === request) {
      loading.value = false;
      listRequest = null;
    }
  }
}

function toggleSelect(id: string, selected?: boolean): void {
  const shouldSelect = selected ?? !selectedIds.value.includes(id);
  selectedIds.value = shouldSelect
    ? Array.from(new Set([...selectedIds.value, id]))
    : selectedIds.value.filter((x) => x !== id);
}

function toggleSelectAll(selected?: boolean): void {
  const shouldSelect = selected ?? !allVisibleSelected.value;
  if (!shouldSelect) {
    const visibleSet = new Set(visibleAssets.value.map((a) => a.id));
    selectedIds.value = selectedIds.value.filter((id) => !visibleSet.has(id));
  } else {
    const next = new Set(selectedIds.value);
    for (const a of visibleAssets.value) next.add(a.id);
    selectedIds.value = Array.from(next);
  }
}

function openFolder(path: string): void {
  currentFolder.value = path;
  selectedIds.value = [];
}

function goUpFolder(): void {
  if (!currentFolder.value) return;
  const parts = currentFolder.value.split('/').filter(Boolean);
  parts.pop();
  currentFolder.value = parts.join('/');
  selectedIds.value = [];
}

function openNewFolderModal(): void {
  newFolderName.value = '';
  showNewFolderModal.value = true;
}

function handleCreateFolder(): void {
  const clean = newFolderName.value.trim().replace(/[/\\]+/g, '');
  if (!clean) return;
  const full = currentFolder.value ? `${currentFolder.value}/${clean}` : clean;
  if (!createdFolders.value.includes(full)) {
    createdFolders.value.push(full);
  }
  showNewFolderModal.value = false;
  toast.success(t('drive.folderCreated'));
}

function cancelActiveUpload(): void {
  retryFiles.value = [];
  uploadError.value = '';
  if (currentUploadHandle) {
    void operations.cancelUpload(currentUploadHandle.id);
  } else {
    uploadController?.abort();
  }
}

function retryUpload(): void {
  if (!retryFiles.value.length || saving.value) return;
  void handleFilesSelected([...retryFiles.value]);
}

async function handleFilesSelected(selected: File[]): Promise<void> {
  if (!selected.length) return;
  const orgId = activeOrgId.value;
  if (!orgId) return;

  uploadError.value = '';
  retryFiles.value = [];
  saving.value = true;
  uploadProgress.value = 0;
  let currentIndex = 0;
  const controller = new AbortController();
  uploadController = controller;
  const totalBytes = selected.reduce((sum, f) => sum + f.size, 0);
  const tracker = operations.registerUpload({
    organizationId: orgId,
    label:
      selected.length === 1 ? selected[0]!.name : `${selected[0]!.name} (+${selected.length - 1})`,
    total: totalBytes,
    abortController: controller,
  });
  currentUploadHandle = tracker;

  try {
    let completedBytes = 0;
    for (let i = 0; i < selected.length; i += 1) {
      currentIndex = i;
      if (controller.signal.aborted) {
        throw new DOMException('The operation was aborted.', 'AbortError');
      }
      const file = selected[i]!;
      const sha256 = await computeBlobSha256(file);
      if (controller.signal.aborted) {
        throw new DOMException('The operation was aborted.', 'AbortError');
      }
      const reserved = await mediaApi.reserveUpload(orgId, {
        kind: inferKind(file),
        name: file.name,
        mime: file.type || 'application/octet-stream',
        sizeBytes: file.size,
        sha256,
      });
      tracker.setMediaId(reserved.id);

      await mediaApi.uploadBinary(orgId, reserved.id, file, sha256, {
        signal: controller.signal,
        onProgress: (info) => {
          const loadedTotal = completedBytes + info.loaded;
          const pct =
            totalBytes > 0
              ? Math.min(100, Math.round((loadedTotal / totalBytes) * 100))
              : info.percent;
          uploadProgress.value = pct;
          tracker.updateProgress({
            loaded: loadedTotal,
            total: totalBytes,
            percent: pct,
            lengthComputable: totalBytes > 0,
          });
        },
      });

      const meta: Record<string, unknown> = {
        mimeType: file.type || 'application/octet-stream',
        sizeBytes: file.size,
        sha256,
      };
      if (currentFolder.value) {
        meta.folderPath = currentFolder.value;
      }
      const confirmed = await mediaApi.confirmUpload(orgId, reserved.id, meta);
      assets.value.unshift(confirmed);
      completedBytes += file.size;
    }

    tracker.markCompleted();
    toast.success(t('drive.uploadSuccess'));
  } catch (caught) {
    if (
      controller.signal.aborted ||
      (caught instanceof DOMException && caught.name === 'AbortError')
    ) {
      tracker.markCancelled();
      toast.info(t('workspace.uploadCancelled'));
    } else {
      const msg = resolveErrorMessage(caught);
      tracker.markFailed(msg);
      uploadError.value = msg;
      retryFiles.value = selected.slice(currentIndex);
      toast.error(msg);
    }
  } finally {
    if (uploadController === controller) {
      uploadController = null;
      currentUploadHandle = null;
    }
    saving.value = false;
    uploadProgress.value = null;
  }
}

function viewerAsset(asset: MediaAsset, org: string): ViewerFile {
  return {
    id: asset.id,
    name: asset.originalName,
    mime: asset.verifiedMime || asset.originalMime,
    sizeBytes: asset.sizeBytes,
    kind: isPlayableMedia(asset.kind) ? asset.kind : undefined,
    ...assetPlayback(org, asset.id),
    onStart: () => queueFolderMedia(asset.id),
  };
}

function openPreviewModal(asset: MediaAsset): void {
  const org = activeOrgId.value;
  viewer.open(
    viewerAsset(asset, org),
    visibleAssets.value
      .filter((entry) => entry.status === 'READY')
      .map((entry) => viewerAsset(entry, org)),
  );
}

function queueFolderMedia(selectedId: string): void {
  const org = activeOrgId.value;
  const items = visibleAssets.value.flatMap((asset) => {
    if (!isPlayableMedia(asset.kind) || asset.status !== 'READY') return [];
    return [
      {
        ...assetPlayback(org, asset.id),
        id: asset.id,
        kind: asset.kind,
        src: '',
        title: asset.originalName,
        durationHint: asset.durationSeconds ?? undefined,
      },
    ];
  });
  mediaController.setQueue(
    items,
    items.findIndex((item) => item.id === selectedId),
  );
}

async function downloadAsset(asset: MediaAsset): Promise<void> {
  try {
    const url = await mediaApi.getDownloadUrl(activeOrgId.value, asset.id);
    const link = document.createElement('a');
    link.href = url;
    link.download = asset.originalName;
    document.body.appendChild(link);
    link.click();
    link.remove();
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  }
}

function openInfoModal(asset: MediaAsset): void {
  infoAsset.value = asset;
  showInfoModal.value = true;
}

function openRenameModal(asset: MediaAsset): void {
  renamingAsset.value = asset;
  newFileName.value = asset.originalName;
  showRenameModal.value = true;
}

async function handleRenameFile(): Promise<void> {
  if (!renamingAsset.value || !newFileName.value.trim()) return;
  saving.value = true;
  try {
    const updated = await mediaApi.renameAsset(
      activeOrgId.value,
      renamingAsset.value.id,
      newFileName.value.trim(),
    );
    const idx = assets.value.findIndex((a) => a.id === updated.id);
    if (idx !== -1) assets.value[idx] = updated;
    showRenameModal.value = false;
    toast.success(t('drive.fileRenamed'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  } finally {
    saving.value = false;
  }
}

function openMoveModal(targets: MediaAsset[]): void {
  movingAssets.value = targets;
  targetMoveFolder.value = currentFolder.value;
  showMoveModal.value = true;
}

async function handleMoveFiles(): Promise<void> {
  if (movingAssets.value.length === 0) return;
  saving.value = true;
  try {
    const target = targetMoveFolder.value.trim().replace(/^\/+|\/+$/g, '');
    for (const asset of movingAssets.value) {
      const updated = await mediaApi.moveAsset(activeOrgId.value, asset.id, target);
      const idx = assets.value.findIndex((a) => a.id === updated.id);
      if (idx !== -1) assets.value[idx] = updated;
    }
    if (target && !createdFolders.value.includes(target)) {
      createdFolders.value.push(target);
    }
    showMoveModal.value = false;
    selectedIds.value = [];
    toast.success(t('drive.fileMoved'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  } finally {
    saving.value = false;
  }
}

async function handleCopyFile(asset: MediaAsset): Promise<void> {
  saving.value = true;
  try {
    const copied = await mediaApi.copyAsset(activeOrgId.value, asset.id, currentFolder.value);
    assets.value.unshift(copied);
    toast.success(t('drive.fileCopied'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  } finally {
    saving.value = false;
  }
}

function openDeleteModal(targets: MediaAsset[]): void {
  deletingAssets.value = targets;
  showDeleteModal.value = true;
}

async function handleDeleteFiles(): Promise<void> {
  if (deletingAssets.value.length === 0) return;
  saving.value = true;
  try {
    const ids = new Set(deletingAssets.value.map((a) => a.id));
    for (const asset of deletingAssets.value) {
      await workspaceApi.moveToTrash({
        entityType: 'media.asset',
        entityId: asset.id,
        organizationId: activeOrgId.value,
      });
    }
    assets.value = assets.value.filter((a) => !ids.has(a.id));
    selectedIds.value = selectedIds.value.filter((id) => !ids.has(id));
    showDeleteModal.value = false;
    toast.success(t('drive.fileDeleted'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  } finally {
    saving.value = false;
  }
}

function handleContextSelect(item: MenuItem): void {
  const asset = contextTarget.value;
  if (!asset) return;
  if (item.id === 'preview') openPreviewModal(asset);
  else if (item.id === 'download') void downloadAsset(asset);
  else if (item.id === 'info') openInfoModal(asset);
  else if (item.id === 'rename') openRenameModal(asset);
  else if (item.id === 'move') openMoveModal([asset]);
  else if (item.id === 'copy') void handleCopyFile(asset);
  else if (item.id === 'delete') openDeleteModal([asset]);
}

function bulkMoveSelected(): void {
  const targets = assets.value.filter((a) => selectedIds.value.includes(a.id));
  if (targets.length > 0) openMoveModal(targets);
}

function bulkDeleteSelected(): void {
  const targets = assets.value.filter((a) => selectedIds.value.includes(a.id));
  if (targets.length > 0) openDeleteModal(targets);
}

watch(activeOrgId, (_next, previous) => {
  viewer.close();
  if (previous && props.organizationId) mediaController.reset();
  assets.value = [];
  currentFolder.value = '';
  selectedIds.value = [];
  void loadFiles();
});

onBeforeUnmount(() => {
  viewer.close();
  listRequest?.abort();
});

onMounted(() => {
  if (window.matchMedia('(max-width: 599px)').matches) viewMode.value = 'grid';
  void loadFiles();
});
</script>

<template>
  <div
    class="cloud-drive"
    data-testid="universal-file-manager"
  >
    <header class="cloud-drive__header">
      <div>
        <h1 class="cloud-drive__title">{{ $t('drive.title') }}</h1>
        <p class="cloud-drive__subtitle">{{ $t('drive.subtitle') }}</p>
      </div>
      <div class="cloud-drive__header-actions">
        <div
          class="cloud-drive__view-switch"
          role="group"
          :aria-label="$t('drive.viewMode')"
        >
          <AppIconButton
            :label="$t('drive.viewList')"
            size="s"
            :variant="viewMode === 'list' ? 'secondary' : 'ghost'"
            :aria-pressed="viewMode === 'list'"
            data-testid="drive-view-list"
            @click="viewMode = 'list'"
          >
            <AppIcon
              name="reorder"
              :size="18"
            />
          </AppIconButton>
          <AppIconButton
            :label="$t('drive.viewGrid')"
            size="s"
            :variant="viewMode === 'grid' ? 'secondary' : 'ghost'"
            :aria-pressed="viewMode === 'grid'"
            data-testid="drive-view-grid"
            @click="viewMode = 'grid'"
          >
            <AppIcon
              name="grid"
              :size="18"
            />
          </AppIconButton>
        </div>
        <AppButton
          icon="folder-plus"
          :label="$t('drive.newFolder')"
          variant="secondary"
          size="s"
          data-testid="drive-new-folder-btn"
          @click="openNewFolderModal"
        />
        <RouterLink
          :to="{ name: 'trash' }"
          class="cloud-drive__trash-link"
        >
          {{ $t('drive.openTrash') }}
        </RouterLink>
      </div>
    </header>

    <!-- Summary bar -->
    <AppCard class="cloud-drive__summary-card">
      <div class="cloud-drive__quota-header">
        <span class="cloud-drive__quota-title">{{ $t('drive.storageSpace') }}</span>
        <span class="cloud-drive__quota-stats">
          {{ assets.length }} · {{ formatBytes(totalBytes) }}
        </span>
      </div>
    </AppCard>

    <!-- Drag & Drop Upload Zone -->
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

    <!-- Breadcrumbs + Search + Filter + Sort -->
    <div class="cloud-drive__toolbar">
      <nav
        class="cloud-drive__breadcrumbs"
        :aria-label="$t('drive.breadcrumbs')"
      >
        <button
          type="button"
          class="cloud-drive__crumb"
          :class="{ 'cloud-drive__crumb--active': !currentFolder }"
          @click="openFolder('')"
        >
          {{ $t('drive.rootFolder') }}
        </button>
        <template
          v-for="crumb in breadcrumbs"
          :key="crumb.path"
        >
          <span class="cloud-drive__crumb-sep">/</span>
          <button
            type="button"
            class="cloud-drive__crumb"
            :class="{ 'cloud-drive__crumb--active': currentFolder === crumb.path }"
            @click="openFolder(crumb.path)"
          >
            {{ crumb.name }}
          </button>
        </template>
      </nav>

      <div class="cloud-drive__controls">
        <div class="cloud-drive__search">
          <AppInput
            id="drive-search-input"
            v-model="searchQuery"
            type="search"
            :label="$t('drive.searchPlaceholder')"
            hide-label
            :placeholder="$t('drive.searchPlaceholder')"
            data-testid="drive-search-input"
          />
        </div>
        <div class="cloud-drive__filter">
          <AppDropdown
            v-model="kindFilter"
            :label="$t('drive.filterAll')"
            :options="kindOptions"
          />
        </div>
        <div class="cloud-drive__filter">
          <AppDropdown
            v-model="sortField"
            :label="$t('drive.sortBy')"
            :options="sortOptions"
          />
        </div>
        <AppButton
          :icon="sortDir === 'asc' ? 'arrow-up' : 'arrow-down'"
          :label="$t(sortDir === 'asc' ? 'drive.sortDescending' : 'drive.sortAscending')"
          class="cloud-drive__sort-dir"
          variant="secondary"
          size="s"
          @click="sortDir = sortDir === 'asc' ? 'desc' : 'asc'"
        />
      </div>
    </div>

    <!-- Bulk Selection Bar -->
    <div
      v-if="selectedIds.length > 0"
      class="cloud-drive__bulk-bar"
      data-testid="drive-bulk-bar"
    >
      <span>{{ $t('drive.selectedCount', { count: selectedIds.length }) }}</span>
      <div class="cloud-drive__btn-group">
        <AppButton
          icon="move-folder"
          :label="$t('drive.moveSelected')"
          variant="secondary"
          size="s"
          @click="bulkMoveSelected"
        />
        <AppButton
          icon="trash"
          :label="$t('drive.deleteSelected')"
          variant="danger"
          size="s"
          @click="bulkDeleteSelected"
        />
        <AppIconButton
          :label="$t('drive.clearSelection')"
          size="s"
          variant="ghost"
          @click="selectedIds = []"
        >
          <AppIcon
            name="close"
            :size="18"
          />
        </AppIconButton>
      </div>
    </div>

    <AppErrorState
      v-if="error"
      :message="error"
      :action-label="$t('common.retry')"
      @action="loadFiles"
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
      <table
        v-if="viewMode === 'list'"
        class="cloud-drive__table"
      >
        <thead>
          <tr>
            <th class="cloud-drive__check-col">
              <AppCheckbox
                id="drive-select-all"
                :label="$t('drive.fileName')"
                hide-label
                :model-value="allVisibleSelected"
                @update:model-value="toggleSelectAll"
              />
            </th>
            <th>{{ $t('drive.fileName') }}</th>
            <th class="cloud-drive__col-secondary">{{ $t('drive.fileSize') }}</th>
            <th class="cloud-drive__col-secondary">{{ $t('drive.status') }}</th>
            <th class="cloud-drive__col-secondary">{{ $t('drive.lastModified') }}</th>
            <th class="cloud-drive__align-right">{{ $t('admin.actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="currentFolder">
            <td class="cloud-drive__check-col" />
            <td class="cloud-drive__file-cell">
              <button
                v-tooltip="true"
                type="button"
                class="cloud-drive__folder-btn"
                :aria-label="$t('drive.parentFolder')"
                @click="goUpFolder"
              >
                <ArrowUp :size="18" />
              </button>
            </td>
            <td class="cloud-drive__col-secondary" />
            <td class="cloud-drive__col-secondary" />
            <td class="cloud-drive__col-secondary" />
            <td />
          </tr>
          <tr
            v-for="folder in childFolders"
            :key="`folder-${folder.path}`"
            class="cloud-drive__folder-row"
          >
            <td class="cloud-drive__check-col" />
            <td class="cloud-drive__file-cell">
              <button
                type="button"
                class="cloud-drive__folder-btn"
                @click="openFolder(folder.path)"
              >
                <FolderOpen :size="18" />
                {{ folder.name }}
              </button>
            </td>
            <td class="cloud-drive__col-secondary" />
            <td class="cloud-drive__col-secondary" />
            <td class="cloud-drive__col-secondary" />
            <td />
          </tr>
          <tr
            v-for="asset in visibleAssets"
            :key="asset.id"
            data-testid="drive-file-row"
            @contextmenu.prevent="openAssetMenu(asset, $event)"
          >
            <td class="cloud-drive__check-col">
              <AppCheckbox
                :id="`drive-select-${asset.id}`"
                :label="asset.originalName"
                hide-label
                :model-value="selectedIds.includes(asset.id)"
                @update:model-value="toggleSelect(asset.id, $event)"
              />
            </td>
            <td class="cloud-drive__file-cell">
              <div class="cloud-drive__file-cell-inner">
                <AppIcon
                  :name="kindIcon(asset.kind)"
                  :size="20"
                  class="cloud-drive__file-icon"
                />
                <div class="cloud-drive__file-meta">
                  <strong class="cloud-drive__file-name">{{ asset.originalName }}</strong>
                  <span class="cloud-drive__file-path">
                    {{ getAssetFolder(asset) ? `/${getAssetFolder(asset)}` : '/' }} ·
                    {{ asset.verifiedMime || asset.originalMime }}
                  </span>
                </div>
              </div>
            </td>
            <td class="cloud-drive__muted-cell cloud-drive__col-secondary">
              {{ formatBytes(asset.sizeBytes) }}
            </td>
            <td class="cloud-drive__col-secondary">
              <AppBadge
                variant="neutral"
                size="s"
              >
                {{ kindLabel(asset.kind) }}
              </AppBadge>
            </td>
            <td class="cloud-drive__muted-cell cloud-drive__col-secondary">
              {{ formatDateTime(asset.updatedAt ?? asset.createdAt) }}
            </td>
            <td class="cloud-drive__align-right">
              <div class="cloud-drive__btn-group">
                <AppIconButton
                  :label="$t('media.preview')"
                  size="s"
                  :disabled="!isReady(asset)"
                  @click="openPreviewModal(asset)"
                >
                  <AppIcon
                    name="eye"
                    :size="18"
                  />
                </AppIconButton>
                <AppIconButton
                  :label="$t('drive.download')"
                  class="cloud-drive__row-action"
                  size="s"
                  :disabled="!isReady(asset)"
                  @click="downloadAsset(asset)"
                >
                  <AppIcon
                    name="download"
                    :size="18"
                  />
                </AppIconButton>
                <AppIconButton
                  :label="$t('admin.actions')"
                  size="s"
                  @click.stop="openAssetMenu(asset, $event)"
                >
                  <AppIcon
                    name="more-horizontal"
                    :size="18"
                  />
                </AppIconButton>
              </div>
            </td>
          </tr>
        </tbody>
      </table>

      <div
        v-else
        class="cloud-drive__grid"
        data-testid="drive-file-grid"
      >
        <button
          v-if="currentFolder"
          type="button"
          class="cloud-drive__grid-folder"
          @click="goUpFolder"
        >
          <ArrowUp :size="18" />
          <span>{{ $t('drive.parentFolder') }}</span>
        </button>
        <button
          v-for="folder in childFolders"
          :key="`grid-folder-${folder.path}`"
          type="button"
          class="cloud-drive__grid-folder"
          @click="openFolder(folder.path)"
        >
          <FolderOpen :size="18" />
          <span>{{ folder.name }}</span>
        </button>
        <article
          v-for="asset in visibleAssets"
          :key="`grid-${asset.id}`"
          class="cloud-drive__grid-card"
          data-testid="drive-file-card"
          @contextmenu.prevent="openAssetMenu(asset, $event)"
        >
          <div class="cloud-drive__grid-card-top">
            <AppCheckbox
              :id="`drive-grid-select-${asset.id}`"
              :label="asset.originalName"
              hide-label
              :model-value="selectedIds.includes(asset.id)"
              @update:model-value="toggleSelect(asset.id, $event)"
            />
            <span class="cloud-drive__grid-icon">
              <AppIcon
                :name="kindIcon(asset.kind)"
                :size="28"
              />
            </span>
            <AppIconButton
              :label="$t('admin.actions')"
              size="s"
              @click.stop="openAssetMenu(asset, $event)"
            >
              <AppIcon
                name="more-horizontal"
                :size="18"
              />
            </AppIconButton>
          </div>
          <button
            type="button"
            class="cloud-drive__grid-open"
            :disabled="!isReady(asset)"
            :aria-label="`${$t('media.preview')} ${asset.originalName}`"
            @click="openPreviewModal(asset)"
          >
            <strong class="cloud-drive__file-name">{{ asset.originalName }}</strong>
            <span class="cloud-drive__file-path">
              {{ kindLabel(asset.kind) }} · {{ formatBytes(asset.sizeBytes) }}
            </span>
            <span class="cloud-drive__file-path">
              {{ formatDateTime(asset.updatedAt ?? asset.createdAt) }}
            </span>
          </button>
          <div class="cloud-drive__grid-card-actions">
            <AppIconButton
              :label="$t('drive.download')"
              size="s"
              :disabled="!isReady(asset)"
              @click="downloadAsset(asset)"
            >
              <AppIcon
                name="download"
                :size="18"
              />
            </AppIconButton>
            <AppIconButton
              :label="$t('drive.fileInfo')"
              size="s"
              @click="openInfoModal(asset)"
            >
              <AppIcon
                name="info"
                :size="18"
              />
            </AppIconButton>
          </div>
        </article>
      </div>
    </div>

    <AppEmptyState
      v-else
      :title="$t('drive.noFiles')"
      :description="$t('drive.subtitle')"
    />

    <!-- New Folder Modal -->
    <AppDialog
      v-model="showNewFolderModal"
      :title="$t('drive.newFolder')"
      size="s"
    >
      <form @submit.prevent="handleCreateFolder">
        <AppInput
          id="drive-new-folder-input"
          v-model="newFolderName"
          :label="$t('drive.folderName')"
          autofocus
        />
        <div class="cloud-drive__modal-actions">
          <AppButton
            variant="ghost"
            type="button"
            @click="showNewFolderModal = false"
          >
            {{ $t('common.cancel') }}
          </AppButton>
          <AppButton
            variant="primary"
            type="submit"
            :disabled="!newFolderName.trim()"
          >
            {{ $t('drive.createFolder') }}
          </AppButton>
        </div>
      </form>
    </AppDialog>

    <!-- Rename Modal -->
    <AppDialog
      v-model="showRenameModal"
      :title="$t('drive.renameFile')"
      size="s"
    >
      <form @submit.prevent="handleRenameFile">
        <AppInput
          id="drive-rename-input"
          v-model="newFileName"
          :label="$t('drive.fileName')"
          autofocus
        />
        <div class="cloud-drive__modal-actions">
          <AppButton
            variant="ghost"
            type="button"
            @click="showRenameModal = false"
          >
            {{ $t('common.cancel') }}
          </AppButton>
          <AppButton
            variant="primary"
            type="submit"
            :disabled="saving || !newFileName.trim()"
          >
            {{ $t('common.save') }}
          </AppButton>
        </div>
      </form>
    </AppDialog>

    <!-- Move Modal -->
    <AppDialog
      v-model="showMoveModal"
      :title="$t('drive.moveFile')"
      size="s"
    >
      <form @submit.prevent="handleMoveFiles">
        <AppInput
          id="drive-move-folder-input"
          v-model="targetMoveFolder"
          :label="$t('drive.folderPath')"
          placeholder="docs/archive"
          autofocus
        />
        <div class="cloud-drive__modal-actions">
          <AppButton
            variant="ghost"
            type="button"
            @click="showMoveModal = false"
          >
            {{ $t('common.cancel') }}
          </AppButton>
          <AppButton
            variant="primary"
            type="submit"
            :disabled="saving"
          >
            {{ $t('common.save') }}
          </AppButton>
        </div>
      </form>
    </AppDialog>

    <!-- File Info Modal -->
    <AppDialog
      v-model="showInfoModal"
      :title="$t('drive.fileInfo')"
      size="m"
    >
      <dl
        v-if="infoAsset"
        class="cloud-drive__info-list"
      >
        <div class="cloud-drive__info-row">
          <dt>{{ $t('drive.fileName') }}</dt>
          <dd>{{ infoAsset.originalName }}</dd>
        </div>
        <div class="cloud-drive__info-row">
          <dt>{{ $t('drive.mimeType') }}</dt>
          <dd>{{ infoAsset.verifiedMime || infoAsset.originalMime }}</dd>
        </div>
        <div class="cloud-drive__info-row">
          <dt>{{ $t('drive.fileSize') }}</dt>
          <dd>{{ formatBytes(infoAsset.sizeBytes) }}</dd>
        </div>
        <div class="cloud-drive__info-row">
          <dt>{{ $t('drive.folderPath') }}</dt>
          <dd>{{ getAssetFolder(infoAsset) ? `/${getAssetFolder(infoAsset)}` : '/' }}</dd>
        </div>
        <div class="cloud-drive__info-row">
          <dt>{{ $t('drive.status') }}</dt>
          <dd>{{ infoAsset.status }}</dd>
        </div>
        <div
          v-if="infoAsset.width && infoAsset.height"
          class="cloud-drive__info-row"
        >
          <dt>{{ $t('drive.dimensions') }}</dt>
          <dd>{{ infoAsset.width }} × {{ infoAsset.height }}</dd>
        </div>
        <div
          v-if="infoAsset.durationSeconds"
          class="cloud-drive__info-row"
        >
          <dt>{{ $t('drive.duration') }}</dt>
          <dd>{{ infoAsset.durationSeconds.toFixed(1) }}s</dd>
        </div>
        <div class="cloud-drive__info-row">
          <dt>{{ $t('drive.sha256') }}</dt>
          <dd class="cloud-drive__mono">{{ infoAsset.sha256 }}</dd>
        </div>
        <div class="cloud-drive__info-row">
          <dt>{{ $t('drive.createdAt') }}</dt>
          <dd>{{ formatDateTime(infoAsset.createdAt) }}</dd>
        </div>
      </dl>
    </AppDialog>

    <!-- Delete Confirmation Modal -->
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

.cloud-drive__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: var(--space-12);
}

.cloud-drive__header-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}

.cloud-drive__view-switch {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
}

.cloud-drive__trash-link {
  color: var(--accent-text);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  text-decoration: none;
}

.cloud-drive__title {
  font-size: var(--type-h1-size);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
  color: var(--text-1);
}

.cloud-drive__subtitle {
  margin-top: var(--space-4);
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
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

.cloud-drive__toolbar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-12);
}

.cloud-drive__breadcrumbs {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.cloud-drive__crumb {
  padding: var(--space-4) var(--space-8);
  border-radius: var(--radius-control-s);
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.cloud-drive__crumb--active {
  color: var(--text-1);
  background: var(--surface-2);
  font-weight: var(--type-body-small-emphasis-weight);
}

.cloud-drive__crumb-sep {
  color: var(--text-2);
}

.cloud-drive__controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  width: 100%;
}

.cloud-drive__search {
  flex: 1 1 14rem;
  min-width: 0;
}

.cloud-drive__filter {
  flex: 1 1 6rem;
  min-width: 0;
}

.cloud-drive__sort-dir {
  flex: 0 0 auto;
}

@media (max-width: 767px) {
  .cloud-drive__search {
    flex-basis: 100%;
  }
  .cloud-drive__table {
    table-layout: fixed;
  }
  .cloud-drive__table th,
  .cloud-drive__table td {
    padding: var(--space-8);
  }
  .cloud-drive__check-col {
    width: 48px;
  }
  .cloud-drive__align-right {
    width: 84px;
  }
  .cloud-drive__col-secondary,
  .cloud-drive__row-action {
    display: none;
  }
}

.cloud-drive__bulk-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  border: 1px solid var(--accent);
  background: var(--accent-soft);
}

.cloud-drive__table-wrapper {
  overflow-x: auto;
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--card);
}

.cloud-drive__table {
  width: 100%;
  border-collapse: collapse;
}

.cloud-drive__table th,
.cloud-drive__table td {
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  text-align: left;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.cloud-drive__check-col {
  width: 36px;
}

.cloud-drive__folder-btn {
  display: inline-flex;
  align-items: center;
  gap: var(--space-6);
  color: var(--text-1);
  font-weight: var(--type-body-small-emphasis-weight);
}

.cloud-drive__file-cell {
  min-width: 0;
}

.cloud-drive__file-cell-inner {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}

.cloud-drive__file-icon {
  flex: none;
}

.cloud-drive__file-meta {
  min-width: 0;
  overflow-wrap: anywhere;
  display: flex;
  flex-direction: column;
}

.cloud-drive__file-name {
  color: var(--text-1);
}

.cloud-drive__file-path,
.cloud-drive__muted-cell {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}

.cloud-drive__align-right {
  text-align: right;
}

.cloud-drive__btn-group {
  display: inline-flex;
  flex-wrap: wrap;
  gap: var(--space-6);
  justify-content: flex-end;
}

.cloud-drive__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 180px), 1fr));
  gap: var(--space-12);
  padding: var(--space-12);
}

.cloud-drive__grid-folder {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-height: 88px;
  padding: var(--space-12);
  text-align: left;
  color: var(--text-1);
  background: var(--surface);
  border: 1px dashed var(--border-strong);
  border-radius: var(--radius-control-m);
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
  overflow-wrap: anywhere;
}

.cloud-drive__grid-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  min-width: 0;
  padding: var(--space-10);
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
}

.cloud-drive__grid-card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-6);
}

.cloud-drive__grid-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  border-radius: var(--radius-control-s);
  background: var(--surface-2);
  color: var(--accent-text);
}

.cloud-drive__grid-open {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-2);
  min-width: 0;
  padding: 0;
  text-align: left;
}

.cloud-drive__grid-open .cloud-drive__file-name {
  overflow-wrap: anywhere;
}

.cloud-drive__grid-card-actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-4);
  margin-top: auto;
}

@media (max-width: 767px) {
  .cloud-drive__grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    padding: var(--space-8);
  }
}

@media (max-width: 400px) {
  .cloud-drive__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.cloud-drive__modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-8);
  margin-top: var(--space-16);
}

.cloud-drive__info-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.cloud-drive__info-row {
  display: flex;
  justify-content: space-between;
  gap: var(--space-12);
  border-bottom: 1px solid var(--border);
  padding-bottom: var(--space-6);
}

.cloud-drive__info-row dt {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.cloud-drive__info-row dd {
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  word-break: break-all;
}

.cloud-drive__mono {
  font-family: var(--font-mono);
}
</style>
