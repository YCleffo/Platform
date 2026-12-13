<script setup lang="ts">
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import type { ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';
import { roomLabel } from './chatLabels';

const open = defineModel<boolean>({ required: true });

defineProps<{
  rooms: ChatRoomSummary[];
}>();

const emit = defineEmits<{
  forward: [roomId: string];
}>();
</script>

<template>
  <AppDialog
    v-model="open"
    :title="chatT('forwardingTitle')"
    size="s"
  >
    <AppScrollArea
      v-slot="{ viewport }"
      overlay
      :label="chatT('forwardingTitle')"
    >
      <div
        v-bind="viewport"
        class="uchat__contact-list"
      >
        <AppButton
          v-for="room in rooms"
          :key="room.id"
          variant="ghost"
          align="start"
          leading-icon="forward"
          block
          @click="emit('forward', room.id)"
        >
          {{ roomLabel(room) }}
        </AppButton>
      </div>
    </AppScrollArea>
  </AppDialog>
</template>
