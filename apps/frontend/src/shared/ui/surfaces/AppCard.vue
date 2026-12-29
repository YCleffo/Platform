<script setup lang="ts">
import { inject } from 'vue';
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { flatCardElevation } from './cardElevation';

const flat = inject(flatCardElevation, false);
interface Props {
  interactive?: boolean;
  stacked?: boolean;
  heading?: string;
  headingAs?: 'h2' | 'h3' | 'p';
  padding?: 'list' | 'tight' | 'compact' | 'default' | 'large';
  as?: 'div' | 'article' | 'section' | 'aside' | 'form' | 'li' | 'figure' | 'details';
  to?: RouteLocationRaw;
}

withDefaults(defineProps<Props>(), {
  interactive: false,
  padding: 'default',
  headingAs: 'h3',
  as: 'div',
});
</script>

<template>
  <component
    :is="to === undefined ? as : RouterLink"
    :to="to"
    class="app-card"
    :class="[
      `app-card--${padding}`,
      {
        'app-card--interactive': interactive || to !== undefined,
        'app-card--link': to !== undefined,
        'app-card--flat': flat,
        'app-card--stacked': stacked || heading || $slots.heading || $slots.meta || $slots.actions,
      },
    ]"
  >
    <header
      v-if="heading || $slots.heading"
      class="app-card__header"
    >
      <slot name="leading" />
      <div class="app-card__identity">
        <component
          :is="headingAs"
          class="app-card__heading"
        >
          <slot name="heading">{{ heading }}</slot>
        </component>
        <slot name="subtitle" />
      </div>
      <div
        v-if="$slots.status || $slots['header-actions']"
        class="app-card__header-end"
      >
        <slot name="status" />
        <slot name="header-actions" />
      </div>
    </header>
    <slot />
    <div
      v-if="$slots.meta"
      class="app-card__meta"
    >
      <slot name="meta" />
    </div>
    <footer
      v-if="$slots.actions"
      class="app-card__actions"
    >
      <slot name="actions" />
    </footer>
  </component>
</template>

<style scoped>
.app-card {
  background: var(--card);
  border: var(--control-stroke) solid var(--card-outline);
  border-radius: var(--radius-card-m);
  box-shadow: var(--shadow-card);
  transition: var(--theme-transition);
}

.app-card--list {
  padding-inline: var(--space-8);
}

.app-card--tight {
  padding: var(--space-8);
}

.app-card--flat {
  box-shadow: none;
}

.app-card--stacked {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  min-inline-size: 0;
  overflow-wrap: anywhere;
}

.app-card__header,
.app-card__header-end,
.app-card__meta,
.app-card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  min-inline-size: 0;
  align-items: center;
}
.app-card__header {
  align-items: flex-start;
  justify-content: space-between;
}
.app-card__identity {
  flex: 1 1 min(100%, 8rem);
  min-inline-size: 0;
  display: grid;
  gap: var(--space-4);
}
.app-card__heading {
  margin: 0;
  overflow-wrap: anywhere;
}
.app-card__heading:is(p) {
  font-size: var(--type-body-large-emphasis-size);
  font-weight: var(--type-body-large-emphasis-weight);
  line-height: var(--type-body-large-emphasis-line);
  letter-spacing: var(--type-body-large-emphasis-tracking);
}
.app-card__actions {
  margin-block-start: auto;
}
.app-card--compact {
  padding: var(--pad-card-compact);
}

.app-card--default {
  padding: var(--pad-card-default);
}

.app-card--large {
  padding: var(--pad-card-large);
}

.app-card--interactive {
  transition: var(--theme-transition);
}

.app-card--interactive:hover {
  border-color: var(--card-outline-hover);
  transition: var(--theme-transition);
}

:where(.app-card--link) {
  display: block;
  color: inherit;
  text-decoration: none;
}

.app-card--link:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

@media (max-width: 767px) {
  .app-card--default {
    padding: var(--pad-card-compact);
  }
  .app-card--large {
    padding: var(--pad-card-default);
  }
}
</style>
