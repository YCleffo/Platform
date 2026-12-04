<script setup lang="ts">
import { onScopeDispose, ref, shallowRef, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import { blobPlayback, isPlayableMedia } from '@/shared/media/assetPlayback';
import {
  downloadViewerFile,
  fileCapability,
  useFileViewer,
  type ViewerFile,
} from '@/shared/media/fileViewer';
import { homeworkApi, type HomeworkFile } from './api';
import { useHomeworkMutation } from './resources';
import { educationFileAccept, educationFileLimit, type TransferProgress } from '../fileTransfer';
import { useEducationError } from '../resources';
import { useEducationI18n } from '../i18n';
import {
  useOperationsCenter,
  type UploadTrackerHandle,
} from '@/modules/workspace/useOperationsCenter';
const props = defineProps<{
  organizationId: string;
  assignmentId: string;
  files: HomeworkFile[];
  editable?: boolean;
  disabled?: boolean;
  student?: boolean;
  title: string;
}>();
const emit = defineEmits<{ changed: [] }>();
const { t } = useEducationI18n();
const issue = useEducationError();
const operations = useOperationsCenter();
const { busy, error, uncertain, run } = useHomeworkMutation(
  () => props.organizationId,
  () => props.assignmentId,
);
const validation = ref('');
const progress = shallowRef<TransferProgress | null>(null);
const downloading = ref<string | null>(null);
const downloadError = shallowRef<unknown>(null);
const viewer = useFileViewer();
let uploadController: AbortController | null = null;
let uploadHandle: UploadTrackerHandle | null = null;
let downloadController: AbortController | null = null;

function clearTransfers(): void {
  if (uploadHandle) {
    void operations.cancelUpload(uploadHandle.id);
    uploadHandle = null;
  } else {
    uploadController?.abort();
  }
  downloadController?.abort();
  uploadController = null;
  downloadController = null;
  progress.value = null;
  downloading.value = null;
  validation.value = '';
  downloadError.value = null;
  viewer.close();
}

function downloadSource(org: string, file: HomeworkFile) {
  return blobPlayback((signal) => homeworkApi.download(org, file.id, signal));
}

function previewFile(file: HomeworkFile): void {
  if (busy.value || downloadController) return;
  const org = props.organizationId;
  const descriptor = (item: HomeworkFile): ViewerFile => ({
    ...item,
    trackKey: JSON.stringify([org, 'homework', item.id]),
    resolveSource: isPlayableMedia(fileCapability(item))
      ? downloadSource(org, item)
      : homeworkApi.previewSource(org, item),
    download: (signal) =>
      downloadViewerFile({ ...item, resolveSource: downloadSource(org, item) }, signal),
  });
  viewer.open(descriptor(file), props.files.map(descriptor));
}

function cancelHomeworkUpload(): void {
  if (uploadHandle) {
    void operations.cancelUpload(uploadHandle.id);
  } else {
    uploadController?.abort();
  }
}

watch(
  [
    () => props.organizationId,
    () => props.assignmentId,
    () => props.student,
    coreAdminSessionEpoch,
  ],
  clearTransfers,
  { flush: 'sync' },
);
onScopeDispose(clearTransfers);

async function onFilesSelected(files: File[]): Promise<void> {
  const file = files[0];
  validation.value = '';
  if (!file || busy.value || uncertain.value || props.disabled) return;
  if (
    !file.size ||
    file.size > educationFileLimit ||
    (fileCapability({ name: file.name, mime: file.type }) === 'unsupported' &&
      fileCapability({ name: file.name }) === 'unsupported')
  ) {
    validation.value = t('education.homeworkFileHint');
    return;
  }
  const request = new AbortController();
  uploadController = request;
  const tracker = operations.registerUpload({
    organizationId: props.organizationId,
    label: file.name,
    total: file.size,
    abortController: request,
  });
  uploadHandle = tracker;
  downloadError.value = null;
  progress.value = { loaded: 0, total: file.size, phase: 'hashing' };
  try {
    await run(
      async () => {
        try {
          await homeworkApi.upload(props.organizationId, props.assignmentId, file, props.student, {
            signal: request.signal,
            progress: (value) => {
              if (uploadController === request && !request.signal.aborted) {
                progress.value = value;
                tracker.updateProgress({
                  loaded: value.loaded,
                  total: value.total,
                  lengthComputable: value.total > 0,
                  percent: value.total > 0 ? Math.round((value.loaded / value.total) * 100) : null,
                });
              }
            },
          });
        } catch (failure) {
          if (!request.signal.aborted) throw failure;
        }
        return !request.signal.aborted;
      },
      (uploaded) => {
        if (uploaded) {
          tracker.markCompleted();
          emit('changed');
        } else {
          tracker.markCancelled();
        }
      },
    );
  } catch (failure) {
    if (request.signal.aborted) {
      tracker.markCancelled();
    } else {
      tracker.markFailed(failure instanceof Error ? failure.message : 'Upload failed');
    }
    throw failure;
  } finally {
    if (uploadController === request) {
      uploadController = null;
      uploadHandle = null;
      progress.value = null;
    }
  }
}

async function download(file: HomeworkFile): Promise<void> {
  if (busy.value || downloadController) return;
  const request = new AbortController();
  downloadController = request;
  downloadError.value = null;
  downloading.value = file.id;
  try {
    await downloadViewerFile(
      { ...file, resolveSource: downloadSource(props.organizationId, file) },
      request.signal,
    );
  } catch (failure) {
    if (downloadController === request && !request.signal.aborted) downloadError.value = failure;
  } finally {
    if (downloadController === request) {
      downloadController = null;
      downloading.value = null;
    }
  }
}
async function remove(file: HomeworkFile): Promise<void> {
  await run(
    () => homeworkApi.removeFile(props.organizationId, props.assignmentId, file.id),
    () => emit('changed'),
  );
}
</script>
<template>
  <section class="edu-homework-files">
    <h3>{{ title }}</h3>
    <ul
      v-if="files.length"
      class="edu-list"
    >
      <li
        v-for="file in files"
        :key="file.id"
        class="edu-list__item"
      >
        <button
          type="button"
          class="edu-link"
          :disabled="busy || downloading !== null"
          @click="download(file)"
        >
          {{ downloading === file.id ? t('education.loading') : file.name }}
          · {{ Math.ceil(file.sizeBytes / 1024) }} {{ t('education.fileSizeUnit') }}
        </button>
        <AppButton
          icon="eye"
          :label="t('media.preview')"
          variant="secondary"
          data-testid="homework-file-preview"
          :disabled="busy || downloading !== null"
          @click="previewFile(file)"
        />
        <AppButton
          icon="trash"
          :label="t('education.homeworkDeleteFile')"
          v-if="editable && student"
          variant="secondary"
          :disabled="busy || uncertain || disabled"
          @click="remove(file)"
        />
      </li>
    </ul>
    <AppFileDropzone
      v-if="editable"
      compact
      :accept="educationFileAccept"
      :label="t('education.homeworkUpload')"
      :hint="t('education.homeworkFileHint')"
      :disabled="busy || uncertain || disabled"
      :busy="Boolean(progress)"
      :progress="progress ? Math.round((progress.loaded / (progress.total || 1)) * 100) : null"
      :status-text="progress ? t(`education.transfer_${progress.phase}`) : ''"
      :cancellable="Boolean(progress && progress.phase !== 'verifying')"
      :error="validation"
      @select="onFilesSelected"
      @cancel="cancelHomeworkUpload"
    />
    <p
      v-if="error || downloadError"
      class="edu-error"
      role="alert"
    >
      {{ issue(error || downloadError) }}
    </p>
    <p
      v-if="uncertain"
      role="alert"
    >
      {{ t('education.homeworkUncertain') }}
      <button
        type="button"
        class="edu-link"
        @click="
          emit('changed');
          uncertain = false;
        "
      >
        {{ t('education.homeworkReload') }}
      </button>
    </p>
  </section>
</template>
