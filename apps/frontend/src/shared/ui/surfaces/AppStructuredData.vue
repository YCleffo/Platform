<script setup lang="ts">
import { computed } from 'vue';
import AppMetadataList from './AppMetadataList.vue';

const props = withDefaults(
  defineProps<{
    data: unknown;
    depth?: number;
    maxDepth?: number;
    field?: string;
    fieldLabel?: (field: string) => string;
    formatValue?: (value: unknown, field?: string) => unknown;
  }>(),
  { depth: 0, maxDepth: Infinity },
);

const array = computed<readonly unknown[]>(() => (Array.isArray(props.data) ? props.data : []));
const record = computed(() => {
  const { data } = props;
  return data !== null && typeof data === 'object' && !Array.isArray(data)
    ? (data as Record<string, unknown>)
    : null;
});
const showRawRecord = computed(() => record.value !== null && props.depth >= props.maxDepth);
const fields = computed(() =>
  record.value && !showRawRecord.value
    ? Object.keys(record.value).map((key) => ({ key, label: props.fieldLabel?.(key) ?? key }))
    : [],
);
const text = computed(() => {
  // At the record depth limit, show the complete raw value without expanding its fields.
  if (showRawRecord.value) return props.data;
  return props.formatValue ? props.formatValue(props.data, props.field) : props.data;
});
</script>

<template>
  <div class="app-structured-data">
    <ul
      v-if="array.length"
      class="app-structured-data__array"
    >
      <li
        v-for="(item, index) in array"
        :key="index"
      >
        <AppStructuredData
          :data="item"
          :depth="depth + 1"
          :max-depth="maxDepth"
          :field-label="fieldLabel"
          :format-value="formatValue"
        />
      </li>
    </ul>
    <AppMetadataList
      v-else-if="fields.length"
      :class="{ 'app-structured-data__fields--nested': field !== undefined }"
      :items="fields"
      :columns="1"
    >
      <template #value="{ item }">
        <AppStructuredData
          v-if="item.key !== undefined"
          :data="record?.[item.key]"
          :depth="depth + 1"
          :max-depth="maxDepth"
          :field="item.key"
          :field-label="fieldLabel"
          :format-value="formatValue"
        />
      </template>
    </AppMetadataList>
    <span
      v-else
      class="app-structured-data__text"
    >
      {{ text }}
    </span>
  </div>
</template>

<style scoped>
.app-structured-data {
  min-width: 0;
}

.app-structured-data__array {
  display: grid;
  gap: var(--space-8);
  min-width: 0;
  margin: 0;
  padding-inline-start: min(var(--space-16), 5%);
}

.app-structured-data__fields--nested {
  padding-inline-start: min(var(--space-12), 5%);
  border-inline-start: var(--control-stroke) solid var(--border);
}

.app-structured-data__text {
  overflow-wrap: anywhere;
  white-space: pre-wrap;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
}
</style>
