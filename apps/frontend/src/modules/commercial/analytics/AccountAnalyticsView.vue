<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { commercialAnalytics } from '@/core/api';
import { billingStatusLabel, subscriptionBillingVariant } from '../billing/billingPresentation';
import { sessionEpoch } from '@/core/auth/session';
import { RequestAbortedError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import { formatCalendarDate } from '@/shared/formatting/calendar';
import { formatMoney } from '@/shared/formatting/money';
import { formatNumber } from '@/shared/formatting/number';
import type { AccountAnalytics, AccountAnalyticsAuditDay, UsageCounter } from '@/shared/types';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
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
const maxDaily = computed(() =>
  Math.max(1, ...(data.value?.audit.by_day.map((item) => item.count) ?? [0])),
);
const maxAction = computed(() =>
  Math.max(1, ...(data.value?.audit.by_action.map((item) => item.count) ?? [0])),
);
const outcomeEntries = computed(() => Object.entries(data.value?.audit.by_outcome ?? {}));
const usageEntries = computed(() => Object.entries(data.value?.usage.counters ?? {}));
const usageMax = computed(() =>
  Math.max(1, ...usageEntries.value.map(([, counter]) => counter.limit)),
);
const billingMetrics = [
  { field: 'mrr_minor', label: 'analytics.mrr' },
  { field: 'paid_minor', label: 'analytics.paid' },
  { field: 'outstanding_minor', label: 'analytics.outstanding' },
] as const;

function barHeight(count: number): string {
  return `${Math.max(2, Math.round((count / maxDaily.value) * 100))}%`;
}

function actionWidth(count: number): string {
  return `${Math.max(2, Math.round((count / maxAction.value) * 100))}%`;
}

function usageWidth(counter: UsageCounter): string {
  return `${Math.min(100, Math.max(0, Math.round((counter.used / usageMax.value) * 100)))}%`;
}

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
  <section class="analytics">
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
      <div class="analytics__kpis">
        <AppCard stacked>
          <p class="analytics__kpi-label">{{ $t('analytics.members') }}</p>
          <strong class="analytics__kpi-value">
            {{ formatNumber(data.members.total, locale) }}
          </strong>
          <p class="analytics__muted">
            {{ $t('analytics.pendingInvitations', { count: data.members.pending_invitations }) }}
          </p>
        </AppCard>
        <AppCard
          v-for="metric in billingMetrics"
          :key="metric.field"
          stacked
        >
          <p class="analytics__kpi-label">{{ $t(metric.label) }}</p>
          <strong
            v-if="!data.billing.by_currency.length"
            class="analytics__kpi-value"
          >
            —
          </strong>
          <strong
            v-for="row in data.billing.by_currency"
            :key="row.currency"
            class="analytics__kpi-value"
          >
            {{ formatMoney(row[metric.field], row.currency, locale) }}
          </strong>
          <p
            v-if="metric.field === 'mrr_minor'"
            class="analytics__muted"
          >
            {{
              data.billing.subscription_status
                ? billingStatusLabel(data.billing.subscription_status, t)
                : t('analytics.noSubscription')
            }}
          </p>
          <p
            v-else-if="metric.field === 'paid_minor'"
            class="analytics__muted"
          >
            {{ $t('analytics.paymentsCount', { count: data.billing.payments_count }) }}
          </p>
          <p
            v-else
            class="analytics__muted"
          >
            {{ $t('analytics.invoicesCount', { count: data.billing.invoices_count }) }}
          </p>
        </AppCard>
      </div>

      <AppPageSection
        :title="$t('analytics.activity')"
        :help="$t('analytics.activityHint', { days: data.days })"
      >
        <template #actions>
          <AppBadge variant="neutral">
            {{ $t('analytics.events', { count: data.audit.events }) }}
          </AppBadge>
        </template>
        <div
          class="analytics__bars"
          role="img"
          :aria-label="
            $t('analytics.activitySummary', { count: data.audit.events, days: data.days })
          "
        >
          <span
            v-for="item in data.audit.by_day"
            :key="item.date"
            class="analytics__bar"
            :style="{ height: barHeight(item.count) }"
            :title="`${shortDate(item)}: ${formatNumber(item.count, locale)}`"
          />
        </div>
        <div class="analytics__axis">
          <span>{{ shortDate(data.audit.by_day[0]) }}</span>
          <span>{{ shortDate(data.audit.by_day[data.audit.by_day.length - 1]) }}</span>
        </div>
      </AppPageSection>

      <div class="analytics__grid">
        <AppPageSection :title="$t('analytics.outcomes')">
          <p
            v-if="outcomeEntries.length === 0"
            class="analytics__muted"
          >
            {{ $t('analytics.noActivity') }}
          </p>
          <div
            v-for="[outcome, count] in outcomeEntries"
            :key="outcome"
            class="analytics__row"
          >
            <span>
              {{
                ['success', 'failure', 'denied'].includes(outcome) ? t(`audit.${outcome}`) : outcome
              }}
            </span>
            <span class="analytics__row-value">{{ formatNumber(count, locale) }}</span>
            <span class="analytics__row-track">
              <span
                class="analytics__row-fill"
                :style="{
                  width: `${Math.round((count / Math.max(1, data.audit.events)) * 100)}%`,
                }"
              />
            </span>
          </div>
        </AppPageSection>
        <AppPageSection :title="$t('analytics.topActions')">
          <p
            v-if="data.audit.by_action.length === 0"
            class="analytics__muted"
          >
            {{ $t('analytics.noActivity') }}
          </p>
          <div
            v-for="item in data.audit.by_action"
            :key="item.action"
            class="analytics__row"
          >
            <span class="analytics__row-label">{{ item.action }}</span>
            <span class="analytics__row-value">{{ formatNumber(item.count, locale) }}</span>
            <span class="analytics__row-track">
              <span
                class="analytics__row-fill"
                :style="{ width: actionWidth(item.count) }"
              />
            </span>
          </div>
        </AppPageSection>
      </div>

      <AppPageSection :title="$t('analytics.billing')">
        <template #actions>
          <AppBadge
            v-if="data.billing.billing_status"
            :variant="subscriptionBillingVariant(data.billing.billing_status)"
          >
            {{ billingStatusLabel(data.billing.billing_status, t) }}
          </AppBadge>
        </template>
        <p class="analytics__muted">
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
        <div
          v-for="[code, counter] in usageEntries"
          :key="code"
          class="analytics__usage"
        >
          <div class="analytics__row">
            <span class="analytics__row-label">{{ code }}</span>
            <span class="analytics__row-value">
              {{ formatNumber(counter.used, locale) }} / {{ formatNumber(counter.limit, locale) }}
            </span>
            <span class="analytics__row-track">
              <span
                class="analytics__row-fill"
                :class="{ 'analytics__row-fill--warn': counter.exhausted }"
                :style="{ width: usageWidth(counter) }"
              />
            </span>
          </div>
        </div>
      </AppPageSection>
    </template>
  </section>
