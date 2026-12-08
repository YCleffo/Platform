<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Check, Tag } from '@/shared/ui/icons';
import type { PlanPrice } from '@/shared/types';
import { formatMoney } from '@/shared/formatting/money';
import { planFeatureEntries } from './features';
import { latestPlans } from './comparison';
import { usePlanCatalog } from './usePlanCatalog';
import { usePlanTarget } from './planTarget';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';

const route = useRoute();
const { plans, loading, errorMessage, load } = usePlanCatalog();
const target = usePlanTarget();
const { t, locale } = useI18n();

const code = computed(() => String(route.params.code ?? ''));
const plan = computed(() => latestPlans(plans.value).find((item) => item.code === code.value));
const features = computed(() =>
  plan.value === undefined ? [] : planFeatureEntries(plan.value.features),
);

function periodLabel(period: string): string {
  const key = `catalog.period_${period}`;
  const translated = t(key);
  return translated === key ? period : translated;
}

function priceText(price: PlanPrice): string {
  return `${formatMoney(price.amount_minor, price.currency, locale.value)} / ${periodLabel(price.billing_period)}`;
}
</script>

<template>
  <AppPage
    class="plan-detail"
    width="narrow"
    :loading="loading"
    :error="errorMessage"
    :empty="plan === undefined ? $t('plans.notFound') : null"
    :empty-description="plan === undefined ? $t('plans.notFoundText') : undefined"
    @retry="load"
  >
    <template #header>
      <AppPageHeader
        :title="plan?.name ?? $t('plans.notFound')"
        :description="$t('plans.detailSubtitle')"
        :back-to="{ name: 'plans' }"
        :back-label="$t('plans.backToComparison')"
      >
        <template
          v-if="plan"
          #meta
        >
          <span>{{ plan.code }} · v{{ plan.version }}</span>
        </template>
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
      </AppPageHeader>
    </template>

    <template #empty-action>
      <AppButton
        variant="secondary"
        :to="{ name: 'catalog' }"
      >
        {{ $t('plans.backToCatalog') }}
      </AppButton>
    </template>

    <AppPageSection
      v-if="plan"
      :title="$t('plans.prices')"
    >
      <ul class="plan-detail__prices">
        <li
          v-for="price in plan.prices"
          :key="price.id"
        >
          {{ priceText(price) }}
        </li>
      </ul>
    </AppPageSection>

    <AppPageSection
      v-if="plan"
      :title="$t('catalog.features')"
    >
      <ul
        v-if="features.length > 0"
        class="plan-detail__features"
      >
        <li
          v-for="feature in features"
          :key="feature.code"
          class="plan-detail__feature"
        >
          <span
            v-if="feature.kind === 'included'"
            class="plan-detail__check"
            aria-hidden="true"
          >
            <Check :size="14" />
          </span>
          <span
            v-else
            class="plan-detail__dot"
            aria-hidden="true"
          ></span>
          <span>{{ feature.label }}</span>
          <span
            v-if="feature.kind === 'value' && feature.value !== ''"
            class="plan-detail__value"
          >
            {{ feature.value }}
          </span>
        </li>
      </ul>
      <p
        v-else
        class="plan-detail__empty"
      >
        <Tag
          :size="14"
          aria-hidden="true"
        />
        {{ $t('catalog.noFeatures') }}
      </p>
    </AppPageSection>
  </AppPage>
</template>

<style scoped>
.plan-detail__prices {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.plan-detail__prices li {
  padding: var(--space-4) var(--space-10);
  border: 1px solid var(--border);
  border-radius: var(--radius-badge-pill);
  color: var(--accent-strong);
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.plan-detail__features {
  display: grid;
  gap: var(--space-10);
}

.plan-detail__feature {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}

.plan-detail__check {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  border-radius: var(--radius-circle);
  background: var(--success-soft);
  color: var(--success);
  flex: 0 0 auto;
}

.plan-detail__dot {
  width: 20px;
  height: 20px;
  flex: 0 0 auto;
}

.plan-detail__value {
  margin-left: auto;
  color: var(--text-1);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.plan-detail__empty {
  display: flex;
  align-items: center;
  gap: var(--space-6);
  color: var(--text-3);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}
</style>
