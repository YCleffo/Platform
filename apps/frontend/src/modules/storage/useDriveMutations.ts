import { ref, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { downloadFromUrl } from '@/shared/browser/download';

export interface DriveMutationsContext {
  activeOrgId: () => string;
  currentFolder: Ref<string>;
  saving: Ref<boolean>;
  applyAsset: (asset: MediaAsset) => void;
  prependAsset: (asset: MediaAsset) => void;
  removeAssets: (ids: ReadonlySet<string>) => void;
  addCreatedFolder: (folder: string) => void;
  clearSelection: () => void;
  removeSelection: (ids: ReadonlySet<string>) => void;
}

export function useDriveMutations(context: DriveMutationsContext) {
  const { t } = useI18n();
  const toast = useToast();

  const renamingAsset = ref<MediaAsset | null>(null);
  const newFileName = ref('');
  const showRenameModal = ref(false);

  const movingAssets = ref<MediaAsset[]>([]);
  const targetMoveFolder = ref('');
  const showMoveModal = ref(false);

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
    showRenameModal.value = false;
    showMoveModal.value = false;
    showDeleteModal.value = false;
    renamingAsset.value = null;
    newFileName.value = '';
    movingAssets.value = [];
    targetMoveFolder.value = '';
    deletingAssets.value = [];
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
      const updated = await mediaApi.renameAsset(orgId, asset.id, name);
      if (!current()) return;
      context.applyAsset(updated);
      showRenameModal.value = false;
    });
  }

  function openMoveModal(targets: MediaAsset[]): void {
    movingAssets.value = targets;
    targetMoveFolder.value = context.currentFolder.value;
    showMoveModal.value = true;
  }

  async function handleMoveFiles(): Promise<void> {
    const assets = movingAssets.value;
    if (!assets.length) return;
    const target = targetMoveFolder.value.trim().replace(/^\/+|\/+$/g, '');
    await save('drive.fileMoved', async ({ orgId, current }) => {
      for (const asset of assets) {
        const updated = await mediaApi.moveAsset(orgId, asset.id, target);
        if (!current()) return;
        context.applyAsset(updated);
        movingAssets.value = movingAssets.value.filter(({ id }) => id !== asset.id);
        context.removeSelection(new Set([asset.id]));
        if (target) context.addCreatedFolder(target);
      }
      showMoveModal.value = false;
      context.clearSelection();
    });
  }

  async function handleCopyFile(asset: MediaAsset): Promise<void> {
    await save('drive.fileCopied', async ({ orgId, current }) => {
      const copied = await mediaApi.copyAsset(orgId, asset.id, context.currentFolder.value);
      if (current()) context.prependAsset(copied);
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
        context.removeAssets(ids);
        context.removeSelection(ids);
        deletingAssets.value = deletingAssets.value.filter(({ id }) => id !== asset.id);
      }
      showDeleteModal.value = false;
    });
  }

  return {
    renamingAsset,
    newFileName,
    showRenameModal,
    openRenameModal,
    handleRenameFile,
    movingAssets,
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
    reset,
  };
}
