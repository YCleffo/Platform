import { ref, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';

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

  async function downloadAsset(asset: MediaAsset): Promise<void> {
    try {
      const url = await mediaApi.getDownloadUrl(context.activeOrgId(), asset.id);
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

  function openRenameModal(asset: MediaAsset): void {
    renamingAsset.value = asset;
    newFileName.value = asset.originalName;
    showRenameModal.value = true;
  }

  async function handleRenameFile(): Promise<void> {
    if (!renamingAsset.value || !newFileName.value.trim()) return;
    context.saving.value = true;
    const orgId = context.activeOrgId();
    try {
      const updated = await mediaApi.renameAsset(
        orgId,
        renamingAsset.value.id,
        newFileName.value.trim(),
      );
      if (context.activeOrgId() === orgId) {
        context.applyAsset(updated);
        showRenameModal.value = false;
      }
      toast.success(t('drive.fileRenamed'));
    } catch (caught) {
      toast.error(resolveErrorMessage(caught));
    } finally {
      context.saving.value = false;
    }
  }

  function openMoveModal(targets: MediaAsset[]): void {
    movingAssets.value = targets;
    targetMoveFolder.value = context.currentFolder.value;
    showMoveModal.value = true;
  }

  async function handleMoveFiles(): Promise<void> {
    if (movingAssets.value.length === 0) return;
    context.saving.value = true;
    const orgId = context.activeOrgId();
    try {
      const target = targetMoveFolder.value.trim().replace(/^\/+|\/+$/g, '');
      for (const asset of movingAssets.value) {
        const updated = await mediaApi.moveAsset(orgId, asset.id, target);
        if (context.activeOrgId() === orgId) {
          context.applyAsset(updated);
        }
      }
      if (context.activeOrgId() === orgId) {
        if (target) context.addCreatedFolder(target);
        showMoveModal.value = false;
        context.clearSelection();
      }
      toast.success(t('drive.fileMoved'));
    } catch (caught) {
      toast.error(resolveErrorMessage(caught));
    } finally {
      context.saving.value = false;
    }
  }

  async function handleCopyFile(asset: MediaAsset): Promise<void> {
    context.saving.value = true;
    const orgId = context.activeOrgId();
    try {
      const copied = await mediaApi.copyAsset(orgId, asset.id, context.currentFolder.value);
      if (context.activeOrgId() === orgId) {
        context.prependAsset(copied);
      }
      toast.success(t('drive.fileCopied'));
    } catch (caught) {
      toast.error(resolveErrorMessage(caught));
    } finally {
      context.saving.value = false;
    }
  }

  function openDeleteModal(targets: MediaAsset[]): void {
    deletingAssets.value = targets;
    showDeleteModal.value = true;
  }

  async function handleDeleteFiles(): Promise<void> {
    if (deletingAssets.value.length === 0) return;
    context.saving.value = true;
    const orgId = context.activeOrgId();
    try {
      const ids = new Set(deletingAssets.value.map((asset) => asset.id));
      for (const asset of deletingAssets.value) {
        await workspaceApi.moveToTrash({
          entityType: 'media.asset',
          entityId: asset.id,
          organizationId: orgId,
        });
      }
      if (context.activeOrgId() === orgId) {
        context.removeAssets(ids);
        context.removeSelection(ids);
        showDeleteModal.value = false;
      }
      toast.success(t('drive.fileDeleted'));
    } catch (caught) {
      toast.error(resolveErrorMessage(caught));
    } finally {
      context.saving.value = false;
    }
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
  };
}
