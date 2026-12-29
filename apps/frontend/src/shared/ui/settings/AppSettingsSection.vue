<script setup lang="ts">
import { computed } from 'vue';
import AppHelpButton from '@/shared/ui/actions/AppHelpButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { isTerminalPageError, type AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';

interface Props {
  title?: string;
  titleVisuallyHidden?: boolean;
  help?: string;
  headingLevel?: 2 | 3 | 4;
  padding?: 'tight' | 'compact' | 'default' | 'large';
  surface?: boolean;
  loading?: boolean;
  loadingVariant?: 'text' | 'card' | 'list' | 'table';
  loadingLines?: number;
  error?: string | null;
  errorKind?: AppErrorKind;
  empty?: string | null;
  searchEmpty?: string | null;
  emptyDescription?: string;
  retry?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  title: undefined,
  help: undefined,
  headingLevel: 2,
  padding: 'default',
  surface: true,
  loadingVariant: 'text',
  loadingLines: 3,
});
const emit = defineEmits<{ retry: []; 'clear-search': [] }>();
const blocked = computed(() => isTerminalPageError(props.errorKind));
</script>

<template>
  <component
    :is="props.surface ? AppCard : 'section'"
    v-bind="props.surface ? { as: 'section', padding: props.padding } : {}"
    class="app-settings-section"
  >
    <header
      v-if="props.title || props.help || $slots.description || $slots.actions || $slots.status"
      class="app-settings-section__header"
      :class="{
        'app-settings-section__header--hidden':
          props.titleVisuallyHidden &&
          !props.help &&
          !$slots.description &&
          !$slots.actions &&
          !$slots.status,
      }"
    >
      <div class="app-settings-section__heading">
        <component
          :is="`h${props.headingLevel}`"
          v-if="props.title"
          class="app-settings-section__title"
          :class="{ 'visually-hidden': props.titleVisuallyHidden }"
        >
          {{ props.title }}
        </component>
        <div
          v-if="!blocked && ($slots.actions || $slots.status)"
          class="app-settings-section__actions"
          :class="{ 'app-settings-section__actions--full': props.titleVisuallyHidden }"
        >
          <slot name="status" />
          <slot name="actions" />
        </div>
        <div
          v-if="$slots.description && !blocked"
          class="app-settings-section__description"
        >
          <slot name="description" />
        </div>
      </div>
      <AppHelpButton
        v-if="props.help"
        class="app-settings-section__help"
        :text="props.help"
        :context="props.title"
      />
    </header>
    <div class="app-settings-section__body">
      <slot
        v-if="!blocked"
        name="feedback"
      />
      <AppContentState
        :loading="props.loading"
        :loading-variant="props.loadingVariant"
        :loading-lines="props.loadingLines"
        :error="props.error"
        :error-kind="props.errorKind"
        :empty="props.empty"
        :search-empty="props.searchEmpty"
        :empty-description="props.emptyDescription"
        :retry="props.retry"
        compact
        @retry="emit('retry')"
        @clear-search="emit('clear-search')"
      >
        <slot />
        <template
          v-if="$slots['empty-action']"
          #empty-action
        >
          <slot name="empty-action" />
        </template>
      </AppContentState>
    </div>
    <footer
      v-if="$slots.footer && !blocked"
      class="app-settings-section__footer"
    >
      <slot name="footer" />
    </footer>
  </component>
</template>

<style scoped>
.app-settings-section {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-10);
  min-width: 0;
}

.app-settings-section__header {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: start;
  gap: var(--space-8);
}
.app-settings-section__header:not(:has(.app-settings-section__help)) {
  grid-template-columns: minmax(0, 1fr);
}

.app-settings-section__header--hidden {
  position: absolute;
  inline-size: 1px;
  block-size: 1px;
  overflow: hidden;
}

.app-settings-section__description {
  flex-basis: 100%;
  margin: 0;
  color: var(--text-2);
  overflow-wrap: anywhere;
}

.app-settings-section__heading {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8) var(--space-16);
  min-width: 0;
  align-self: center;
}

.app-settings-section__title {
  flex: 1 1 auto;
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--text-1);
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  transition: var(--theme-transition);
}
h2.app-settings-section__title {
  font-size: var(--type-h2-size);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
}

.app-settings-section__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
  margin-inline-start: auto;
}

.app-settings-section__actions--full {
  flex: 1 1 auto;
  flex-wrap: nowrap;
  inline-size: 100%;
  margin-inline-start: 0;
}

.app-settings-section__body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-width: 0;
}

.app-settings-section__body:has(> :not(.app-settings-row)) {
  row-gap: var(--gap-blocks);
}

.app-settings-section__body :slotted(.app-settings-row) {
  border-top: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}

.app-settings-section__body :slotted(.app-settings-row:first-child) {
  border-top: 0;
}

.app-settings-section__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}
</style>
