<script setup lang="ts">
import { computed, type Component } from 'vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { isTerminalPageError, type AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';

export type AppPageWidth = 'standard' | 'wide' | 'narrow' | 'full';

interface Props {
  width?: AppPageWidth;
  as?: 'section' | 'div' | 'article';
  /** Content within an existing page or dialog shares layout and states without a page frame. */
  embedded?: boolean;
  compact?: boolean;
  compactStates?: boolean;
  /** For title-only headers when persistent navigation already names the page. */
  headerVisuallyHidden?: boolean;
  /** Fit a body to the available height below its toolbar. */
  containedBody?: boolean;
  loading?: boolean;
  loadingVariant?: 'text' | 'card' | 'list' | 'table';
  loadingLines?: number;
  loadingRows?: number;
  loadingColumns?: number;
  error?: string | null;
  errorKind?: AppErrorKind;
  errorTitle?: string;
  empty?: string | null;
  searchEmpty?: string | null;
  emptyDescription?: string;
  emptyIcon?: Component;
}

const props = withDefaults(defineProps<Props>(), {
  width: 'standard',
  as: 'section',
  embedded: false,
  compact: false,
  headerVisuallyHidden: false,
  containedBody: false,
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

const emit = defineEmits<{ retry: []; 'clear-search': [] }>();
const blocked = computed(() => isTerminalPageError(props.errorKind));
</script>

<template>
  <component
    :is="props.as"
    :data-app-contained-body="props.containedBody ? '' : undefined"
    :class="[
      props.embedded ? 'app-page-content' : ['app-page', `app-page--${props.width}`],
      { 'app-page--compact': props.compact, 'app-page--contained': props.containedBody },
    ]"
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
    <AppContentState
      :loading="props.loading"
      :loading-variant="props.loadingVariant"
      :loading-lines="props.loadingLines"
      :loading-rows="props.loadingRows"
      :loading-columns="props.loadingColumns"
      spaced-loading
      :error="props.error"
      :error-kind="props.errorKind"
      :error-title="props.errorTitle"
      :empty="props.empty"
      :search-empty="props.searchEmpty"
      :empty-description="props.emptyDescription"
      :empty-icon="props.emptyIcon"
      :compact="props.compactStates"
      retry
      @retry="emit('retry')"
      @clear-search="emit('clear-search')"
    >
      <template
        v-if="$slots.loading"
        #loading
      >
        <slot name="loading" />
      </template>
      <template
        v-if="$slots.error"
        #error
      >
        <slot name="error" />
      </template>
      <template
        v-if="$slots.empty"
        #empty
      >
        <slot name="empty" />
      </template>
      <template
        v-if="$slots['empty-action']"
        #empty-action
      >
        <slot name="empty-action" />
      </template>
      <div
        v-if="props.containedBody"
        class="app-page__contained-body"
      >
        <slot />
      </div>
      <slot v-else />
    </AppContentState>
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
.app-page,
.app-page-content {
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
.app-page__footer {
  min-width: 0;
}

.app-page--contained {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  block-size: max(0px, var(--app-layout-content-block-size, 100dvh));
  min-block-size: min-content;
}

.app-page__contained-body {
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  min-block-size: min-content;
  min-inline-size: 0;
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
