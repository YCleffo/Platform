<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import type { ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';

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
    <div class="uchat__contact-list app-scroll-surface--compact">
      <AppButton
        v-for="room in rooms"
        :key="room.id"
        variant="ghost"
        block
        @click="emit('forward', room.id)"
      >
        {{ room.peerName || room.title }}
      </AppButton>
    </div>
    <template #footer>
      <AppButton
        variant="ghost"
        @click="open = false"
      >
        {{ chatT('cancelEdit') }}
      </AppButton>
    </template>
  </AppDialog>
</template>
