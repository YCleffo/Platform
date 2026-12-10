<script setup lang="ts">
import { computed } from 'vue';
import { latestPlans } from './comparison';
import { usePlanCatalog } from './usePlanCatalog';
import { usePlanTarget } from './planTarget';
import PlanCard from './PlanCard.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';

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
      <div class="catalog__grid">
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

    <div class="catalog__grid">
      <PlanCard
        v-for="plan in offers"
        :key="plan.id"
        :plan="plan"
        :target="planTarget(plan)"
        :comparable="offers.length > 1"
      />
    </div>
  </AppCollectionPage>
</template>

<style scoped>
.catalog__grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  min-width: 0;
}

@media (min-width: 768px) {
  .catalog__grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--space-20);
  }
}

@media (min-width: 1024px) {
  .catalog__grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}
</style>
