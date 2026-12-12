<script setup lang="ts">
import { inject } from 'vue';
import { flatCardElevation } from './cardElevation';

const flat = inject(flatCardElevation, false);
interface Props {
  interactive?: boolean;
  stacked?: boolean;
  padding?: 'tight' | 'compact' | 'default' | 'large';
  as?: 'div' | 'article' | 'section' | 'aside' | 'form' | 'li' | 'figure' | 'details';
}

withDefaults(defineProps<Props>(), {
  interactive: false,
  padding: 'default',
  as: 'div',
});
</script>

<template>
  <component
    :is="as"
    class="app-card"
    :class="[
      `app-card--${padding}`,
      {
        'app-card--interactive': interactive,
        'app-card--flat': flat,
        'app-card--stacked': stacked,
      },
    ]"
  >
    <slot />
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
@media (max-width: 767px) {
  .app-card--default {
    padding: var(--pad-card-compact);
  }
  .app-card--large {
    padding: var(--pad-card-default);
  }
}
</style>
