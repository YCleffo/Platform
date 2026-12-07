<script setup lang="ts">
import { computed } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { AppIcon } from '@/shared/ui/icons';
import type { TransferProgress } from '../fileTransfer';
import { useEducationI18n } from '../i18n';
import { formatBytes } from './studentDocumentsFormat';

const props = defineProps<{
  folders: string[];
  uploadBusy: boolean;
  downloading: boolean;
  transferProgress: TransferProgress | null;
  downloadProgress: TransferProgress | null;
}>();
const emit = defineEmits<{
  select: [files: File[]];
  cancelTransfer: [];
  cancelDownload: [];
}>();
const folder = defineModel<string>('folder', { required: true });
const uploadFolder = defineModel<string>('uploadFolder', { required: true });
const { t } = useEducationI18n();

const transferPercent = computed<number | null>(() =>
  props.transferProgress
    ? Math.round((props.transferProgress.loaded / (props.transferProgress.total || 1)) * 100)
    : null,
);
const statusText = computed(() =>
  props.transferProgress
    ? `${t(`education.transfer_${props.transferProgress.phase}`)} · ${formatBytes(props.transferProgress.loaded)} / ${formatBytes(props.transferProgress.total)}`
    : t('education.loading'),
);
</script>

<template>
  <div class="edu-toolbar">
    <AppDropdown
      id="documents-folder"
      v-model="folder"
      :label="t('education.folder')"
      :options="[
        { value: '', label: t('education.rootFolder') },
        ...folders.map((path) => ({ value: path, label: path })),
      ]"
    />
    <AppInput
      id="upload-folder"
      v-model="uploadFolder"
      :label="t('education.uploadFolderHint')"
      maxlength="400"
    />
    <AppFileDropzone
      compact
      :label="t('education.uploadFile')"
      :hint="t('education.uploadReselectHint')"
      :disabled="uploadBusy || downloading"
      :busy="uploadBusy"
      :progress="transferPercent"
      :status-text="statusText"
      :cancellable="Boolean(transferProgress && transferProgress.phase !== 'verifying')"
      :cancel-label="t('education.cancelTransfer')"
      @select="(files) => emit('select', files)"
      @cancel="emit('cancelTransfer')"
    />
    <div
      v-if="downloading && downloadProgress"
      class="edu-transfer-progress"
      role="status"
    >
      <label for="document-download-progress">{{ t('education.transfer_downloading') }}</label>
      <progress
        id="document-download-progress"
        :value="downloadProgress.loaded"
        :max="downloadProgress.total || 1"
      ></progress>
      <span>
        {{ formatBytes(downloadProgress.loaded) }} / {{ formatBytes(downloadProgress.total) }}
      </span>
      <AppButton
        :label="t('education.cancelTransfer')"
        type="button"
        @click="emit('cancelDownload')"
        variant="soft"
        tooltip
      >
        <AppIcon
          name="close"
          :size="18"
        />
      </AppButton>
    </div>
  </div>
</template>

<style scoped>
.edu-toolbar {
  display: flex;
  justify-content: space-between;
  align-items: end;
  flex-wrap: wrap;
  gap: var(--space-12);
}
</style>
