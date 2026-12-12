<script setup lang="ts">
import { computed } from 'vue';
import type { MediaAsset } from '@/shared/api/mediaApi';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import type { DriveFolder } from './driveModel';
import DriveFileCard from './DriveFileCard.vue';

const props = defineProps<{
  folders: DriveFolder[];
  assets: MediaAsset[];
  currentFolder: string;
  selectedIds: string[];
  selectionActive: boolean;
  localFiles: ReadonlyMap<string, File>;
  menuItems: (asset: MediaAsset) => readonly ContextMenuItem[];
}>();

const emit = defineEmits<{
  openFolder: [path: string];
  goUp: [];
  toggleSelect: [id: string, selected: boolean];
  preview: [asset: MediaAsset];
  menuSelect: [item: MenuItem, asset: MediaAsset];
}>();

const assetsById = computed(() => new Map(props.assets.map((asset) => [asset.id, asset])));

function sourceFor(target: HTMLElement): HTMLElement | null {
  return target.closest<HTMLElement>('[data-drive-asset-id]');
}

function assetFor(target: HTMLElement | null): MediaAsset | undefined {
  const id = target && sourceFor(target)?.dataset.driveAssetId;
  return id ? assetsById.value.get(id) : undefined;
}

function itemsFor(target: HTMLElement): readonly ContextMenuItem[] | undefined {
  const asset = assetFor(target);
  return asset ? props.menuItems(asset) : undefined;
}

function select(item: MenuItem, target: HTMLElement | null): void {
  const asset = assetFor(target);
  if (asset) emit('menuSelect', item, asset);
}
</script>

<template>
  <AppContextMenu
    v-slot="{ triggerAttrs }"
    as="div"
    class="cloud-drive__grid"
    data-testid="drive-file-grid"
    :label="$t('common.actions')"
    :items-for="itemsFor"
    :source-for="sourceFor"
    @select="select"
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
      :current-folder="currentFolder"
      :selection-active="selectionActive"
      :local-file="localFiles.get(asset.id)"
      :selected="selectedIds.includes(asset.id)"
      :menu-trigger-attrs="triggerAttrs(asset.id)"
      @toggle="(id, selected) => emit('toggleSelect', id, selected)"
      @preview="(target) => emit('preview', target)"
    />
  </AppContextMenu>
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
