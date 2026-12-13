<script setup lang="ts">
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import { Trash2 } from '@/shared/ui/icons';
import FileAttachment from '@/shared/ui/media/FileAttachment.vue';
import { fileCapability } from '@/shared/media/fileViewer';
import { homeworkApi, type HomeworkFile } from './api';
import { useOrganizationMutation } from '@/shared/composables/useOrganizationResource';
import { educationFileAccept, educationFileLimit, type TransferProgress } from '../fileTransfer';
import { educationViewerFile } from '../downloads';
import { useEducationFeedback } from '../resources';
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
const { issue } = useEducationFeedback();
const operations = useOperationsCenter();
const { busy, error, uncertain, run } = useOrganizationMutation(
  () => props.organizationId,
  () => props.assignmentId,
);
const validation = ref('');
const progress = shallowRef<TransferProgress | null>(null);
const uploadPreview = shallowRef<File | null>(null);
const entries = computed(() => {
  const org = props.organizationId;
  return props.files.map((item) => ({
    item,
    file: educationViewerFile(
      item,
      [org, 'homework', props.assignmentId, !!props.student],
      (signal) => homeworkApi.download(org, item.id, signal),
      homeworkApi.previewSource(org, item),
    ),
  }));
});
const collection = computed(() => entries.value.map((entry) => entry.file));
let uploadController: AbortController | null = null;
let uploadHandle: UploadTrackerHandle | null = null;

function clearTransfers(): void {
  if (uploadHandle) {
    void operations.cancelUpload(uploadHandle.id);
    uploadHandle = null;
  } else {
    uploadController?.abort();
  }
  uploadController = null;
  progress.value = null;
  uploadPreview.value = null;
  validation.value = '';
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
  uploadPreview.value = file;
  uploadController = request;
  const tracker = operations.registerUpload({
    organizationId: props.organizationId,
    label: file.name,
    total: file.size,
    abortController: request,
  });
  uploadHandle = tracker;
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
          if (!request.signal.aborted) {
            tracker.markFailed(resolveErrorMessage(failure, t('fileDropzone.uploadFailed')));
            throw failure;
          }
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
  } finally {
    if (uploadController === request) {
      uploadController = null;
      uploadHandle = null;
      progress.value = null;
      uploadPreview.value = null;
    }
  }
}

async function remove(file: HomeworkFile): Promise<void> {
  await run(
    () => homeworkApi.removeFile(props.organizationId, props.assignmentId, file.id),
    () => emit('changed'),
  );
}

function reloadState(): void {
  error.value = null;
  uncertain.value = false;
  emit('changed');
}
</script>
<template>
  <section class="edu-homework-files">
    <h3>{{ title }}</h3>
    <AppItemList v-if="files.length">
      <li
        v-for="{ item, file } in entries"
        :key="file.trackKey"
      >
        <FileAttachment
          :file="file"
          :collection="collection"
          :disabled="busy"
          full-width
        >
          <template
            v-if="editable && student"
            #actions
          >
            <AppIconButton
              size="s"
              :label="t('education.homeworkDeleteFile')"
              :disabled="busy || uncertain || disabled"
              @click="remove(item)"
            >
              <Trash2 size="var(--icon-s)" />
            </AppIconButton>
          </template>
        </FileAttachment>
      </li>
    </AppItemList>
    <AppFileDropzone
      v-if="editable"
      compact
      :model-value="uploadPreview"
      :removable="false"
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
    <AppErrorState
      inline
      :title="uncertain ? t('education.homeworkUncertain') : undefined"
      :message="error ? issue(error) : undefined"
      :retry="uncertain"
      :retry-label="t('education.homeworkReload')"
      @retry="reloadState"
    />
  </section>
</template>
