<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { DriveViewMode } from './driveModel';

const viewMode = defineModel<DriveViewMode>('viewMode', { required: true });
defineProps<{ fileCount: number; sizeText: string | null; empty?: boolean; busy?: boolean }>();
const emit = defineEmits<{ newFolder: [] }>();
</script>

<template>
  <AppPageHeader :title="$t('drive.title')">
    <template #summary>
      <span
        v-if="sizeText !== null"
        data-testid="drive-storage-summary"
      >
        {{ $t('drive.storageSummary', { count: $n(fileCount), size: sizeText }) }}
      </span>
    </template>
    <template
      v-if="sizeText !== null"
      #actions
    >
      <div
        v-if="!empty"
        class="cloud-drive__view-switch"
        role="group"
        :aria-label="$t('drive.viewMode')"
      >
        <AppButton
          icon="reorder"
          :label="$t('drive.viewList')"
          variant="secondary"
          :aria-pressed="viewMode === 'list'"
          data-testid="drive-view-list"
          @click="viewMode = 'list'"
        />
        <AppButton
          icon="grid"
          :label="$t('drive.viewGrid')"
          variant="secondary"
          :aria-pressed="viewMode === 'grid'"
          data-testid="drive-view-grid"
          @click="viewMode = 'grid'"
        />
      </div>
      <AppButton
        icon="folder-plus"
        :label="$t('drive.newFolder')"
        data-testid="drive-new-folder-btn"
        :disabled="busy"
        @click="emit('newFolder')"
      />
      <AppButton
        icon="trash"
        :label="$t('drive.openTrash')"
        variant="secondary"
        :to="{ name: 'trash' }"
      />
    </template>
  </AppPageHeader>
</template>

<style scoped>
.cloud-drive__view-switch {
  display: inline-flex;
  align-items: center;
  gap: var(--space-8);
}
</style>
