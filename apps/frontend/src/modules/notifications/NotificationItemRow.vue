<script setup lang="ts">
import type { NotificationItem } from '@/shared/api/notificationsApi';
import NotificationItemContent from './NotificationItemContent.vue';
import NotificationItemActions from './NotificationItemActions.vue';

defineProps<{
  item: NotificationItem;
  title: string;
  time: string;
  fileName?: string;
  targetAvailable: boolean;
}>();

const emit = defineEmits<{ open: []; 'mark-read': [] }>();
</script>

<template>
  <li
    class="unotif__item"
    :class="{ 'unotif__item--unread': !item.readAt }"
    data-testid="notif-item"
  >
    <NotificationItemContent
      :item="item"
      :title="title"
      :file-name="fileName"
      :preview-time="time"
    />
    <div class="unotif__item-actions">
      <NotificationItemActions
        :item="item"
        :file-name="fileName"
        :target-available="targetAvailable"
        preview
        @open="emit('open')"
        @mark-read="emit('mark-read')"
      />
    </div>
  </li>
</template>

<style scoped>
.unotif__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-10);
  padding: var(--space-6) var(--space-8);
  transition: var(--theme-transition);
}

.unotif__item + .unotif__item {
  border-block-start: var(--control-stroke) solid var(--border);
}

.unotif__item--unread {
  background: var(--surface);
}

.unotif__item-actions {
  flex: none;
  display: flex;
  align-items: center;
  gap: var(--space-6);
}
</style>
