<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { planFeatureEntries } from './features';
import PlanFeatureValue from './PlanFeatureValue.vue';

const props = defineProps<{ features: Record<string, unknown> }>();
const { t, te } = useI18n();
const entries = computed(() => planFeatureEntries(props.features));
</script>

<template>
  <dl
    v-if="entries.length"
    class="plan-feature-list"
  >
    <div
      v-for="entry in entries"
      :key="entry.code"
      class="plan-feature-list__row"
    >
      <dt>
        {{ te(`planFeatures.${entry.code}`) ? t(`planFeatures.${entry.code}`) : entry.label }}
      </dt>
      <dd><PlanFeatureValue :entry="entry" /></dd>
    </div>
  </dl>
  <p
    v-else
    class="plan-feature-list__empty"
  >
    {{ $t('catalog.noFeatures') }}
  </p>
</template>

<style scoped>
.plan-feature-list {
  margin: 0;
}
.plan-feature-list__row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) fit-content(48%);
  align-items: center;
  gap: var(--space-12);
  padding-block: var(--space-6);
}
.plan-feature-list__row + .plan-feature-list__row {
  border-block-start: 1px solid var(--border);
}
.plan-feature-list dt,
.plan-feature-list__empty {
  color: var(--text-2);
  overflow-wrap: anywhere;
}
.plan-feature-list dd {
  margin: 0;
  text-align: end;
  overflow-wrap: anywhere;
}
</style>
