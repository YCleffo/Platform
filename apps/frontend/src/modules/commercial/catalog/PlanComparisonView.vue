<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Check } from '@/shared/ui/icons';
import type { Plan, PlanPrice } from '@/shared/types';
import { formatMoney } from '@/shared/formatting/money';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import type { AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import { comparisonRows, latestPlans } from './comparison';
import type { PlanComparisonRow } from './comparison';
import { usePlanCatalog } from './usePlanCatalog';
import { usePlanTarget } from './planTarget';

const { plans, loading, errorMessage, load } = usePlanCatalog();
const target = usePlanTarget();
const { t, locale } = useI18n();

const comparedPlans = computed(() => latestPlans(plans.value));
const rows = computed(() => comparisonRows(comparedPlans.value));

const columns = computed<AppDataTableColumn<PlanComparisonRow>[]>(() => [
  { key: 'feature', label: t('plans.feature') },
  ...comparedPlans.value.map((plan, index) => ({
    key: `plan-${plan.id}`,
    label: plan.name,
    value: (row: PlanComparisonRow) => row.values[index] ?? null,
  })),
]);

const rowKey = (row: PlanComparisonRow): string => row.code;

function periodLabel(period: string): string {
  const key = `catalog.period_${period}`;
  const translated = t(key);
  return translated === key ? period : translated;
}

function priceText(price: PlanPrice): string {
  return `${formatMoney(price.amount_minor, price.currency, locale.value)} / ${periodLabel(price.billing_period)}`;
}

function detailTarget(plan: Plan) {
  return { name: 'plan-detail', params: { code: plan.code } };
}
</script>

<template>
  <AppCollectionPage
    class="plans"
    :title="$t('plans.compareTitle')"
    :description="$t('plans.compareSubtitle')"
    width="wide"
    title-class="plans__title"
    :loading="loading"
    :error="errorMessage"
    :empty="comparedPlans.length === 0 ? $t('catalog.noPlans') : null"
    :show-pagination="false"
    @retry="load"
  >
    <template #header-actions>
      <AppButton
        variant="secondary"
        :to="{ name: 'catalog' }"
      >
        {{ $t('plans.backToCatalog') }}
      </AppButton>
    </template>

    <AppDataTable
      :columns="columns"
      :rows="rows"
      :row-key="rowKey"
      table-class="plans__table"
      :label="$t('plans.compareTitle')"
      framed
      sticky-header
      min-width="760px"
    >
      <template #cell-feature="{ row }">
        <span class="plans__feature">{{ row.label }}</span>
      </template>

      <template
        v-for="plan in comparedPlans"
        :key="`header-${plan.id}`"
        #[`header-plan-${plan.id}`]
      >
        <div class="plans__plan-head">
          <div class="plans__plan-name">{{ plan.name }}</div>
          <div class="plans__plan-meta">v{{ plan.version }} · {{ plan.code }}</div>
          <ul
            v-if="plan.prices.length > 0"
            class="plans__prices"
          >
            <li
              v-for="price in plan.prices"
              :key="price.id"
            >
              {{ priceText(price) }}
            </li>
          </ul>
          <RouterLink
            class="plans__details"
            :to="detailTarget(plan)"
          >
            {{ $t('plans.viewDetails') }}
          </RouterLink>
          <RouterLink
            class="plans__cta"
            :to="target(plan)"
          >
            {{ $t('catalog.choosePlan') }}
          </RouterLink>
        </div>
      </template>

      <template
        v-for="(plan, index) in comparedPlans"
        :key="`cell-${plan.id}`"
        #[`cell-plan-${plan.id}`]="{ row }"
      >
        <span
          v-if="row.values[index]?.kind === 'included'"
          class="plans__included"
        >
          <Check
            :size="14"
            aria-hidden="true"
          />
          {{ $t('plans.included') }}
        </span>
        <span
          v-else-if="row.values[index]?.kind === 'value'"
          class="plans__value"
        >
          {{ row.values[index]?.value }}
        </span>
        <span
          v-else
          class="plans__na"
          :aria-label="$t('plans.notIncluded')"
        >
          —
        </span>
      </template>
    </AppDataTable>
  </AppCollectionPage>
</template>

<style scoped>
.plans__feature {
  color: var(--text-1);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.plans__plan-head {
  display: grid;
  gap: var(--space-2);
  min-width: 210px;
  white-space: normal;
  text-align: left;
}

.plans__plan-name {
  color: var(--text-1);
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  letter-spacing: var(--type-h3-tracking);
}

.plans__plan-meta,
.plans__prices {
  margin-top: var(--space-4);
  color: var(--text-3);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.plans__prices {
  display: grid;
  gap: var(--space-2);
  color: var(--accent-strong);
}

.plans__details {
  margin-top: var(--space-12);
  color: var(--accent-strong);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  text-decoration: underline;
  text-underline-offset: 3px;
}

.plans__cta {
  display: block;
  margin-top: var(--space-8);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--accent);
  color: var(--on-accent);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  text-align: center;
  text-decoration: none;
  transition: var(--theme-transition);
}

.plans__cta:hover {
  background: var(--accent-hover);
}

.plans__included {
  display: inline-flex;
  align-items: center;
  gap: var(--space-4);
  color: var(--success-text);
}

.plans__value {
  color: var(--text-1);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.plans__na {
  color: var(--text-3);
}
</style>
