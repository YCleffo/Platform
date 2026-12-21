import { computed, ref, shallowRef, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
import { ApiResponseError, SupersededOperationError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import {
  useOperationsCenter,
  type UploadTrackerHandle,
} from '@/modules/workspace/useOperationsCenter';
import { inferMediaKind } from './driveModel';

export interface DriveUploadsContext {
  activeOrgId: () => string;
  currentFolder: Ref<string>;
  saving: Ref<boolean>;
  addAsset: (asset: MediaAsset, file: File) => void;
}

export function useDriveUploads(context: DriveUploadsContext) {
  const { t, n } = useI18n();
  const toast = useToast();
  const operations = useOperationsCenter();

  const uploadError = ref('');
  const retryFiles = ref<File[]>([]);
  const uploadFiles = shallowRef<File[]>([]);
  let retryFolder = '';
  let uploadController: AbortController | null = null;
  const currentUpload = shallowRef<UploadTrackerHandle | null>(null);
  const uploadProgress = computed(() => currentUpload.value?.percent ?? null);

  function cancelActiveUpload(): void {
    retryFiles.value = [];
    uploadFiles.value = [];
    uploadError.value = '';
    if (currentUpload.value) {
      currentUpload.value.cancel();
    } else {
      uploadController?.abort();
    }
  }

  function retryUpload(): void {
    if (!retryFiles.value.length || context.saving.value) return;
    void handleFilesSelected([...retryFiles.value], retryFolder);
  }

  async function handleFilesSelected(
    selected: File[],
    folderPath = context.currentFolder.value,
  ): Promise<void> {
    if (!selected.length || context.saving.value) return;
    const orgId = context.activeOrgId();
    if (!orgId) return;

    uploadError.value = '';
    retryFiles.value = [];
    uploadFiles.value = selected;
    context.saving.value = true;
    let currentIndex = 0;
    const controller = new AbortController();
    uploadController = controller;
    const totalBytes = selected.reduce((sum, file) => sum + file.size, 0);
    const tracker = operations.registerUpload({
      organizationId: orgId,
      label:
        selected.length === 1
          ? selected[0]!.name
          : `${selected[0]!.name} (+${selected.length - 1})`,
      total: totalBytes,
      abortController: controller,
    });
    currentUpload.value = tracker;

    try {
      let completedBytes = 0;
      for (let i = 0; i < selected.length; i += 1) {
        currentIndex = i;
        controller.signal.throwIfAborted();
        const file = selected[i]!;
        const { asset } = await mediaApi.uploadAsset(
          orgId,
          file,
          { kind: inferMediaKind(file), name: file.name, filePlacement: { folderPath } },
          {
            signal: controller.signal,
            onProgress: (info) =>
              tracker.updateProgress({
                loaded: completedBytes + info.loaded,
                total: totalBytes,
                lengthComputable: totalBytes > 0,
              }),
          },
        );
        controller.signal.throwIfAborted();
        if (context.activeOrgId() !== orgId) throw new SupersededOperationError();
        if (!asset) throw new ApiResponseError('/media/confirm');
        context.addAsset(asset, file);
        completedBytes += file.size;
      }

      tracker.markCompleted();
      toast.success(
        selected.length === 1
          ? t('drive.uploadSuccess')
          : t('drive.uploadBatchSuccess', { count: n(selected.length) }),
      );
    } catch (caught) {
      if (
        controller.signal.aborted ||
        caught instanceof SupersededOperationError ||
        (caught instanceof DOMException && caught.name === 'AbortError')
      ) {
        tracker.markCancelled();
        if (uploadController === controller && !(caught instanceof SupersededOperationError)) {
          toast.info(t('workspace.uploadCancelled'));
        }
      } else {
        const msg = resolveErrorMessage(caught);
        tracker.markFailed(msg);
        uploadError.value = msg;
        retryFiles.value = selected.slice(currentIndex);
        retryFolder = folderPath;
        toast.error(msg);
      }
    } finally {
      if (uploadController === controller) {
        uploadController = null;
        currentUpload.value = null;
        uploadFiles.value = retryFiles.value;
        context.saving.value = false;
      }
    }
  }

  function dispose(): void {
    retryFiles.value = [];
    uploadFiles.value = [];
    uploadError.value = '';
    if (uploadController) {
      uploadController.abort();
      uploadController = null;
      currentUpload.value = null;
      context.saving.value = false;
    }
  }

  return {
    uploading: computed(() => currentUpload.value !== null),
    uploadProgress,
    uploadError,
    uploadFiles,
    retryFiles,
    cancelActiveUpload,
    retryUpload,
    handleFilesSelected,
    dispose,
  };
}
