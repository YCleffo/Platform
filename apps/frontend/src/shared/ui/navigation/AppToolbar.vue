<script setup lang="ts">
interface Props {
  label?: string;
  align?: 'start' | 'between';
}

const props = withDefaults(defineProps<Props>(), {
  label: undefined,
  align: 'between',
});
</script>

<template>
  <div
    class="app-toolbar"
    :class="`app-toolbar--${props.align}`"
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
  flex: 1 1 320px;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--space-12);
  min-width: 0;
}

.app-toolbar__summary {
  flex: 1 0 100%;
  min-width: 0;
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
  }

  .app-toolbar__actions {
    width: 100%;
  }
}
</style>
