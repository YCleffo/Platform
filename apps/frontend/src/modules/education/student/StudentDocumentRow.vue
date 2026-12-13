<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { AppIcon, History, Pencil, Trash2 } from '@/shared/ui/icons';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import { useEducationI18n } from '../i18n';
import type { StorageFile } from './storage';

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
const { t: sharedText } = useI18n();
const name = computed(() => props.file.path.split('/').pop() ?? props.file.path);
const items = computed<ContextMenuItem[]>(() => [
  { id: 'versions', label: t('education.fileVersions'), icon: History },
  { id: 'rename', label: t('education.renameFile'), icon: Pencil },
  { id: 'separator', label: '', kind: 'separator' },
  { id: 'delete', label: t('education.deleteFile'), icon: Trash2, danger: true },
]);
function select(item: MenuItem): void {
  if (item.id === 'versions') emit('versions');
  else if (item.id === 'rename') emit('rename');
  else if (item.id === 'delete') emit('delete');
}
</script>

<template>
  <li class="app-item-list__row">
    <div class="app-item-list__main">
      <strong>{{ name }}</strong>
      <p class="app-secondary-text">
        v{{ props.file.version ?? 1 }} · {{ formatFileSize(props.file.sizeBytes ?? 0, locale) }} ·
        {{ formatDateTime(props.file.createdAt, locale) }}
      </p>
    </div>
    <div class="app-inline-actions">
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
          size="var(--icon-control)"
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
          size="var(--icon-control)"
        />
      </AppButton>
      <AppContextMenu
        :items="items"
        :label="sharedText('menus.actionsFor', { name })"
        :disabled="uploadBusy"
        :contextual="false"
        show-trigger
        @select="select"
      />
    </div>
  </li>
</template>
