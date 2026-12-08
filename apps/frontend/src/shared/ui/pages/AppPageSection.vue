<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';

interface Props {
  title?: string;
  description?: string;
  headingLevel?: 2 | 3 | 4;
  titleClass?: string;
  padding?: 'compact' | 'default' | 'large';
}

const props = withDefaults(defineProps<Props>(), {
  title: undefined,
  description: undefined,
  headingLevel: 2,
  titleClass: undefined,
  padding: 'default',
});
</script>

<template>
  <AppCard
    as="section"
    :padding="props.padding"
    class="app-page-section"
  >
    <header
      v-if="props.title || props.description || $slots.actions"
      class="app-page-section__header"
    >
      <div class="app-page-section__copy">
        <component
          :is="`h${props.headingLevel}`"
          v-if="props.title"
          class="app-page-section__title"
          :class="props.titleClass"
        >
          {{ props.title }}
        </component>
        <p
          v-if="props.description"
          class="app-page-section__description"
        >
          {{ props.description }}
        </p>
      </div>
      <div
        v-if="$slots.actions"
        class="app-page-section__actions"
      >
        <slot name="actions" />
      </div>
    </header>
    <div class="app-page-section__body">
      <slot />
    </div>
    <footer
      v-if="$slots.footer"
      class="app-page-section__footer"
    >
      <slot name="footer" />
    </footer>
  </AppCard>
</template>

<style scoped>
.app-page-section {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  min-width: 0;
}

.app-page-section__header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-8) var(--space-16);
  min-width: 0;
}

.app-page-section__copy {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
  flex: 1 1 240px;
}

.app-page-section__title {
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--text-1);
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  transition: var(--theme-transition);
}

.app-page-section__description {
  max-width: 72ch;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-page-section__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}

.app-page-section__body {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-12);
  min-width: 0;
}

.app-page-section__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
  padding-top: var(--space-12);
  border-top: 1px solid var(--border);
  transition: var(--theme-transition);
}
</style>
