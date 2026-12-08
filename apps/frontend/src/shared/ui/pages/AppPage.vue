<script setup lang="ts">
import type { Component } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';

export type AppPageWidth = 'standard' | 'wide' | 'narrow' | 'full';

interface Props {
  width?: AppPageWidth;
  as?: 'section' | 'div' | 'article';
  loading?: boolean;
  loadingVariant?: 'text' | 'card' | 'list' | 'table';
  loadingLines?: number;
  loadingRows?: number;
  loadingColumns?: number;
  error?: string | null;
  errorTitle?: string;
  empty?: string | null;
  emptyDescription?: string;
  emptyIcon?: Component;
}

const props = withDefaults(defineProps<Props>(), {
  width: 'standard',
  as: 'section',
  loading: false,
  loadingVariant: 'card',
  loadingLines: 3,
  loadingRows: 4,
  loadingColumns: 4,
  error: null,
  errorTitle: undefined,
  empty: null,
  emptyDescription: undefined,
  emptyIcon: undefined,
});

const emit = defineEmits<{ retry: [] }>();
const { t } = useI18n();
</script>

<template>
  <component
    :is="props.as"
    class="app-page"
    :class="`app-page--${props.width}`"
  >
    <div
      v-if="$slots.header"
      class="app-page__header"
    >
      <slot name="header" />
    </div>
    <div
      v-if="$slots.toolbar"
      class="app-page__toolbar"
    >
      <slot name="toolbar" />
    </div>
    <div
      v-if="props.loading"
      class="app-page__state"
      role="status"
      :aria-label="t('common.loading')"
    >
      <slot name="loading">
        <AppSkeleton
          :variant="props.loadingVariant"
          :lines="props.loadingLines"
          :rows="props.loadingRows"
          :columns="props.loadingColumns"
        />
      </slot>
    </div>
    <AppErrorState
      v-else-if="props.error"
      :title="props.errorTitle"
      :message="props.error"
    >
      <slot name="error">
        <AppButton
          variant="secondary"
          @click="emit('retry')"
        >
          {{ t('common.retry') }}
        </AppButton>
      </slot>
    </AppErrorState>
    <slot
      v-else-if="$slots.empty && props.empty"
      name="empty"
    />
    <AppEmptyState
      v-else-if="props.empty"
      :title="props.empty"
      :description="props.emptyDescription"
      :icon="props.emptyIcon"
    >
      <slot name="empty-action" />
    </AppEmptyState>
    <slot v-else />
    <footer
      v-if="$slots.footer"
      class="app-page__footer"
    >
      <slot name="footer" />
    </footer>
  </component>
</template>

<style scoped>
.app-page {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-20);
  width: 100%;
  min-width: 0;
  margin-inline: auto;
  align-items: start;
}

.app-page--standard {
  max-width: 1120px;
}

.app-page--wide {
  max-width: 1440px;
}

.app-page--narrow {
  max-width: 720px;
}

.app-page--full {
  max-width: none;
}

.app-page__header,
.app-page__toolbar,
.app-page__state,
.app-page__footer {
  min-width: 0;
}

.app-page__state {
  margin-block: var(--space-8);
}

@media (min-width: 768px) {
  .app-page {
    gap: var(--space-24);
  }
}
</style>
