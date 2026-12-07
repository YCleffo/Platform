<script setup lang="ts">
import { RouterLink } from 'vue-router';
import { AppIcon } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import type { DriveViewMode } from './driveModel';

const viewMode = defineModel<DriveViewMode>('viewMode', { required: true });
const emit = defineEmits<{ newFolder: [] }>();
</script>

<template>
  <header class="cloud-drive__header">
    <div>
      <h1 class="cloud-drive__title">{{ $t('drive.title') }}</h1>
      <p class="cloud-drive__subtitle">{{ $t('drive.subtitle') }}</p>
    </div>
    <div class="cloud-drive__header-actions">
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
    </div>
  </header>
</template>

<style scoped>
.cloud-drive__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: var(--space-12);
}

.cloud-drive__header-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}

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

.cloud-drive__title {
  font-size: var(--type-h1-size);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
  color: var(--text-1);
}

.cloud-drive__subtitle {
  margin-top: var(--space-4);
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
}
</style>
