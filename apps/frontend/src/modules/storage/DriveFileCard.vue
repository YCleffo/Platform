<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { MediaAsset } from '@/shared/api/mediaApi';
import DriveFileLink from './DriveFileLink.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppContextMenuTrigger from '@/shared/ui/menus/AppContextMenuTrigger.vue';
import type { ContextMenuTriggerAttrs } from '@/shared/ui/menus/types';

defineProps<{
  asset: MediaAsset;
  selected: boolean;
  selectionActive: boolean;
  currentFolder: string;
  localFile?: File;
  menuTriggerAttrs: ContextMenuTriggerAttrs;
}>();

const emit = defineEmits<{
  toggle: [id: string, selected: boolean];
  preview: [asset: MediaAsset];
}>();
const { t } = useI18n();
</script>

<template>
  <article
    class="cloud-drive__grid-card"
    data-testid="drive-file-card"
    :data-drive-asset-id="asset.id"
  >
    <div class="cloud-drive__grid-card-top">
      <AppCheckbox
        class="cloud-drive__grid-select"
        v-if="selectionActive"
        :id="`drive-grid-select-${asset.id}`"
        :label="asset.originalName"
        hide-label
        :model-value="selected"
        @update:model-value="emit('toggle', asset.id, $event)"
      />
      <AppContextMenuTrigger
        v-bind="menuTriggerAttrs"
        :label="t('dataTable.rowActions', { row: asset.originalName })"
        size="s"
      />
    </div>
    <DriveFileLink
      :asset="asset"
      :local-file="localFile"
      :current-folder="currentFolder"
      grid
      @preview="emit('preview', $event)"
    />
  </article>
</template>

<style scoped>
.cloud-drive__grid-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  min-width: 0;
  padding: var(--space-10);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
}

.cloud-drive__grid-card-top {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-6);
}

.cloud-drive__grid-select {
  margin-inline-end: auto;
}
</style>
