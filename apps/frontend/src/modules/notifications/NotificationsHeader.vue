<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { chatT } from '@/modules/chat/chatI18n';

defineProps<{
  unreadCount: number;
}>();

const emit = defineEmits<{
  'mark-all-read': [];
  'toggle-preferences': [];
}>();
</script>

<template>
  <header class="unotif__header">
    <div class="unotif__heading">
      <h2 class="unotif__title">{{ chatT('notifTitle') }}</h2>
      <AppBadge variant="primary">{{ chatT('notifUnread') }}: {{ unreadCount }}</AppBadge>
    </div>
    <div class="unotif__actions">
      <AppButton
        icon="read-all"
        :label="chatT('notifMarkAllRead')"
        size="s"
        variant="secondary"
        data-testid="notif-mark-all-read"
        @click="emit('mark-all-read')"
      />
      <AppButton
        icon="settings"
        :label="chatT('notifPrefs')"
        size="s"
        variant="ghost"
        @click="emit('toggle-preferences')"
      />
    </div>
  </header>
</template>

<style scoped>
.unotif__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
}

.unotif__heading {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.unotif__title {
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
}

.unotif__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}
</style>
