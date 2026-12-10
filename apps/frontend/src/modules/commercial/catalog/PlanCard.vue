<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDivider from '@/shared/ui/surfaces/AppDivider.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { FileText } from '@/shared/ui/icons';
import type { Plan } from '@/shared/types';
import PlanFeatureList from './PlanFeatureList.vue';
import PlanPrices from './PlanPrices.vue';

defineProps<{ plan: Plan; target: RouteLocationRaw; comparable: boolean }>();
</script>

<template>
  <AppCard
    as="article"
    class="plan"
  >
    <header class="plan__header">
      <h2 class="plan__name">{{ plan.name }}</h2>
      <AppIconButton
        class="plan__details"
        size="s"
        variant="secondary"
        :label="$t('plans.viewDetailsFor', { name: plan.name })"
        :to="{ name: 'plan-detail', params: { code: plan.code } }"
      >
        <FileText :size="18" />
      </AppIconButton>
    </header>

    <PlanPrices
      :prices="plan.prices"
      featured
    />
    <AppDivider />
    <PlanFeatureList :features="plan.features" />
    <footer class="plan__actions">
      <AppButton
        class="plan__cta"
        :to="target"
        block
      >
        {{ $t('catalog.choosePlan') }}
      </AppButton>
      <AppButton
        v-if="comparable"
        class="plan__compare"
        variant="ghost"
        size="s"
        leading-icon="transfer-horizontal"
        :label="$t('plans.compareFor', { name: plan.name })"
        :to="{ name: 'plans', query: { plan: plan.code } }"
        block
      >
        {{ $t('plans.compare') }}
      </AppButton>
    </footer>
  </AppCard>
</template>

<style scoped>
.plan {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  min-width: 0;
}

.plan__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-8);
}

.plan__name {
  min-width: 0;
  overflow-wrap: anywhere;
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  letter-spacing: var(--type-h2-tracking);
}

.plan__actions {
  display: grid;
  gap: var(--space-4);
  margin-block-start: auto;
}
</style>
