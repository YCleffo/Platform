<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import type { ChatMessageSearchHit } from './chatApi';
import { chatT } from './chatI18n';

defineProps<{
  items: ChatMessageSearchHit[];
  loading: boolean;
  loadingMore: boolean;
  hasMore: boolean;
  error: string;
  empty: boolean;
}>();

const emit = defineEmits<{
  jump: [roomId: string, messageId: string];
  'load-more': [];
}>();
</script>

<template>
  <div
    v-if="items.length > 0 || loading || empty || error"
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
      v-else-if="error"
      class="uchat__search-state"
      role="alert"
    >
      {{ error }}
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
    <AppButton
      v-if="!error && hasMore"
      variant="ghost"
      :disabled="loadingMore"
      @click="emit('load-more')"
    >
      {{ loadingMore ? chatT('loadingMessages') : chatT('loadMoreSearchResults') }}
    </AppButton>
  </div>
</template>
