<script setup lang="ts">
interface Props {
  label?: string;
  align?: 'start' | 'between';
  equalFilters?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  label: undefined,
  align: 'between',
  equalFilters: false,
});
</script>

<template>
  <div
    class="app-toolbar"
    :class="`app-toolbar--${props.align}`"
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
    <div
      v-if="$slots.actions"
      class="app-toolbar__actions"
    >
      <slot name="actions" />
    </div>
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

.app-toolbar__filters--equal {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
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

@media (max-width: 767px) {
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
