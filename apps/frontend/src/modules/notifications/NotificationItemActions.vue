<script setup lang="ts">
import type { NotificationItem } from '@/shared/api/notificationsApi';
import AppButton from '@/shared/ui/actions/AppButton.vue';

defineProps<{
  item: NotificationItem;
  fileName?: string;
  targetAvailable: boolean;
  preview?: boolean;
}>();

const emit = defineEmits<{ open: []; 'mark-read': [] }>();
</script>

<template>
  <AppButton
    v-if="
      preview
        ? targetAvailable && item.resourceAvailable !== false
        : item.resourcePath || item.roomId
    "
    icon="external-link"
    :label="$t('workspace.notificationsOpenTarget')"
    :aria-description="fileName"
    size="s"
    :variant="preview ? 'ghost' : 'secondary'"
    :disabled="item.resourceAvailable === false || !targetAvailable"
    data-testid="notif-open-target"
    @click="emit('open')"
  />
  <AppButton
    v-if="
      !item.readAt &&
      !item.archivedAt &&
      (!preview || !targetAvailable || item.resourceAvailable === false)
    "
    icon="check"
    :label="$t('workspace.notificationsMarkRead')"
    :aria-description="fileName"
    size="s"
    variant="ghost"
    data-testid="notif-mark-read"
    @click="emit('mark-read')"
  />
</template>
