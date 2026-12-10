<script setup lang="ts">
import { RouterLink } from 'vue-router';
import { AppIcon } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { DriveViewMode } from './driveModel';

const viewMode = defineModel<DriveViewMode>('viewMode', { required: true });
defineProps<{ fileCount: number; sizeText: string }>();
const emit = defineEmits<{ newFolder: [] }>();
</script>

<template>
  <AppPageHeader :title="$t('drive.title')">
    <template #meta>
      <span>{{ $t('drive.storageSpace') }} ? {{ fileCount }} ? {{ sizeText }}</span>
    </template>
    <template #actions>
      <div
        class="cloud-drive__view-switch"
        role="group"
        :aria-label="$t('drive.viewMode')"
      >
        <AppIconButton
          :label="$t('drive.viewList')"
          size="s"
          :variant="viewMode === 'list' ? 'secondary' : 'ghost'"
          :aria-pressed="viewMode === 'list'"
          data-testid="drive-view-list"
          @click="viewMode = 'list'"
        >
          <AppIcon
            name="reorder"
            :size="18"
          />
        </AppIconButton>
        <AppIconButton
          :label="$t('drive.viewGrid')"
          size="s"
          :variant="viewMode === 'grid' ? 'secondary' : 'ghost'"
          :aria-pressed="viewMode === 'grid'"
          data-testid="drive-view-grid"
          @click="viewMode = 'grid'"
        >
          <AppIcon
            name="grid"
            :size="18"
          />
        </AppIconButton>
      </div>
      <AppButton
        icon="folder-plus"
        :label="$t('drive.newFolder')"
        variant="secondary"
        size="s"
        data-testid="drive-new-folder-btn"
        @click="emit('newFolder')"
      />
      <RouterLink
        :to="{ name: 'trash' }"
        class="cloud-drive__trash-link"
      >
        {{ $t('drive.openTrash') }}
      </RouterLink>
    </template>
  </AppPageHeader>
</template>

<style scoped>
.cloud-drive__view-switch {
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
}

.cloud-drive__trash-link {
  color: var(--accent-text);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  text-decoration: none;
}
</style>
