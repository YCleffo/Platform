<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import type { AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { formatMoney } from '@/shared/formatting/money';
import type { BillingHistoryItem, BillingState } from '@/shared/api/commercial/billingState';
import { billingStatusLabel, documentNumber } from './billingPresentation';

const props = defineProps<{
  history: BillingState['history'] | null;
  query: string;
  appliedQuery: string;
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
// Editing a failed query must not unmount the search field before submission.
const searchActive = computed(() => Boolean(props.appliedQuery || props.query.trim()));

function statusLabel(status: string): string {
  return billingStatusLabel(status, t);
}

function clearSearch(): void {
  emit('update:query', '');
  emit('search');
}
</script>

<template>
  <AppCollectionPage
    :title="$t('billing.historyTitle')"
    :heading-level="2"
    width="full"
    :show-pagination="false"
  >
    <AppDataTable
      class="billing__history"
      :columns="columns"
      :pagination="
        history
          ? { offset, limit, total, label: $t('billing.historyTitle'), loading: busy }
          : undefined
      "
      @update:offset="emit('page', $event)"
      :rows="rows"
      :row-key="rowKey"
      :label="$t('billing.historyTitle')"
      mobile-layout="accordion"
      :loading="busy"
      :error="error"
      :empty="$t('billing.historyEmpty')"
      :search-active="searchActive"
      @clear-search="clearSearch"
      @retry="emit('search')"
    >
      <template #search>
        <AppSearchField
          id="billing-history-query"
          header-search="local"
          :model-value="query"
          :label="t('billing.historySearch')"
          maxlength="36"
          :loading="busy"
          @update:model-value="emit('update:query', $event)"
          @submit="emit('search')"
          @clear="emit('search')"
        />
      </template>
      <template #toolbar-actions>
        <AppButton
          leading-icon="check"
          variant="secondary"
          :loading="busy"
          @click="emit('search')"
        >
          {{ t('billing.historyFind') }}
        </AppButton>
      </template>
      <template #empty-action>
        <AppButton
          icon="restart"
          show-label
          :label="t('common.refresh')"
          variant="secondary"
          @click="emit('search')"
        />
      </template>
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
          icon="info"
          :label="$t('admin.details')"
          @click="emit('open', row)"
        />
      </template>
    </AppDataTable>
  </AppCollectionPage>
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
</style>
