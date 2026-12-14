<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { chatT } from '@/modules/chat/chatI18n';

withDefaults(
  defineProps<{
    unreadCount: number;
    markingAllRead?: boolean;
    headingLevel?: 1 | 2;
    backTo?: RouteLocationRaw;
    backLabel?: string;
  }>(),
  { headingLevel: 2 },
);

const emit = defineEmits<{
  'mark-all-read': [];
  'toggle-preferences': [];
}>();
</script>

<template>
  <AppPageHeader
    class="unotif__header"
    :title="chatT('notifTitle')"
    title-class="unotif__title"
    :heading-level="headingLevel"
    :back-to="backTo"
    :back-label="backLabel"
    size="m"
  >
    <template #status>
      <AppBadge variant="primary">{{ chatT('notifUnread') }}: {{ unreadCount }}</AppBadge>
    </template>
    <template #actions>
      <AppButton
        icon="read-all"
        :label="chatT('notifMarkAllRead')"
        size="s"
        variant="secondary"
        :disabled="!unreadCount"
        :loading="markingAllRead"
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
    </template>
  </AppPageHeader>
</template>
