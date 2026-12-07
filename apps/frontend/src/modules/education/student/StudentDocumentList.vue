<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import EducationState from '../EducationState.vue';
import { useEducationI18n } from '../i18n';
import type { StorageFile } from './storage';
import StudentDocumentRow from './StudentDocumentRow.vue';

defineProps<{
  folder: string;
  parentFolder: string;
  childFolders: string[];
  visibleFiles: StorageFile[];
  matchingFileCount: number;
  offset: number;
  uploadBusy: boolean;
  downloadingPath: string | null;
}>();
const emit = defineEmits<{
  navigate: [path: string];
  back: [];
  open: [file: StorageFile];
  download: [file: StorageFile];
  versions: [file: StorageFile];
  rename: [file: StorageFile];
  delete: [file: StorageFile];
  previous: [];
  next: [];
}>();
const { t } = useEducationI18n();
</script>

<template>
  <AppButton
    v-if="folder"
    type="button"
    @click="emit('back')"
    variant="soft"
  >
    {{ t('education.back') }}
  </AppButton>
  <ul
    v-if="childFolders.length"
    class="edu-list"
  >
    <li
      v-for="path in childFolders"
      :key="path"
      class="edu-list__item"
    >
      <AppButton
        type="button"
        @click="emit('navigate', path)"
        variant="soft"
      >
        {{ t('education.folder') }}: {{ path.split('/').pop() }}
      </AppButton>
    </li>
  </ul>
  <EducationState
    v-if="!matchingFileCount && !childFolders.length"
    :empty="t('education.storageEmpty')"
  />
  <ul class="edu-list">
    <StudentDocumentRow
      v-for="file in visibleFiles"
      :key="file.id"
      :file="file"
      :upload-busy="uploadBusy"
      :downloading-path="downloadingPath"
      @open="emit('open', file)"
      @download="emit('download', file)"
      @versions="emit('versions', file)"
      @rename="emit('rename', file)"
      @delete="emit('delete', file)"
    />
  </ul>
  <div class="edu-form-actions">
    <AppButton
      v-if="offset"
      type="button"
      @click="emit('previous')"
      variant="soft"
    >
      {{ t('education.back') }}
    </AppButton>
    <AppButton
      v-if="offset + 50 < matchingFileCount"
      type="button"
      @click="emit('next')"
      variant="soft"
    >
      {{ t('education.loadMore') }}
    </AppButton>
  </div>
</template>
