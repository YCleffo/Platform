<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppHelpButton from '@/shared/ui/actions/AppHelpButton.vue';

interface Props {
  as?: 'section' | 'article';
  title?: string;
  help?: string;
  headingLevel?: 2 | 3 | 4;
  titleClass?: string;
  padding?: 'compact' | 'default' | 'large';
}

const props = withDefaults(defineProps<Props>(), {
  as: 'section',
  title: undefined,
  help: undefined,
  headingLevel: 2,
  titleClass: undefined,
  padding: 'default',
});
</script>

<template>
  <AppCard
    :as="props.as"
    :padding="props.padding"
    class="app-page-section"
  >
    <header
      v-if="props.title || props.help || $slots.actions"
      class="app-page-section__header"
    >
      <component
        :is="`h${props.headingLevel}`"
        v-if="props.title"
        class="app-page-section__title"
        :class="props.titleClass"
      >
        {{ props.title }}
      </component>
      <div
        v-if="$slots.actions"
        class="app-page-section__actions"
      >
        <slot name="actions" />
      </div>
      <AppHelpButton
        v-if="props.help"
        :text="props.help"
        :context="props.title"
      />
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

.app-page-section__title {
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
  border-top: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}
</style>
