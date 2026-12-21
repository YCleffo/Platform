<script setup lang="ts">
import { computed } from 'vue';
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { useEducationI18n } from '../i18n';
import type { StorageFile } from './storage';
import StudentDocumentRow from './StudentDocumentRow.vue';

const props = defineProps<{
  folder: string;
  childFolders: string[];
  visibleFiles: StorageFile[];
  offset: number;
  limit: number;
  nextOffset: number | null;
  loading: boolean;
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
  'update:offset': [offset: number];
}>();
const { t } = useEducationI18n();
const breadcrumbs = computed(() => {
  const parts = props.folder ? props.folder.split('/') : [];
  return [
    { label: t('education.rootFolder'), action: () => emit('navigate', '') },
    ...parts.map((part, index) => ({
      label: part,
      action: () => emit('navigate', parts.slice(0, index + 1).join('/')),
    })),
  ];
});
</script>

<template>
  <AppBreadcrumbs
    :items="breadcrumbs"
    location
  />
  <AppButton
    v-if="folder"
    type="button"
    @click="emit('back')"
    variant="soft"
  >
    {{ t('education.back') }}
  </AppButton>
  <AppItemList v-if="childFolders.length">
    <li
      v-for="path in childFolders"
      :key="path"
      class="app-item-list__row"
    >
      <AppButton
        type="button"
        @click="emit('navigate', path)"
        variant="soft"
      >
        {{ t('education.folder') }}: {{ path.split('/').pop() }}
      </AppButton>
    </li>
  </AppItemList>
  <AppContentState
    v-if="!visibleFiles.length && !childFolders.length"
    :empty="t('education.storageEmpty')"
  />
  <AppItemList>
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
  </AppItemList>
  <AppPagination
    :label="t('education.documents')"
    :offset="offset"
    :limit="limit"
    :next-offset="nextOffset"
    :loading="loading"
    @update:offset="emit('update:offset', $event)"
  />
</template>
