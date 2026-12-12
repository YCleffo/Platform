<script setup lang="ts">
import { computed, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import { comparisonPair, comparisonRows, latestPlans } from './comparison';
import { usePlanCatalog } from './usePlanCatalog';
import { usePlanTarget } from './planTarget';
import PlanFeatureValue from './PlanFeatureValue.vue';
import PlanPrices from './PlanPrices.vue';

const { plans, loading, errorMessage, load } = usePlanCatalog();
const target = usePlanTarget();
const { t, te } = useI18n();
const route = useRoute();
const router = useRouter();
const uid = useId();

const offers = computed(() => latestPlans(plans.value));
const pair = computed(() => comparisonPair(offers.value, route.query.plan, route.query.compare));
const planOptions = computed(() =>
  offers.value.map((plan) => ({ value: plan.id, label: plan.name })),
);
const rows = computed(() =>
  comparisonRows(pair.value).map((row) => {
    const key = `planFeatures.${row.code}`;
    return { ...row, label: te(key) ? t(key) : row.label };
  }),
);

function selectPlan(column: number, value: string | string[]): void {
  const chosen = offers.value.find((item) => item.id === value);
  const current = pair.value[column];
  if (!chosen || chosen.id === current?.id) return;
  const otherColumn = 1 - column;
  const other = pair.value[otherColumn];
  const replacement = chosen.id === other?.id ? current : other;
  const first = column === 0 ? chosen : replacement;
  const second = column === 1 ? chosen : replacement;
  void router.replace({
    query: { ...route.query, plan: first?.code, compare: second?.code },
    hash: route.hash,
  });
}
</script>

<template>
  <AppCollectionPage
    class="plans"
    :title="$t('plans.compareTitle')"
    width="standard"
    :back-to="{ name: 'catalog' }"
    :back-label="$t('plans.backToCatalog')"
    :loading="loading"
    :error="errorMessage"
    :empty="offers.length === 0 ? $t('catalog.noPlans') : null"
    :show-pagination="false"
    @retry="load"
  >
    <template #toolbar>
      <div
        v-if="pair.length"
        class="plans__pickers"
        role="group"
        :aria-label="$t('plans.compareTitle')"
      >
        <AppDropdown
          v-for="(plan, index) in pair"
          :id="index === 0 ? 'comparison-plan' : 'comparison-second-plan'"
          :key="index"
          :label="$t(index === 0 ? 'plans.firstPlan' : 'plans.secondPlan')"
          :model-value="plan.id"
          :options="planOptions"
          show-label
          @update:model-value="selectPlan(index, $event)"
        />
      </div>
    </template>

    <AppDataTable
      v-if="pair.length"
      table-class="plans__table"
      :label="$t('plans.compareTitle')"
      :focusable="false"
      fixed
      inner-rules
    >
      <template #structure>
        <thead>
          <tr>
            <th
              v-for="(plan, index) in pair"
              :id="`${uid}-plan-${index}`"
              :key="plan.id"
              scope="col"
            >
              {{ plan.name }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <th
              :id="`${uid}-prices`"
              :colspan="pair.length"
              scope="rowgroup"
            >
              {{ $t('plans.prices') }}
            </th>
          </tr>
          <tr>
            <td
              v-for="(plan, index) in pair"
              :key="plan.id"
              :headers="`${uid}-plan-${index} ${uid}-prices`"
            >
              <PlanPrices
                v-if="plan.prices.length"
                :prices="plan.prices"
              />
              <span v-else>—</span>
            </td>
          </tr>
        </tbody>
        <tbody
          v-for="(row, index) in rows"
          :key="row.code"
        >
          <tr>
            <th
              :id="`${uid}-feature-${index}`"
              :colspan="pair.length"
              scope="rowgroup"
            >
              {{ row.label }}
            </th>
          </tr>
          <tr>
            <td
              v-for="(plan, column) in pair"
              :key="plan.id"
              :headers="`${uid}-plan-${column} ${uid}-feature-${index}`"
            >
              <PlanFeatureValue :entry="row.values[column]" />
            </td>
          </tr>
        </tbody>
        <tfoot>
          <tr>
            <td
              v-for="(plan, index) in pair"
              :key="plan.id"
              :headers="`${uid}-plan-${index}`"
            >
              <AppButton
                class="plans__cta"
                size="s"
                block
                :label="$t('plans.choosePlanFor', { name: plan.name })"
                :to="target(plan)"
              >
                {{ $t('common.select') }}
              </AppButton>
            </td>
          </tr>
        </tfoot>
      </template>
    </AppDataTable>
  </AppCollectionPage>
</template>

<style scoped>
.plans__pickers {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--space-8);
  min-width: 0;
}
.plans__pickers > :only-child {
  grid-column: 1 / -1;
}
</style>
