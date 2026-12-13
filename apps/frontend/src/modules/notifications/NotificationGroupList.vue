<script setup lang="ts">
import { computed } from 'vue';
import type { NotificationItem } from '@/shared/api/notificationsApi';
import type { InboxGroup } from './useNotificationInbox';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import NotificationItemRow from './NotificationItemRow.vue';

const props = defineProps<{
  groups: InboxGroup[];
  groupedView: boolean;
  preview?: boolean;
  selectedIds: string[];
  titleFor: (item: NotificationItem) => string;
  metaFor: (item: NotificationItem) => string;
  targetAvailableFor: (item: NotificationItem) => boolean;
}>();

const emit = defineEmits<{
  select: [id: string];
  open: [item: NotificationItem];
  'mark-read': [item: NotificationItem];
}>();

const hasItems = computed(() => props.groups.some((group) => group.items.length > 0));
</script>

<template>
  <div
    v-if="hasItems"
    class="unotif__groups"
  >
    <section
      v-for="group in groups"
      :key="group.key"
      class="unotif__group"
    >
      <header
        v-if="groupedView"
        class="unotif__group-head"
      >
        <strong>{{ group.label }}</strong>
        <AppBadge variant="neutral">{{ group.items.length }}</AppBadge>
      </header>

      <ul class="unotif__list">
        <NotificationItemRow
          v-for="row in group.items"
          :key="row.id"
          :item="row"
          :preview="preview"
          :title="titleFor(row)"
          :meta="metaFor(row)"
          :selected="selectedIds.includes(row.id)"
          :target-available="targetAvailableFor(row)"
          @select="emit('select', row.id)"
          @open="emit('open', row)"
          @mark-read="emit('mark-read', row)"
        />
      </ul>
    </section>
  </div>
</template>

<style scoped>
.unotif__groups {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}

.unotif__group {
  display: flex;
  flex-direction: column;
}

.unotif__group-head {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  padding-bottom: var(--space-4);
  border-bottom: var(--control-stroke) solid var(--border);
}

.unotif__list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
}
</style>
