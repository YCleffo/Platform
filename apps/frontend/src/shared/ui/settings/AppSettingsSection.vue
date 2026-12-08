<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';

interface Props {
  title?: string;
  headingLevel?: 2 | 3;
  padding?: 'compact' | 'default' | 'large';
}

const props = withDefaults(defineProps<Props>(), {
  title: undefined,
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
      v-if="props.title || $slots.actions"
      class="app-settings-section__header"
    >
      <component
        :is="`h${props.headingLevel}`"
        v-if="props.title"
        class="app-settings-section__title"
      >
        {{ props.title }}
      </component>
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
