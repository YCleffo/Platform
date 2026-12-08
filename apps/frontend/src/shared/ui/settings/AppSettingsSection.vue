<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';

interface Props {
  title?: string;
  description?: string;
  headingLevel?: 2 | 3;
  padding?: 'compact' | 'default' | 'large';
}

const props = withDefaults(defineProps<Props>(), {
  title: undefined,
  description: undefined,
  headingLevel: 2,
  padding: 'default',
});
</script>

<template>
  <AppCard
    as="section"
    :padding="props.padding"
    class="app-settings-section"
  >
    <header
      v-if="props.title || props.description || $slots.actions"
      class="app-settings-section__header"
    >
      <div class="app-settings-section__copy">
        <component
          :is="`h${props.headingLevel}`"
          v-if="props.title"
          class="app-settings-section__title"
        >
          {{ props.title }}
        </component>
        <p
          v-if="props.description"
          class="app-settings-section__description"
        >
          {{ props.description }}
        </p>
      </div>
      <div
        v-if="$slots.actions"
        class="app-settings-section__actions"
      >
        <slot name="actions" />
      </div>
    </header>
    <div class="app-settings-section__body">
      <slot />
    </div>
    <footer
      v-if="$slots.footer"
      class="app-settings-section__footer"
    >
      <slot name="footer" />
    </footer>
  </AppCard>
</template>

<style scoped>
.app-settings-section {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  min-width: 0;
}

.app-settings-section__header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-8) var(--space-16);
  min-width: 0;
}

.app-settings-section__copy {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
  flex: 1 1 240px;
}

.app-settings-section__title {
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--text-1);
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  transition: var(--theme-transition);
}

.app-settings-section__description {
  max-width: 72ch;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-settings-section__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}

.app-settings-section__body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  min-width: 0;
}

.app-settings-section__body :slotted(.app-settings-row) {
  border-top: 1px solid var(--border);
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
