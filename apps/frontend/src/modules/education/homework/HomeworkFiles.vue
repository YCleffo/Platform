<script setup lang="ts">
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { computed, onScopeDispose, ref, shallowRef, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import { Trash2 } from '@/shared/ui/icons';
import FileAttachment from '@/shared/ui/media/FileAttachment.vue';
import { fileCapability } from '@/shared/media/fileViewer';
import { homeworkApi, type HomeworkFile } from './api';
import { useOrganizationMutation } from '../organizationResource';
import { educationFileAccept, educationFileLimit, type TransferProgress } from '../fileTransfer';
import { educationViewerFile } from '../downloads';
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
              <Trash2 :size="16" />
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
    <p
      v-if="error"
      class="app-feedback-error"
      role="alert"
    >
      {{ issue(error) }}
    </p>
    <p
      v-if="uncertain"
      role="alert"
    >
      {{ t('education.homeworkUncertain') }}
      <button
        type="button"
        class="app-compact-link"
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
