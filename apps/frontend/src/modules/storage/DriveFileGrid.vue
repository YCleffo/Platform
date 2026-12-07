<script setup lang="ts">
import type { MediaAsset } from '@/shared/api/mediaApi';
import { ArrowUp, FolderOpen } from '@/shared/ui/icons';
import type { DriveFolder } from './driveModel';
import DriveFileCard from './DriveFileCard.vue';

defineProps<{
  folders: DriveFolder[];
  assets: MediaAsset[];
  currentFolder: string;
  selectedIds: string[];
}>();

const emit = defineEmits<{
  openFolder: [path: string];
  goUp: [];
  toggleSelect: [id: string, selected: boolean];
  preview: [asset: MediaAsset];
  download: [asset: MediaAsset];
  info: [asset: MediaAsset];
  menu: [asset: MediaAsset, event: MouseEvent];
}>();
</script>

<template>
  <div
    class="cloud-drive__grid"
    data-testid="drive-file-grid"
  >
    <button
      v-if="currentFolder"
      type="button"
      class="cloud-drive__grid-folder"
      @click="emit('goUp')"
    >
      <ArrowUp :size="18" />
      <span>{{ $t('drive.parentFolder') }}</span>
    </button>
    <button
      v-for="folder in folders"
      :key="`grid-folder-${folder.path}`"
      type="button"
      class="cloud-drive__grid-folder"
      @click="emit('openFolder', folder.path)"
    >
      <FolderOpen :size="18" />
      <span>{{ folder.name }}</span>
    </button>
    <DriveFileCard
      v-for="asset in assets"
      :key="`grid-${asset.id}`"
      :asset="asset"
      :selected="selectedIds.includes(asset.id)"
      @toggle="(id, selected) => emit('toggleSelect', id, selected)"
      @preview="(target) => emit('preview', target)"
      @download="(target) => emit('download', target)"
      @info="(target) => emit('info', target)"
      @menu="(target, event) => emit('menu', target, event)"
    />
  </div>
</template>

<style scoped>
.cloud-drive__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 180px), 1fr));
  gap: var(--space-12);
  padding: var(--space-12);
}

.cloud-drive__grid-folder {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  min-height: 88px;
  padding: var(--space-12);
  text-align: left;
  color: var(--text-1);
  background: var(--surface);
  border: 1px dashed var(--border-strong);
  border-radius: var(--radius-control-m);
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
  overflow-wrap: anywhere;
}

@media (max-width: 767px) {
  .cloud-drive__grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    padding: var(--space-8);
  }
}

@media (max-width: 400px) {
  .cloud-drive__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
