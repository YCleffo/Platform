<script setup lang="ts">
import { computed } from 'vue';
import { latestPlans } from './comparison';
import { usePlanCatalog } from './usePlanCatalog';
import { usePlanTarget } from './planTarget';
import PlanCard from './PlanCard.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';

const { plans, loading, errorMessage, load } = usePlanCatalog();
const planTarget = usePlanTarget();
const offers = computed(() => latestPlans(plans.value));
</script>

<template>
  <AppCollectionPage
    class="catalog"
    :title="$t('catalog.title')"
    header-visually-hidden
    width="standard"
    :loading="loading"
    :error="errorMessage"
    :empty="plans.length === 0 ? $t('catalog.noPlans') : null"
    :show-pagination="false"
    @retry="load"
  >
    <template #loading>
      <div class="app-card-grid">
        <AppCard
          v-for="i in 3"
          :key="i"
          padding="default"
        >
          <AppSkeleton
            variant="card"
            :lines="2"
          />
        </AppCard>
      </div>
    </template>

    <div class="app-card-grid">
      <PlanCard
        v-for="plan in offers"
        :key="plan.id"
        :plan="plan"
        :target="planTarget(plan)"
        :comparable="offers.length > 1"
      />
    </div>
    <template #footer>
      <AppButton
        variant="text"
        :to="{ name: 'platform' }"
      >
        {{ $t('platform.about') }}
      </AppButton>
      <AppButton
        variant="text"
        :to="{ name: 'legal' }"
      >
        {{ $t('billing.legal') }}
      </AppButton>
    </template>
  </AppCollectionPage>
</template>
