<script setup lang="ts">
import { computed, useId } from 'vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { AppIcon } from '@/shared/ui/icons';
import { formatFileSize } from '@/shared/formatting/fileSize';
import type { TransferProgress } from '@/shared/api/signedObjectTransfer';
import { useEducationI18n } from '../i18n';

const props = defineProps<{
  folders: string[];
  uploadBusy: boolean;
  uploadPreview: File | null;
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
const { t, locale } = useEducationI18n();
const downloadLabelId = useId();

const transferPercent = computed<number | null>(() =>
  props.transferProgress
    ? Math.round((props.transferProgress.loaded / (props.transferProgress.total || 1)) * 100)
    : null,
);
const statusText = computed(() =>
  props.transferProgress
    ? `${t(`education.transfer_${props.transferProgress.phase}`)} · ${formatFileSize(props.transferProgress.loaded, locale.value)} / ${formatFileSize(props.transferProgress.total, locale.value)}`
    : t('education.loading'),
);
</script>

<template>
  <AppToolbar>
    <template #filters>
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
    </template>
    <template #actions>
      <AppFileDropzone
        compact
        :model-value="uploadPreview"
        :removable="false"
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
    </template>
    <template
      v-if="downloading && downloadProgress"
      #summary
    >
      <div role="status">
        <span :id="downloadLabelId">{{ t('education.transfer_downloading') }}</span>
        <AppProgress
          id="document-download-progress"
          :label="t('education.transfer_downloading')"
          :labelled-by="downloadLabelId"
          :value="downloadProgress.loaded"
          :max="downloadProgress.total || 1"
        />
        <span>
          {{ formatFileSize(downloadProgress.loaded, locale) }} /
          {{ formatFileSize(downloadProgress.total, locale) }}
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
            size="var(--icon-control)"
          />
        </AppButton>
      </div>
    </template>
  </AppToolbar>
</template>
