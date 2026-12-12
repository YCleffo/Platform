<script setup lang="ts">
import type { Component } from 'vue';
import { useI18n } from 'vue-i18n';
import AppEmptyState from './AppEmptyState.vue';
import AppSearchEmptyAction from './AppSearchEmptyAction.vue';
import AppErrorState, { isTerminalPageError, type AppErrorKind } from './AppErrorState.vue';
import AppSkeleton from './AppSkeleton.vue';

withDefaults(
  defineProps<{
    loading?: boolean;
    loadingVariant?: 'text' | 'card' | 'list' | 'table';
    loadingLines?: number;
    loadingRows?: number;
    loadingColumns?: number;
    spacedLoading?: boolean;
    error?: string | null;
    errorKind?: AppErrorKind;
    errorTitle?: string;
    retry?: boolean;
    empty?: string | null;
    searchEmpty?: string | null;
    allowGlobalSearch?: boolean;
    emptyDescription?: string;
    emptyIcon?: Component;
    compact?: boolean;
    stateClass?: string;
  }>(),
  { loadingVariant: 'card', allowGlobalSearch: true },
);
const emit = defineEmits<{ retry: []; 'clear-search': [] }>();
const { t } = useI18n();
</script>

<template>
  <div
    v-if="loading && !isTerminalPageError(errorKind)"
    class="app-content-state__loading"
    :class="[stateClass, { 'app-content-state__loading--spaced': spacedLoading }]"
    role="status"
    :aria-label="t('common.loading')"
  >
    <slot name="loading">
      <AppSkeleton
        :variant="loadingVariant"
        :lines="loadingLines"
        :rows="loadingRows"
        :columns="loadingColumns"
      />
    </slot>
  </div>
  <AppErrorState
    v-else-if="error || errorKind"
    :class="stateClass"
    :kind="errorKind"
    :title="errorTitle"
    :message="error ?? undefined"
    :compact="compact"
    :retry="retry"
    @retry="emit('retry')"
  >
    <slot
      v-if="errorKind !== 'access-denied'"
      name="error"
    />
  </AppErrorState>
  <AppEmptyState
    v-else-if="searchEmpty"
    :class="stateClass"
    :title="searchEmpty"
    :compact="compact"
  >
    <AppSearchEmptyAction
      :page-search="allowGlobalSearch"
      @clear="emit('clear-search')"
    />
  </AppEmptyState>
  <template v-else-if="empty">
    <slot name="empty">
      <AppEmptyState
        :class="stateClass"
        :title="empty"
        :description="emptyDescription"
        :icon="emptyIcon"
        :compact="compact"
      >
        <template
          v-if="$slots['empty-action']"
          #default
        >
          <slot name="empty-action" />
        </template>
      </AppEmptyState>
    </slot>
  </template>
  <slot v-else />
</template>

<style scoped>
.app-content-state__loading {
  min-width: 0;
}

.app-content-state__loading--spaced {
  margin-block: var(--space-8);
}
</style>
