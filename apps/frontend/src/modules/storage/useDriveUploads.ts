import { ref, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { computeBlobSha256, mediaApi, type MediaAsset } from '@/shared/api/mediaApi';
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
  addAsset: (asset: MediaAsset) => void;
}

export function useDriveUploads(context: DriveUploadsContext) {
  const { t } = useI18n();
  const toast = useToast();
  const operations = useOperationsCenter();

  const uploadProgress = ref<number | null>(null);
  const uploadError = ref('');
  const retryFiles = ref<File[]>([]);
  let uploadController: AbortController | null = null;
  let currentUploadHandle: UploadTrackerHandle | null = null;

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
    if (!retryFiles.value.length || context.saving.value) return;
    void handleFilesSelected([...retryFiles.value]);
  }

  async function handleFilesSelected(selected: File[]): Promise<void> {
    if (!selected.length) return;
    const orgId = context.activeOrgId();
    if (!orgId) return;

    uploadError.value = '';
    retryFiles.value = [];
    context.saving.value = true;
    uploadProgress.value = 0;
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
          kind: inferMediaKind(file),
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
        if (context.currentFolder.value) {
          meta.folderPath = context.currentFolder.value;
        }
        const confirmed = await mediaApi.confirmUpload(orgId, reserved.id, meta);
        context.addAsset(confirmed);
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
      context.saving.value = false;
      uploadProgress.value = null;
    }
  }

  function dispose(): void {
    retryFiles.value = [];
    uploadError.value = '';
    uploadProgress.value = null;
    uploadController?.abort();
  }

  return {
    uploadProgress,
    uploadError,
    retryFiles,
    cancelActiveUpload,
    retryUpload,
    handleFilesSelected,
    dispose,
  };
}
