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
    :heading="plan.name"
    heading-as="h2"
  >
    <template #header-actions>
      <AppIconButton
        class="plan__details"
        size="s"
        variant="secondary"
        :label="$t('plans.viewDetailsFor', { name: plan.name })"
        :to="{ name: 'plan-detail', params: { code: plan.code } }"
      >
        <FileText size="var(--icon-control)" />
      </AppIconButton>
    </template>

    <PlanPrices
      :prices="plan.prices"
      featured
    />
    <AppDivider />
    <PlanFeatureList :features="plan.features" />
    <template #actions>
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
    </template>
  </AppCard>
</template>
