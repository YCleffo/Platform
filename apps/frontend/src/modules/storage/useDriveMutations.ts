import { computed, ref, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { downloadFromUrl } from '@/shared/browser/download';
import { didPreviewFail, driveFolderPath, getAssetFolder, isReady } from './driveModel';

export interface DriveMutationsContext {
  activeOrgId: () => string;
  isCurrentAsset: (asset: MediaAsset) => boolean;
  currentFolder: Ref<string>;
  saving: Ref<boolean>;
  changed: (deletedId?: string) => void;
  goUp: () => void;
  clearSelection: () => void;
  removeSelection: (ids: ReadonlySet<string>) => void;
}

export function useDriveMutations(context: DriveMutationsContext) {
  const { t } = useI18n();
  const toast = useToast();

  const showNewFolderModal = ref(false);
  const newFolderName = ref('');
  const showDeleteFolderModal = ref(false);

  const renamingAsset = ref<MediaAsset | null>(null);
  const newFileName = ref('');
  const showRenameModal = ref(false);

  const movingAssets = ref<MediaAsset[]>([]);
  const targetMoveFolder = ref('');
  const showMoveModal = ref(false);
  const targetFolder = computed(() => driveFolderPath(targetMoveFolder.value));
  const pendingMoves = computed(() =>
    movingAssets.value.filter((asset) => getAssetFolder(asset) !== targetFolder.value),
  );
  const canMove = computed(() => pendingMoves.value.length > 0);

  const deletingAssets = ref<MediaAsset[]>([]);
  const showDeleteModal = ref(false);
  let revision = 0;

  function requestScope() {
    const started = revision;
    const orgId = context.activeOrgId();
    return { orgId, current: () => revision === started && context.activeOrgId() === orgId };
  }

  async function save(
    success: string,
    action: (scope: ReturnType<typeof requestScope>) => Promise<void>,
  ): Promise<void> {
    const scope = requestScope();
    if (!scope.orgId || context.saving.value) return;
    context.saving.value = true;
    try {
      await action(scope);
      if (scope.current()) toast.success(t(success));
    } catch (caught) {
      if (scope.current()) toast.error(resolveErrorMessage(caught));
    } finally {
      if (scope.current()) context.saving.value = false;
    }
  }

  function reset(): void {
    revision++;
    context.saving.value = false;
    showNewFolderModal.value = false;
    showDeleteFolderModal.value = false;
    newFolderName.value = '';
    showRenameModal.value = false;
    showMoveModal.value = false;
    showDeleteModal.value = false;
    renamingAsset.value = null;
    newFileName.value = '';
    movingAssets.value = [];
    targetMoveFolder.value = '';
    deletingAssets.value = [];
  }

  function openNewFolderModal(): void {
    newFolderName.value = '';
    showNewFolderModal.value = true;
  }

  async function handleCreateFolder(name: string): Promise<void> {
    if (!name || name === '.' || name === '..' || /[/\\]/.test(name) || name.includes('\0')) {
      toast.error(t('drive.invalidFolderName'));
      return;
    }
    const parent = context.currentFolder.value;
    const path = parent ? `${parent}/${name}` : name;
    if ([...path].length > 500) {
      toast.error(t('drive.invalidFolderPath'));
      return;
    }
    await save('drive.folderCreated', async ({ orgId, current }) => {
      await mediaApi.createFolder(orgId, path);
      if (!current()) return;
      showNewFolderModal.value = false;
      context.changed();
    });
  }

  async function handleDeleteFolder(): Promise<void> {
    const path = context.currentFolder.value;
    if (!path || !showDeleteFolderModal.value) return;
    await save('drive.folderDeleted', async ({ orgId, current }) => {
      await mediaApi.deleteFolder(orgId, path);
      if (!current()) return;
      showDeleteFolderModal.value = false;
      if (context.currentFolder.value === path) context.goUp();
    });
  }

  async function downloadAsset(asset: MediaAsset): Promise<void> {
    const scope = requestScope();
    if (!scope.orgId) return;
    try {
      const url = await mediaApi.getDownloadUrl(scope.orgId, asset.id);
      if (!scope.current()) return;
      downloadFromUrl(url, asset.originalName);
    } catch (caught) {
      if (scope.current()) toast.error(resolveErrorMessage(caught));
    }
  }

  function openRenameModal(asset: MediaAsset): void {
    renamingAsset.value = asset;
    newFileName.value = asset.originalName;
    showRenameModal.value = true;
  }

  async function handleRenameFile(name: string): Promise<void> {
    const asset = renamingAsset.value;
    if (!asset) return;
    await save('drive.fileRenamed', async ({ orgId, current }) => {
      await mediaApi.renameAsset(orgId, asset.id, name);
      if (!current()) return;
      context.changed();
      showRenameModal.value = false;
    });
  }

  function openMoveModal(targets: MediaAsset[]): void {
    movingAssets.value = targets;
    targetMoveFolder.value =
      targets.length === 1 ? getAssetFolder(targets[0]!) : context.currentFolder.value;
    showMoveModal.value = true;
  }

  async function handleMoveFiles(): Promise<void> {
    const assets = pendingMoves.value;
    if (!assets.length || !showMoveModal.value) return;
    const target = targetFolder.value;
    await save('drive.fileMoved', async ({ orgId, current }) => {
      for (const asset of assets) {
        await mediaApi.moveAsset(orgId, asset.id, target);
        if (!current()) return;
        context.changed();
        movingAssets.value = movingAssets.value.filter(({ id }) => id !== asset.id);
        context.removeSelection(new Set([asset.id]));
      }
      showMoveModal.value = false;
      context.clearSelection();
    });
  }

  async function handleCopyFile(asset: MediaAsset): Promise<void> {
    await save('drive.fileCopied', async ({ orgId, current }) => {
      await mediaApi.copyAsset(orgId, asset.id, context.currentFolder.value);
      if (current()) context.changed();
    });
  }

  function canReprocess(asset: MediaAsset): boolean {
    return (
      isReady(asset) &&
      didPreviewFail(asset) &&
      ['image', 'audio', 'voice', 'video', 'video_note'].includes(asset.kind) &&
      !context.saving.value &&
      context.isCurrentAsset(asset)
    );
  }

  async function handleReprocess(asset: MediaAsset): Promise<void> {
    // Mobile selections can arrive after a list refresh or an organization change.
    if (!canReprocess(asset)) return;
    await save('drive.reprocessRequested', async ({ orgId, current }) => {
      await mediaApi.reprocessAsset(orgId, asset.id);
      if (current()) context.changed();
    });
  }

  function openDeleteModal(targets: MediaAsset[]): void {
    deletingAssets.value = targets;
    showDeleteModal.value = true;
  }

  async function handleDeleteFiles(): Promise<void> {
    const assets = deletingAssets.value;
    if (!assets.length) return;
    await save('drive.fileDeleted', async ({ orgId, current }) => {
      for (const asset of assets) {
        await workspaceApi.moveToTrash({
          entityType: 'media.asset',
          entityId: asset.id,
          organizationId: orgId,
        });
        if (!current()) return;
        const ids = new Set([asset.id]);
        context.changed(asset.id);
        context.removeSelection(ids);
        deletingAssets.value = deletingAssets.value.filter(({ id }) => id !== asset.id);
      }
      showDeleteModal.value = false;
    });
  }

  return {
    showNewFolderModal,
    newFolderName,
    openNewFolderModal,
    handleCreateFolder,
    showDeleteFolderModal,
    handleDeleteFolder,
    renamingAsset,
    newFileName,
    showRenameModal,
    openRenameModal,
    handleRenameFile,
    movingAssets,
    canMove,
    targetMoveFolder,
    showMoveModal,
    openMoveModal,
    handleMoveFiles,
    deletingAssets,
    showDeleteModal,
    openDeleteModal,
    handleDeleteFiles,
    downloadAsset,
    handleCopyFile,
    canReprocess,
    handleReprocess,
    reset,
  };
}
