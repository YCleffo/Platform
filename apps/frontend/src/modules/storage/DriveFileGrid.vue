<script setup lang="ts">
import type { MediaAsset } from '@/shared/api/mediaApi';
import AppButton from '@/shared/ui/actions/AppButton.vue';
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
    <AppButton
      v-if="currentFolder"
      leading-icon="arrow-up"
      variant="secondary"
      block
      @click="emit('goUp')"
    >
      {{ $t('drive.parentFolder') }}
    </AppButton>
    <AppButton
      v-for="folder in folders"
      :key="`grid-folder-${folder.path}`"
      leading-icon="folder-open"
      variant="secondary"
      block
      @click="emit('openFolder', folder.path)"
    >
      {{ folder.name }}
    </AppButton>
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
