<script setup lang="ts">
export interface AppMetadataItem {
  key?: string;
  label: string;
  value?: string | number | null;
  mono?: boolean;
  full?: boolean;
}

interface Props {
  items: readonly AppMetadataItem[];
  columns?: 1 | 2 | 3;
  label?: string;
}

const props = withDefaults(defineProps<Props>(), {
  columns: 2,
  label: undefined,
});
</script>

<template>
  <dl
    class="app-metadata-list"
    :class="`app-metadata-list--${props.columns}`"
    :aria-label="props.label"
  >
    <div
      v-for="(item, index) in props.items"
      :key="item.key ?? `${item.label}-${index}`"
      class="app-metadata-list__row"
      :class="{ 'app-metadata-list__row--full': item.full }"
    >
      <dt class="app-metadata-list__label">{{ item.label }}</dt>
      <dd
        class="app-metadata-list__value"
        :class="{ 'app-metadata-list__value--mono': item.mono }"
      >
        <slot
          name="value"
          :item="item"
          :value="item.value"
        >
          {{ item.value ?? '—' }}
        </slot>
      </dd>
    </div>
  </dl>
</template>

<style scoped>
.app-metadata-list {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-8) var(--space-20);
  min-width: 0;
}

.app-metadata-list__row {
  display: grid;
  gap: var(--space-2);
  min-width: 0;
}

.app-metadata-list__label {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  letter-spacing: var(--type-body-caption-tracking);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-metadata-list__value {
  margin: 0;
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-metadata-list__value--mono {
  font-family: var(--font-mono);
}

@media (min-width: 768px) {
  .app-metadata-list--2,
  .app-metadata-list--3 {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .app-metadata-list--3 {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }

  .app-metadata-list__row--full {
    grid-column: 1 / -1;
  }
}
</style>
