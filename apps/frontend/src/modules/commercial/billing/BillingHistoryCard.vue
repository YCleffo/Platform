<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatMoney } from '@/shared/formatting/money';
import type { BillingHistoryItem, BillingState } from '@/shared/api/commercial/billingState';
import { billingStatusLabel, documentNumber } from './billingPresentation';

defineProps<{
  history: BillingState['history'] | null;
  query: string;
  busy: boolean;
  error: string | null;
}>();

const emit = defineEmits<{
  'update:query': [value: string];
  search: [];
  open: [item: BillingHistoryItem];
  page: [offset: number];
}>();

const { t, locale } = useI18n();

function statusLabel(status: string): string {
  return billingStatusLabel(status, t);
}
</script>

<template>
  <AppCard>
    <h3>{{ $t('billing.historyTitle') }}</h3>
    <form
      class="billing__search-form"
      @submit.prevent="emit('search')"
    >
      <AppInput
        id="billing-history-query"
        class="billing__search-input"
        :model-value="query"
        :label="$t('billing.historySearch')"
        maxlength="36"
        size="m"
        @update:model-value="emit('update:query', String($event))"
      />
      <AppButton
        type="submit"
        variant="secondary"
        :loading="busy"
      >
        {{ $t('billing.historyFind') }}
      </AppButton>
    </form>
    <p
      v-if="error"
      class="billing__error"
      role="alert"
    >
      {{ error }}
    </p>
    <AppSkeleton
      v-else-if="busy"
      variant="table"
      :rows="3"
      :columns="3"
    />
    <AppEmptyState
      v-else-if="!history?.items.length"
      :title="$t('billing.historyEmpty')"
    />
    <ul
      v-else
      class="billing__history"
    >
      <li
        v-for="item in history.items"
        :key="`${item.kind}:${item.id}`"
      >
        <div>
          <strong>
            {{ $t(`billing.documentKind.${item.kind}`) }} №{{ documentNumber(item.id) }}
          </strong>
          <p class="billing__muted">
            {{ formatDateTime(item.created_at, locale) }} ·
            {{ formatMoney(item.amount_minor, item.currency, locale) }} ·
            {{ statusLabel(item.status) }}
          </p>
        </div>
        <AppButton
          variant="secondary"
          size="s"
          @click="emit('open', item)"
        >
          {{ $t('admin.details') }}
        </AppButton>
      </li>
    </ul>
    <div
      v-if="history"
      class="billing__actions"
    >
      <AppButton
        icon="chevron-left"
        :label="$t('common.previous')"
        variant="secondary"
        size="s"
        :disabled="busy || history.offset === 0"
        @click="emit('page', Math.max(0, history.offset - 25))"
      />
      <span>
        {{ history.offset + Math.min(1, history.items.length) }}–{{
          history.offset + history.items.length
        }}
        / {{ history.total }}
      </span>
      <AppButton
        icon="chevron-right"
        :label="$t('common.next')"
        variant="secondary"
        size="s"
        :disabled="busy || history.offset + 25 >= history.total"
        @click="emit('page', history.offset + 25)"
      />
    </div>
  </AppCard>
</template>

<style scoped>
.billing__muted {
  margin-top: var(--space-4);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.billing h3 {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}
.billing__history {
  display: grid;
  gap: var(--space-12);
  padding: 0;
  margin-top: var(--space-16);
  list-style: none;
}
.billing__history li {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
}
.billing__search-form {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--space-8);
  margin-top: var(--space-12);
}
.billing__search-input {
  flex: 1 1 280px;
  max-width: 420px;
}
.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-12);
}
.billing__error {
  padding: var(--space-12);
  border: 1px solid var(--danger);
  border-radius: var(--radius-control-m);
  background: var(--danger-soft);
  color: var(--danger-text);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
}
</style>
