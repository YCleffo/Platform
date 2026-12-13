<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { commercialUsage } from '@/core/api';
import { useAccountStore } from '@/core/account/accountStore';
import { sessionEpoch } from '@/core/auth/session';
import { RequestAbortedError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import type { AccountUsage, EffectiveEntitlements } from '@/shared/types';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import { planFeatureLabel, planFeatureValue } from '../catalog/features';

const route = useRoute();
const store = useAccountStore();
const { t, locale } = useI18n();
const accountId = computed(() => String(route.params.accountId ?? ''));
const canManageBilling = computed(() => store.accountDetail?.permissions.manage_billing === true);

const entitlements = ref<EffectiveEntitlements | null>(null);
const usage = ref<AccountUsage | null>(null);
const loading = ref(true);
const errorMessage = ref<string | null>(null);
let request: AbortController | undefined;

const counterEntries = computed(() => Object.entries(usage.value?.counters ?? {}));
const featureItems = computed(() =>
  Object.entries(entitlements.value?.features ?? {}).map(([code, value]) => ({
    key: code,
    label: planFeatureLabel(code),
    value: featureValue(code, value),
  })),
);

function featureValue(code: string, value: unknown): string {
  if (typeof value === 'boolean') {
    return value ? t('common.enabled') : t('common.disabled');
  }
  if (typeof value === 'string' || typeof value === 'number') {
    return planFeatureValue(code, value);
  }
  return JSON.stringify(value);
}

async function load(): Promise<void> {
  request?.abort();
  entitlements.value = null;
  usage.value = null;
  errorMessage.value = null;
  const id = accountId.value;
  loading.value = Boolean(id);
  if (id === '') {
    request = undefined;
    return;
  }
  const current = new AbortController();
  request = current;
  try {
    // The route or session may change again before the HTTP request starts.
    await Promise.resolve();
    if (current.signal.aborted) return;
    const [nextEntitlements, nextUsage] = await Promise.all([
      commercialUsage.entitlements(id, current.signal),
      commercialUsage.usage(id, current.signal),
    ]);
    if (current.signal.aborted) return;
    entitlements.value = nextEntitlements;
    usage.value = nextUsage;
  } catch (error) {
    if (current.signal.aborted || error instanceof RequestAbortedError) return;
    errorMessage.value = resolveErrorMessage(error);
  } finally {
    if (request === current && !current.signal.aborted) {
      request = undefined;
      loading.value = false;
    }
  }
}

watch([accountId, sessionEpoch], load, { immediate: true, flush: 'sync' });
onScopeDispose(() => request?.abort());
</script>

<template>
  <section class="usage">
    <AppPageSection
      :title="$t('usage.title')"
      title-class="usage__title"
    />

    <AppContentState
      :loading="loading"
      :error="errorMessage"
      retry
      @retry="load"
    >
      <AppPageSection
        v-if="usage?.subscription"
        :title="$t('usage.currentPeriod')"
      >
        <template
          v-if="canManageBilling"
          #actions
        >
          <AppButton
            variant="secondary"
            :to="{ name: 'account-billing', params: { accountId } }"
          >
            {{ $t('usage.openBilling') }}
          </AppButton>
        </template>
        <p class="usage__period-value">
          {{ formatDateTime(usage.subscription.current_period_start, locale) }}
          —
          {{ formatDateTime(usage.subscription.current_period_end, locale) }}
        </p>
      </AppPageSection>

      <AppPageSection
        v-if="counterEntries.length > 0"
        :title="$t('usage.counters')"
      >
        <div class="usage__counters">
          <div
            v-for="[code, counter] in counterEntries"
            :key="code"
            class="usage__counter"
          >
            <div class="usage__counter-head">
              <span class="usage__counter-name">{{ planFeatureLabel(code) }}</span>
              <span class="usage__counter-value">
                {{ $n(counter.used) }} / {{ $n(counter.limit) }}
              </span>
            </div>
            <AppProgress
              class="usage__bar"
              :label="planFeatureLabel(code)"
              :value="counter.used"
              :max="counter.limit"
              :variant="counter.exhausted ? 'warning' : 'accent'"
            />
            <p class="usage__counter-meta">
              {{ $t('usage.remaining', { count: counter.remaining }) }}
              <span v-if="counter.exhausted">· {{ $t('usage.exhausted') }}</span>
            </p>
          </div>
        </div>
      </AppPageSection>

      <AppPageSection
        v-if="featureItems.length > 0"
        :title="$t('usage.entitlements')"
      >
        <AppMetadataList :items="featureItems" />
      </AppPageSection>

      <AppEmptyState
        v-if="counterEntries.length === 0 && featureItems.length === 0"
        :title="$t('usage.emptyTitle')"
        :description="$t('usage.emptyText')"
      />
    </AppContentState>
  </section>
</template>

<style scoped>
.usage {
  display: grid;
  gap: var(--space-16);
  min-width: 0;
}

.usage__period-value {
  margin: 0;
  color: var(--text-1);
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  transition: var(--theme-transition);
}

.usage__counters {
  display: grid;
  gap: var(--space-16);
}

.usage__counter-head {
  display: flex;
  justify-content: space-between;
  gap: var(--space-12);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
}

.usage__counter-name {
  color: var(--text-1);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.usage__counter-value {
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}

.usage__bar {
  margin-top: var(--space-8);
}

.usage__counter-meta {
  margin-top: var(--space-4);
  color: var(--text-3);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
