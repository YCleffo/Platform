<script setup lang="ts">
import { ref } from 'vue';
import { useOverflowMotion } from '@/shared/composables/useOverflowMotion';

interface Props {
  label?: string;
  align?: 'start' | 'between';
  equalFilters?: boolean;
  inlineFilters?: boolean | 'grouped';
  navigationBelow?: boolean;
  animateOverflow?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  label: undefined,
  align: 'between',
  equalFilters: false,
  inlineFilters: false,
  navigationBelow: false,
  animateOverflow: false,
});
const root = ref<HTMLElement | null>(null);
useOverflowMotion(() => (props.animateOverflow ? root.value : null));
</script>

<template>
  <div
    ref="root"
    class="app-toolbar"
    :class="[
      `app-toolbar--${props.align}`,
      {
        'app-toolbar--inline': props.inlineFilters,
        'app-toolbar--grouped': props.inlineFilters === 'grouped',
        'app-toolbar--overflow-motion': props.animateOverflow,
      },
    ]"
    :role="props.label ? 'group' : undefined"
    :aria-label="props.label"
  >
    <div
      v-if="$slots.start"
      class="app-toolbar__start"
    >
      <slot name="start" />
    </div>
    <div
      v-if="$slots.filters"
      class="app-toolbar__filters"
      :class="{ 'app-toolbar__filters--equal': props.equalFilters }"
    >
      <slot name="filters" />
    </div>
    <template
      v-for="region in props.navigationBelow
        ? ['actions', 'navigation']
        : ['navigation', 'actions']"
      :key="region"
    >
      <div
        v-if="$slots[region]"
        :class="[
          `app-toolbar__${region}`,
          { 'app-toolbar__navigation--below': region === 'navigation' && props.navigationBelow },
        ]"
      >
        <slot :name="region" />
      </div>
    </template>
    <div
      v-if="$slots.summary"
      class="app-toolbar__summary"
    >
      <slot name="summary" />
    </div>
  </div>
</template>

<style scoped>
.app-toolbar {
  container-type: inline-size;
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--space-10) var(--space-12);
  min-width: 0;
}

.app-toolbar--between {
  justify-content: space-between;
}

.app-toolbar--start {
  justify-content: flex-start;
}

.app-toolbar__start,
.app-toolbar__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}

.app-toolbar__filters {
  display: flex;
  flex: 1 1 min(100%, 20rem);
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--space-12);
  min-width: 0;
}

.app-toolbar__filters--equal > :slotted(*) {
  flex: 1 1 min(100%, 12rem);
  min-inline-size: 0;
}

.app-toolbar--inline {
  align-items: center;
  column-gap: var(--space-8);
}

.app-toolbar--grouped,
.app-toolbar--inline:has(> .app-toolbar__filters--equal) {
  align-items: flex-end;
}

.app-toolbar--overflow-motion {
  position: relative;
  align-content: start;
  animation-duration: var(--motion-enter-duration);
  animation-timing-function: var(--motion-ease);
}

.app-toolbar--inline .app-toolbar__filters {
  flex-basis: var(--space-64);
}

@container (max-width: 35rem) {
  .app-toolbar--grouped .app-toolbar__filters {
    flex-basis: 100%;
  }
}

@container (max-width: 57rem) {
  .app-toolbar--grouped:has(.app-toolbar__navigation) .app-toolbar__filters {
    flex-basis: 100%;
  }
}

.app-toolbar--inline .app-toolbar__actions {
  width: auto;
  margin-inline-start: auto;
}

.app-toolbar__navigation {
  min-width: 0;
}

.app-toolbar__navigation--below {
  flex-basis: 100%;
}

.app-toolbar__summary {
  flex: 1 0 100%;
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  transition: var(--theme-transition);
}

.app-toolbar__summary:has(> [hidden]:only-child) {
  display: none;
}

@container (max-width: 42rem) {
  .app-toolbar__filters {
    flex-basis: 100%;
    align-items: stretch;
    gap: var(--space-8);
  }

  .app-toolbar__actions {
    width: 100%;
  }
}
</style>
