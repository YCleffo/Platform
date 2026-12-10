<script setup lang="ts">
import { computed, type Component } from 'vue';
import { useI18n } from 'vue-i18n';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState, {
  isTerminalPageError,
  type AppErrorKind,
} from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';

export type AppPageWidth = 'standard' | 'wide' | 'narrow' | 'full';

interface Props {
  width?: AppPageWidth;
  as?: 'section' | 'div' | 'article';
  compact?: boolean;
  compactStates?: boolean;
  /** For title-only headers when persistent navigation already names the page. */
  headerVisuallyHidden?: boolean;
  loading?: boolean;
  loadingVariant?: 'text' | 'card' | 'list' | 'table';
  loadingLines?: number;
  loadingRows?: number;
  loadingColumns?: number;
  error?: string | null;
  errorKind?: AppErrorKind;
  errorTitle?: string;
  empty?: string | null;
  emptyDescription?: string;
  emptyIcon?: Component;
}

const props = withDefaults(defineProps<Props>(), {
  width: 'standard',
  as: 'section',
  compact: false,
  headerVisuallyHidden: false,
  loading: false,
  loadingVariant: 'card',
  loadingLines: 3,
  loadingRows: 4,
  loadingColumns: 4,
  error: null,
  errorKind: undefined,
  errorTitle: undefined,
  empty: null,
  emptyDescription: undefined,
  emptyIcon: undefined,
});

const emit = defineEmits<{ retry: [] }>();
const { t } = useI18n();
const blocked = computed(() => isTerminalPageError(props.errorKind));
</script>

<template>
  <component
    :is="props.as"
    class="app-page"
    :class="[`app-page--${props.width}`, { 'app-page--compact': props.compact }]"
  >
    <div
      v-if="$slots.header"
      class="app-page__header"
      :class="{ 'visually-hidden': props.headerVisuallyHidden }"
    >
      <slot
        name="header"
        :blocked="blocked"
      />
    </div>
    <slot
      v-if="!blocked"
      name="navigation"
    />
    <div
      v-if="$slots.toolbar && !blocked"
      class="app-page__toolbar"
    >
      <slot name="toolbar" />
    </div>
    <div
      v-if="props.loading && !blocked"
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
      v-else-if="props.error || props.errorKind"
      :kind="props.errorKind"
      :title="props.errorTitle"
      :message="props.error ?? undefined"
      :compact="props.compactStates"
      retry
      @retry="emit('retry')"
    >
      <slot
        v-if="props.errorKind !== 'access-denied'"
        name="error"
      />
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
      :compact="props.compactStates"
    >
      <slot name="empty-action" />
    </AppEmptyState>
    <slot v-else />
    <slot
      v-if="!blocked"
      name="overlays"
    />
    <footer
      v-if="$slots.footer && !blocked"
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
  gap: var(--gap-blocks);
  width: 100%;
  min-width: 0;
  margin-inline: auto;
  align-items: start;
}

.app-page__header:not(.visually-hidden):has(> .visually-hidden:only-child) {
  display: contents;
}

.app-page--standard {
  max-inline-size: var(--page-width-standard);
}

.app-page--wide {
  max-inline-size: var(--page-width-wide);
}

.app-page--narrow {
  max-inline-size: var(--page-width-narrow);
}

.app-page--full {
  max-inline-size: var(--app-shell-max-width);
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

.app-page__footer:empty {
  display: none;
}

.app-page__header:has(> .app-page-header.visually-hidden) {
  display: contents;
}

.app-page--compact {
  gap: calc(var(--gap-blocks) * 0.75);
}
</style>
