<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppSearchOption from '@/shared/ui/fields/AppSearchOption.vue';
import type { ChatMessageSearchHit } from './chatApi';
import { chatT } from './chatI18n';

defineProps<{
  items: ChatMessageSearchHit[];
  query: string;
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
    class="uchat__search chat-message-search-results"
  >
    <div class="uchat__header-meta">{{ chatT('searchMessagesTitle') }}</div>
    <AppContentState
      :loading="loading"
      :error="error"
      :empty="empty ? chatT('noSearchResults') : null"
      compact
    >
      <template #loading>
        <p class="uchat__search-state">{{ chatT('loadingMessages') }}</p>
      </template>
    </AppContentState>
    <AppSearchOption
      v-for="hit in items"
      :key="hit.id"
      :title="`${hit.roomTitle} — ${personLabel(hit.senderName)}`"
      :snippet="hit.body"
      :query="query"
      compact
      @select="emit('jump', hit.roomId, hit.id)"
    />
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

<style scoped>
.chat-message-search-results {
  display: grid;
  gap: var(--space-4);
}
</style>
