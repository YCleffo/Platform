<script setup lang="ts">
import type { MediaAsset } from '@/shared/api/mediaApi';
import { ArrowUp, FolderOpen } from '@/shared/ui/icons';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppTable from '@/shared/ui/data/AppTable.vue';
import type { DriveFolder } from './driveModel';
import DriveFileRow from './DriveFileRow.vue';

defineProps<{
  folders: DriveFolder[];
  assets: MediaAsset[];
  currentFolder: string;
  selectedIds: string[];
  allVisibleSelected: boolean;
}>();

const emit = defineEmits<{
  openFolder: [path: string];
  goUp: [];
  toggleSelectAll: [selected: boolean];
  toggleSelect: [id: string, selected: boolean];
  preview: [asset: MediaAsset];
  download: [asset: MediaAsset];
  menu: [asset: MediaAsset, event: MouseEvent];
}>();
</script>

<template>
  <AppTable
    class="cloud-drive__table"
    :label="$t('drive.title')"
  >
    <thead>
      <tr>
        <th class="cloud-drive__check-col">
          <AppCheckbox
            id="drive-select-all"
            :label="$t('drive.fileName')"
            hide-label
            :model-value="allVisibleSelected"
            @update:model-value="emit('toggleSelectAll', $event)"
          />
        </th>
        <th>{{ $t('drive.fileName') }}</th>
        <th class="cloud-drive__col-secondary">{{ $t('drive.fileSize') }}</th>
        <th class="cloud-drive__col-secondary">{{ $t('drive.status') }}</th>
        <th class="cloud-drive__col-secondary">{{ $t('drive.lastModified') }}</th>
        <th class="cloud-drive__align-right">{{ $t('admin.actions') }}</th>
      </tr>
    </thead>
    <tbody>
      <tr v-if="currentFolder">
        <td class="cloud-drive__check-col" />
        <td class="cloud-drive__file-cell">
          <button
            v-tooltip="true"
            type="button"
            class="cloud-drive__folder-btn"
            :aria-label="$t('drive.parentFolder')"
            @click="emit('goUp')"
          >
            <ArrowUp :size="18" />
          </button>
        </td>
        <td class="cloud-drive__col-secondary" />
        <td class="cloud-drive__col-secondary" />
        <td class="cloud-drive__col-secondary" />
        <td />
      </tr>
      <tr
        v-for="folder in folders"
        :key="`folder-${folder.path}`"
        class="cloud-drive__folder-row"
      >
        <td class="cloud-drive__check-col" />
        <td class="cloud-drive__file-cell">
          <button
            type="button"
            class="cloud-drive__folder-btn"
            @click="emit('openFolder', folder.path)"
          >
            <FolderOpen :size="18" />
            {{ folder.name }}
          </button>
        </td>
        <td class="cloud-drive__col-secondary" />
        <td class="cloud-drive__col-secondary" />
        <td class="cloud-drive__col-secondary" />
        <td />
      </tr>
      <DriveFileRow
        v-for="asset in assets"
        :key="asset.id"
        :asset="asset"
        :selected="selectedIds.includes(asset.id)"
        @toggle="(id, selected) => emit('toggleSelect', id, selected)"
        @preview="(target) => emit('preview', target)"
        @download="(target) => emit('download', target)"
        @menu="(target, event) => emit('menu', target, event)"
      />
    </tbody>
  </AppTable>
</template>

<style scoped>
.cloud-drive__check-col {
  width: 36px;
}

.cloud-drive__folder-btn {
  display: inline-flex;
  align-items: center;
  gap: var(--space-6);
  color: var(--text-1);
  font-weight: var(--type-body-small-emphasis-weight);
}

.cloud-drive__file-cell {
  min-width: 0;
}

.cloud-drive__align-right {
  text-align: right;
}

@media (max-width: 767px) {
  .cloud-drive__table th,
  .cloud-drive__table td {
    padding: var(--space-8);
  }
  .cloud-drive__check-col {
    width: 48px;
  }
  .cloud-drive__align-right {
    width: 84px;
  }
  .cloud-drive__col-secondary {
    display: none;
  }
}
</style>
