<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import { planFeatureEntries } from './features';
import PlanFeatureValue from './PlanFeatureValue.vue';

const props = defineProps<{ features: Record<string, unknown> }>();
const { t, te } = useI18n();
const entries = computed(
  () => new Map(planFeatureEntries(props.features).map((entry) => [entry.code, entry])),
);
const items = computed(() =>
  Array.from(entries.value.values(), ({ code, label }) => ({
    key: code,
    label: te(`planFeatures.${code}`) ? t(`planFeatures.${code}`) : label,
  })),
);
</script>

<template>
  <AppMetadataList
    v-if="items.length"
    :items="items"
    :columns="1"
  >
    <template #value="{ item }">
      <PlanFeatureValue :entry="entries.get(item.key ?? '')" />
    </template>
  </AppMetadataList>
  <p
    v-else
    class="plan-feature-list__empty"
  >
    {{ $t('catalog.noFeatures') }}
  </p>
</template>

<style scoped>
.plan-feature-list__empty {
  color: var(--text-2);
  overflow-wrap: anywhere;
}
</style>
