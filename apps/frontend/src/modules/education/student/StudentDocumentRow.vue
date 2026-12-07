<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useEducationI18n } from '../i18n';
import type { StorageFile } from './storage';
import { formatBytes, formatDate } from './studentDocumentsFormat';

const props = defineProps<{
  file: StorageFile;
  uploadBusy: boolean;
  downloadingPath: string | null;
}>();
const emit = defineEmits<{
  open: [];
  download: [];
  versions: [];
  rename: [];
  delete: [];
}>();
const { t, locale } = useEducationI18n();
</script>

<template>
  <li class="edu-list__item">
    <div class="edu-list__main">
      <strong>{{ props.file.path.split('/').pop() }}</strong>
      <p class="edu-subtle">
        v{{ props.file.version ?? 1 }} · {{ formatBytes(props.file.sizeBytes ?? 0) }} ·
        {{ formatDate(props.file.createdAt, locale) }}
      </p>
    </div>
    <div class="edu-form-actions">
      <AppButton
        :label="t('media.preview')"
        type="button"
        @click="emit('open')"
        variant="soft"
        size="s"
        tooltip
      >
        <AppIcon
          name="eye"
          :size="18"
        />
      </AppButton>
      <AppButton
        :label="t(downloadingPath === props.file.path ? 'education.loading' : 'education.download')"
        type="button"
        :disabled="uploadBusy || downloadingPath !== null"
        @click="emit('download')"
        variant="soft"
        size="s"
        tooltip
      >
        <AppIcon
          :name="downloadingPath === props.file.path ? 'spinner' : 'download'"
          :size="18"
        />
      </AppButton>
      <AppButton
        :label="t('education.fileVersions')"
        type="button"
        :disabled="uploadBusy"
        @click="emit('versions')"
        variant="soft"
        size="s"
        tooltip
      >
        <AppIcon
          name="history"
          :size="18"
        />
      </AppButton>
      <AppButton
        type="button"
        :disabled="uploadBusy"
        @click="emit('rename')"
        variant="soft"
        size="s"
      >
        {{ t('education.renameFile') }}
      </AppButton>
      <AppButton
        :label="t('education.deleteFile')"
        type="button"
        :disabled="uploadBusy"
        @click="emit('delete')"
        variant="soft"
        size="s"
        tooltip
      >
        <AppIcon
          name="trash"
          :size="18"
        />
      </AppButton>
    </div>
  </li>
</template>
