<script setup lang="ts">
import AppPage from '@/shared/ui/pages/AppPage.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { commercialAnalytics } from '@/core/api';
import { billingStatusLabel, subscriptionBillingVariant } from '../billing/billingPresentation';
import { refundPublicationLabel, supportsAuditAction } from '../audit/refundPublication';
import { sessionEpoch } from '@/core/auth/session';
import { RequestAbortedError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import { formatCalendarDate } from '@/shared/formatting/calendar';
import { formatMoney } from '@/shared/formatting/money';
import { formatNumber } from '@/shared/formatting/number';
import type { AccountAnalytics, AccountAnalyticsAuditDay } from '@/shared/types';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import AppBarChart from '@/shared/ui/data/AppBarChart.vue';
import UsageCounters from '../usage/UsageCounters.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';

const route = useRoute();
const { t, locale } = useI18n();
const accountId = computed(() => String(route.params.accountId ?? ''));
const days = ref(30);
const data = ref<AccountAnalytics | null>(null);
const loading = ref(true);
const errorMessage = ref<string | null>(null);
let generation = 0;
let active = true;
onBeforeUnmount(() => {
  active = false;
  generation += 1;
});

const dayOptions = computed(() => [
  { value: '7', label: t('analytics.days7') },
  { value: '30', label: t('analytics.days30') },
  { value: '90', label: t('analytics.days90') },
]);
const outcomeEntries = computed(() =>
  Object.entries(data.value?.audit.by_outcome ?? {}).map(([outcome, value]) => ({
    key: outcome,
    label: ['success', 'failure', 'denied'].includes(outcome) ? t(`audit.${outcome}`) : outcome,
    value,
  })),
);
const actionEntries = computed(() =>
  (data.value?.audit.by_action ?? [])
    .filter(({ action }) => supportsAuditAction(action))
    .map((item) => ({
      key: item.action,
      label: refundPublicationLabel(item.action, t) ?? item.action,
      value: item.count,
    })),
);
const dailyEntries = computed(() =>
  (data.value?.audit.by_day ?? []).map((item) => ({
    key: item.date,
    label: shortDate(item),
    value: item.count,
  })),
);
const usageEntries = computed(() => Object.entries(data.value?.usage.counters ?? {}));
const billingMetrics = [
  { field: 'mrr_minor', label: 'analytics.mrr' },
  { field: 'paid_minor', label: 'analytics.paid' },
  { field: 'outstanding_minor', label: 'analytics.outstanding' },
] as const;

function shortDate(item: AccountAnalyticsAuditDay | undefined): string {
  if (item === undefined) return '';
  return formatCalendarDate(item.date, locale.value, {
    day: '2-digit',
    month: 'short',
  });
}

function onDaysChange(value: string | number | string[]): void {
  days.value = Number(Array.isArray(value) ? value[0] : value);
}

async function load(): Promise<void> {
  const request = ++generation;
  const id = accountId.value;
  const period = days.value;
  const epoch = sessionEpoch.value;
  const current = () => active && request === generation && epoch === sessionEpoch.value;
  data.value = null;
  if (id === '') {
    loading.value = false;
    return;
  }
  loading.value = true;
  errorMessage.value = null;
  try {
    // Session invalidation is synchronous; the new token owner finishes before HTTP starts.
    await Promise.resolve();
    if (!current()) return;
    const result = await commercialAnalytics.get(id, period);
    if (!current()) return;
    data.value = result;
  } catch (error) {
    if (error instanceof RequestAbortedError || !current()) return;
    errorMessage.value = resolveErrorMessage(error);
  } finally {
    if (current()) loading.value = false;
  }
}

watch(
  [accountId, days, sessionEpoch],
  () => {
    void load();
  },
  { immediate: true, flush: 'sync' },
);
</script>

<template>
  <AppPage
    embedded
    class="analytics"
  >
    <AppPageSection
      :title="$t('analytics.title')"
      title-class="analytics__title"
    >
      <template #actions>
        <AppDropdown
          id="analytics-days"
          :model-value="String(days)"
          :label="$t('analytics.period')"
          :options="dayOptions"
          @update:model-value="onDaysChange"
        />
      </template>
    </AppPageSection>

    <AppSkeleton
      v-if="loading"
      variant="card"
      :lines="8"
    />
    <AppErrorState
      v-else-if="errorMessage"
      :message="errorMessage"
    >
      <AppButton
        leading-icon="restart"
        variant="secondary"
        @click="load"
      >
        {{ $t('common.retry') }}
      </AppButton>
    </AppErrorState>

    <template v-else-if="data">
      <AppMetricGrid>
        <AppMetricCard
          :label="$t('analytics.members')"
          :value="formatNumber(data.members.total, locale)"
          :description="
            $t('analytics.pendingInvitations', { count: data.members.pending_invitations })
          "
        />
        <AppMetricCard
          v-for="metric in billingMetrics"
          :key="metric.field"
          :label="$t(metric.label)"
          :value="
            data.billing.by_currency.length
              ? data.billing.by_currency.map((row) =>
                  formatMoney(row[metric.field], row.currency, locale),
                )
              : '\u2014'
          "
          :description="
            metric.field === 'mrr_minor'
              ? data.billing.subscription_status
                ? billingStatusLabel(data.billing.subscription_status, t)
                : t('analytics.noSubscription')
              : metric.field === 'paid_minor'
                ? t('analytics.paymentsCount', { count: data.billing.payments_count })
                : t('analytics.invoicesCount', { count: data.billing.invoices_count })
          "
        />
      </AppMetricGrid>

      <AppPageSection
        :title="$t('analytics.activity')"
        :help="$t('analytics.activityHint', { days: data.days })"
      >
        <template #actions>
          <AppBadge variant="neutral">
            {{ $t('analytics.events', { count: data.audit.events }) }}
          </AppBadge>
        </template>
        <AppBarChart
          layout="vertical"
          :label="$t('analytics.activitySummary', { count: data.audit.events, days: data.days })"
          :rows="dailyEntries"
          :empty-text="$t('analytics.noActivity')"
        />
      </AppPageSection>

      <AppMetricGrid density="wide">
        <AppPageSection :title="$t('analytics.outcomes')">
          <AppBarChart
            :label="$t('analytics.outcomes')"
            :rows="outcomeEntries"
            :basis="data.audit.events"
            :empty-text="$t('analytics.noActivity')"
          />
        </AppPageSection>
        <AppPageSection :title="$t('analytics.topActions')">
          <AppBarChart
            :label="$t('analytics.topActions')"
            :rows="actionEntries"
            :empty-text="$t('analytics.noActivity')"
          />
        </AppPageSection>
      </AppMetricGrid>

      <AppPageSection :title="$t('analytics.billing')">
        <template #actions>
          <AppBadge
            v-if="data.billing.billing_status"
            :variant="subscriptionBillingVariant(data.billing.billing_status)"
          >
            {{ billingStatusLabel(data.billing.billing_status, t) }}
          </AppBadge>
        </template>
        <p class="app-secondary-text">
          {{
            data.billing.current_period_start && data.billing.current_period_end
              ? `${formatDateTime(data.billing.current_period_start, locale)} — ${formatDateTime(data.billing.current_period_end, locale)}`
              : $t('analytics.noSubscription')
          }}
        </p>
      </AppPageSection>

      <AppPageSection
        v-if="usageEntries.length > 0"
        :title="$t('analytics.usage')"
      >
        <UsageCounters :counters="usageEntries" />
      </AppPageSection>
    </template>
  </AppPage>
</template>
