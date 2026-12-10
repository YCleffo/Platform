<script setup lang="ts">
import { computed, onBeforeUnmount, watch } from 'vue';
import { setPlanMetadata } from '@/app/pageMetadata';
import { useRoute } from 'vue-router';
import { latestPlans } from './comparison';
import { usePlanCatalog } from './usePlanCatalog';
import { usePlanTarget } from './planTarget';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import PlanFeatureList from './PlanFeatureList.vue';
import PlanPrices from './PlanPrices.vue';

const route = useRoute();
const { plans, loading, errorMessage, load } = usePlanCatalog();
const target = usePlanTarget();
const code = computed(() => String(route.params.code ?? ''));
const plan = computed(() => latestPlans(plans.value).find((item) => item.code === code.value));
watch(
  [code, plan, loading, errorMessage],
  ([planCode, value, pending, error]) => {
    setPlanMetadata(
      value
        ? { code: planCode, name: value.name }
        : !pending && !error
          ? { code: planCode }
          : undefined,
    );
  },
  { immediate: true },
);
onBeforeUnmount(() => setPlanMetadata());
</script>

<template>
  <AppEntityPage
    class="plan-detail"
    width="narrow"
    :title="plan?.name ?? $t('plans.notFound')"
    :back-to="{ name: 'catalog' }"
    :back-label="$t('plans.backToCatalog')"
    :loading="loading"
    :error="errorMessage"
    :not-found="!loading && !errorMessage && plan === undefined"
    :not-found-message="$t('plans.notFoundText')"
    @retry="load"
  >
    <template
      v-if="plan"
      #actions
    >
      <AppButton
        class="plan-detail__cta"
        :to="target(plan)"
      >
        {{ $t('catalog.choosePlan') }}
      </AppButton>
    </template>

    <template #not-found-action>
      <AppButton
        variant="secondary"
        :to="{ name: 'catalog' }"
      >
        {{ $t('plans.backToCatalog') }}
      </AppButton>
    </template>

    <AppPageSection
      v-if="plan?.prices.length"
      :title="$t('plans.prices')"
    >
      <PlanPrices
        :prices="plan.prices"
        featured
      />
    </AppPageSection>

    <AppPageSection
      v-if="plan"
      :title="$t('catalog.features')"
    >
      <PlanFeatureList :features="plan.features" />
    </AppPageSection>
  </AppEntityPage>
</template>
