<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import type { AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import { formatMoney } from '@/shared/formatting/money';
import type { BillingHistoryItem, BillingState } from '@/shared/api/commercial/billingState';
import { billingStatusLabel, documentNumber } from './billingPresentation';

const props = defineProps<{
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

const columns = computed<AppDataTableColumn<BillingHistoryItem>[]>(() => [
  { key: 'document', label: t('billing.documents') },
  { key: 'created_at', label: t('picker.date'), format: 'datetime' },
  { key: 'status', label: t('workbench.fields.status') },
]);

const rows = computed(() => props.history?.items ?? []);
const rowKey = (row: BillingHistoryItem): string => `${row.kind}:${row.id}`;
const offset = computed(() => props.history?.offset ?? 0);
const limit = computed(() => props.history?.limit ?? 25);
const total = computed(() => props.history?.total ?? 0);

function statusLabel(status: string): string {
  return billingStatusLabel(status, t);
}

function pageTo(next: number): void {
  emit('page', next);
}
</script>

<template>
  <AppPageSection :title="$t('billing.historyTitle')">
    <AppToolbar :label="$t('billing.historyTitle')">
      <template #filters>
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
            leading-icon="check"
            type="submit"
            variant="secondary"
            :loading="busy"
          >
            {{ $t('billing.historyFind') }}
          </AppButton>
        </form>
      </template>
    </AppToolbar>

    <AppDataTable
      class="billing__history"
      :columns="columns"
      :rows="rows"
      :row-key="rowKey"
      :label="$t('billing.historyTitle')"
      mobile-layout="list"
      :loading="busy"
      :error="error"
      :empty="$t('billing.historyEmpty')"
      @retry="emit('search')"
    >
      <template #cell-document="{ row }">
        <div class="billing__document-cell">
          <strong>
            {{ $t(`billing.documentKind.${row.kind}`) }} №{{ documentNumber(row.id) }}
          </strong>
          <p class="billing__muted">
            {{ formatMoney(row.amount_minor, row.currency, locale) }}
          </p>
        </div>
      </template>

      <template #cell-status="{ row }">
        {{ statusLabel(row.status) }}
      </template>

      <template #actions="{ row }">
        <AppButton
          variant="secondary"
          size="s"
          @click="emit('open', row)"
        >
          {{ $t('admin.details') }}
        </AppButton>
      </template>
    </AppDataTable>

    <AppPagination
      v-if="history"
      :offset="offset"
      :limit="limit"
      :total="total"
      :label="$t('billing.historyTitle')"
      :loading="busy"
      @update:offset="pageTo"
      @prev="pageTo(Math.max(0, offset - limit))"
      @next="pageTo(offset + limit)"
    />
  </AppPageSection>
</template>

<style scoped>
.billing__document-cell {
  display: grid;
  gap: var(--space-2);
  min-width: 0;
}

.billing__muted {
  margin: 0;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.billing__search-form {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  gap: var(--space-8);
  width: 100%;
  min-width: 0;
}

.billing__search-input {
  flex: 1 1 280px;
  max-width: 420px;
}
</style>