</template>

<style scoped>
.analytics {
  display: grid;
  gap: var(--space-16);
  min-width: 0;
}
.analytics__muted {
  margin: 0;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
}
.analytics__kpis {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr));
  gap: var(--space-12);
}
.analytics__kpi-label {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-3);
  text-transform: uppercase;
  letter-spacing: 0.04em;
}
.analytics__kpi-value {
  overflow-wrap: anywhere;
  font-size: var(--type-h2-size);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  color: var(--text-1);
}
.analytics__bars {
  display: flex;
  align-items: flex-end;
  gap: var(--space-2);
  height: 140px;
  padding: var(--space-4);
  border-bottom: var(--control-stroke) solid var(--border);
}
.analytics__bar {
  flex: 1;
  min-width: var(--space-2);
  border-radius: var(--radius-detail-s) var(--radius-detail-s) 0 0;
  background: var(--accent);
  transition: var(--theme-transition);
}
.analytics__bar:hover {
  background: var(--accent-hover);
}
.analytics__axis {
  display: flex;
  justify-content: space-between;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-3);
}
.analytics__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr));
  gap: var(--space-16);
}
.analytics__row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: var(--space-8);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-1);
}
.analytics__row-label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.analytics__row-value {
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}
.analytics__row-track {
  grid-column: 1 / -1;
  height: var(--space-8);
  overflow: hidden;
  border-radius: var(--radius-badge-pill);
  background: var(--surface-hover);
}
.analytics__row-fill {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: var(--accent);
}
.analytics__row-fill--warn {
  background: var(--warning);
}
.analytics__usage {
  margin-top: var(--space-8);
}
</style>
