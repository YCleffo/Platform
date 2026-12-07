<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { AppIcon } from '@/shared/ui/icons';

defineProps<{ count: number }>();

const emit = defineEmits<{
  move: [];
  delete: [];
  clear: [];
}>();
</script>

<template>
  <div
    class="cloud-drive__bulk-bar"
    data-testid="drive-bulk-bar"
  >
    <span>{{ $t('drive.selectedCount', { count }) }}</span>
    <div class="cloud-drive__btn-group">
      <AppButton
        icon="move-folder"
        :label="$t('drive.moveSelected')"
        variant="secondary"
        size="s"
        @click="emit('move')"
      />
      <AppButton
        icon="trash"
        :label="$t('drive.deleteSelected')"
        variant="danger"
        size="s"
        @click="emit('delete')"
      />
      <AppIconButton
        :label="$t('drive.clearSelection')"
        size="s"
        variant="ghost"
        @click="emit('clear')"
      >
        <AppIcon
          name="close"
          :size="18"
        />
      </AppIconButton>
    </div>
  </div>
</template>

<style scoped>
.cloud-drive__bulk-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  border: 1px solid var(--accent);
  background: var(--accent-soft);
}

.cloud-drive__btn-group {
  display: inline-flex;
  flex-wrap: wrap;
  gap: var(--space-6);
  justify-content: flex-end;
}
</style>
