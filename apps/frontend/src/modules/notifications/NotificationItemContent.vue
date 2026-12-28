<script setup lang="ts">
import type { NotificationItem } from '@/shared/api/notificationsApi';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { chatT } from '@/modules/chat/chatI18n';

import { computed } from 'vue';
import { notificationBody } from './notificationI18n';

const props = defineProps<{
  item: NotificationItem;
  title: string;
  fileName?: string;
  previewTime?: string;
}>();
const body = computed(() => notificationBody(props.item));
</script>

<template>
  <div
    class="unotif__item-body"
    :class="{ 'unotif__item-body--preview': previewTime !== undefined }"
  >
    <div class="unotif__item-title-row">
      <strong>{{ title }}</strong>
      <AppBadge
        v-if="item.archivedAt"
        size="s"
      >
        {{ $t('workspace.notificationsArchived') }}
      </AppBadge>
      <template v-else-if="!item.readAt">
        <span
          v-if="previewTime !== undefined"
          class="unotif__unread-dot"
        >
          <span class="visually-hidden">{{ chatT('notifUnread') }}</span>
        </span>
        <AppBadge
          v-else
          variant="primary"
          size="s"
        >
          {{ chatT('notifUnread') }}
        </AppBadge>
      </template>
      <AppBadge
        v-if="previewTime === undefined && item.resourceAvailable === false"
        variant="warning"
        data-testid="notif-unavailable-badge"
      >
        {{ $t('workspace.notificationsUnavailable') }}
      </AppBadge>
    </div>
    <bdi
      v-if="fileName"
      class="unotif__file-name"
    >
      {{ fileName }}
    </bdi>
    <p v-if="previewTime === undefined && body">{{ body }}</p>
    <time
      v-if="previewTime !== undefined"
      class="app-caption"
      :datetime="item.createdAt"
    >
      {{ previewTime }}
    </time>
  </div>
</template>

<style scoped>
.unotif__item-body {
  min-inline-size: 0;
  overflow-wrap: anywhere;
}

.unotif__item-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}

.unotif__item-body--preview .unotif__item-title-row {
  flex-wrap: nowrap;
  align-items: baseline;
}

.unotif__unread-dot {
  flex: none;
  order: -1;
  inline-size: var(--space-6);
  block-size: var(--space-6);
  border-radius: var(--radius-circle);
  background: var(--accent-text);
}

.unotif__item-body p,
.unotif__file-name {
  margin-block: var(--space-4);
}

.unotif__file-name {
  display: block;
}

.unotif__item-body--preview .unotif__file-name {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  overflow: hidden;
}
</style>
