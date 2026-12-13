<script setup lang="ts">
import type { Component } from 'vue';
import AppStatusIcon from './AppStatusIcon.vue';

interface Props {
  title?: string;
  description?: string;
  icon?: Component;
  headingLevel?: 1 | 2 | 3;
  compact?: boolean;
}

withDefaults(defineProps<Props>(), {
  title: undefined,
  description: undefined,
  icon: undefined,
  headingLevel: undefined,
});
</script>

<template>
  <div
    class="app-empty"
    :class="{ 'app-empty--compact': compact }"
  >
    <AppStatusIcon
      :icon="icon"
      state="empty"
      :compact="compact"
    />
    <component
      :is="headingLevel ? `h${headingLevel}` : 'p'"
      v-if="title"
      class="app-empty__title"
    >
      {{ title }}
    </component>
    <p
      v-if="description"
      class="app-empty__description"
    >
      {{ description }}
    </p>
    <div
      v-if="$slots.default"
      class="app-empty__action"
    >
      <slot />
    </div>
  </div>
</template>

<style scoped>
.app-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-40) var(--space-16);
  text-align: center;
}

.app-empty--compact {
  padding: var(--space-12);
}

.app-empty__title {
  font-size: var(--type-body-large-emphasis-size);
  letter-spacing: var(--type-body-large-emphasis-tracking);
  line-height: var(--type-body-large-emphasis-line);
  font-weight: var(--type-body-large-emphasis-weight);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-empty__description {
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-empty__action {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  gap: var(--space-8);
  max-inline-size: 100%;
  margin-top: var(--space-8);
}
</style>
