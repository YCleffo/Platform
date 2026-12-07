<script setup lang="ts">
import type { ChatMessageSearchHit } from './chatApi';
import { chatT } from './chatI18n';

defineProps<{
  items: ChatMessageSearchHit[];
  loading: boolean;
  empty: boolean;
}>();

const emit = defineEmits<{
  jump: [roomId: string, messageId: string];
}>();
</script>

<template>
  <div
    v-if="items.length > 0 || loading || empty"
    class="uchat__search"
  >
    <div class="uchat__header-meta">{{ chatT('searchMessagesTitle') }}</div>
    <p
      v-if="loading"
      class="uchat__search-state"
      role="status"
    >
      {{ chatT('loadingMessages') }}
    </p>
    <p
      v-else-if="empty"
      class="uchat__search-state"
      role="status"
    >
      {{ chatT('noSearchResults') }}
    </p>
    <button
      v-for="hit in items"
      :key="hit.id"
      type="button"
      class="uchat__room-btn"
      @click="emit('jump', hit.roomId, hit.id)"
    >
      <strong>{{ hit.roomTitle }} — {{ hit.senderName }}</strong>
      <span class="uchat__room-preview">{{ hit.body }}</span>
    </button>
  </div>
</template>
