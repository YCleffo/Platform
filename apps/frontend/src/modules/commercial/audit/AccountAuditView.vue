<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { codeLabel } from '@/shared/i18n/codeLabel';
import AppRecordDetailsDialog from '@/shared/ui/overlays/AppRecordDetailsDialog.vue';
import AppAuditFilters, { type AuditOutcomeFilter } from '@/shared/ui/data/AppAuditFilters.vue';
import AppTableToolbar from '@/shared/ui/data/AppTableToolbar.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppAuditAction, { auditActionTitle } from '@/shared/ui/data/AppAuditAction.vue';
import { commercialAudit } from '@/core/api';
import { sessionEpoch } from '@/core/auth/session';
import { RequestAbortedError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import type { AuditEvent } from '@/shared/types';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import {
  refundPublicationAmount,
  refundPublicationLabel,
  refundPublicationReason,
  supportsAuditAction,
} from './refundPublication';

const route = useRoute();
const { t, locale } = useI18n();
const accountId = computed(() => String(route.params.accountId ?? ''));
const items = ref<AuditEvent[]>([]);
const nextCursor = ref<string | null>(null);
const loading = ref(true);
const loadingMore = ref(false);
const errorMessage = ref<string | null>(null);
const moreError = ref<string | null>(null);
const actionFilter = ref('');
const outcomeFilter = ref<AuditOutcomeFilter>('');
const appliedFilters = ref({ action: '', outcome: outcomeFilter.value });
const filtered = computed(() => !!(appliedFilters.value.action || appliedFilters.value.outcome));
const details = ref<AuditEvent | null>(null);
let request: AbortController | undefined;
onBeforeUnmount(() => {
  request?.abort();
});

const refundsOnly = computed(() => items.value.every((row) => row.resource_type === 'refund'));
const allColumns = computed<AppDataTableColumn<AuditEvent>[]>(() => [
  {
    key: 'action',
    label: t('audit.actionFilter'),
    mobile: 'primary',
    value: ({ action }) => refundPublicationLabel(action, t) ?? auditActionTitle(action),
  },
  { key: 'outcome', label: t('audit.outcome') },
  { key: 'occurred_at', label: t('picker.date'), format: 'datetime' },
  {
    key: 'actor',
    label: t('audit.actor'),
    value: ({ resource_type, actor_type, actor_id }) =>
      resource_type === 'refund'
        ? '—'
        : [
            t(actor_type === 'system' ? 'workbench.actors.system' : 'workbench.actors.account'),
            actor_id,
          ]
            .filter(Boolean)
            .join(' · '),
  },
  {
    key: 'resource',
    label: refundsOnly.value ? t('billing.refundTotal') : t('audit.resource'),
    value: (row) =>
      row.resource_type === 'refund'
        ? refundPublicationAmount(row, locale.value)
        : [
            codeLabel(
              'audit.resources.' + row.resource_type,
              row.resource_type,
              'audit.otherResource',
            ),
            row.resource_id,
          ]
            .filter(Boolean)
            .join(' · '),
  },
  {
    key: 'metadata',
    label: refundsOnly.value ? t('billing.refundRejectionReason') : t('admin.details'),
  },
]);
const columns = computed(() =>
  refundsOnly.value
    ? allColumns.value.filter(({ key }) => key !== 'actor' && key !== 'outcome')
    : allColumns.value,
);

async function load(reset: boolean): Promise<void> {
  if (!reset && (loading.value || loadingMore.value || nextCursor.value === null)) return;
  request?.abort();
  request = new AbortController();
  const { signal } = request;
  const id = accountId.value;
  const epoch = sessionEpoch.value;
  const current = () => !signal.aborted && epoch === sessionEpoch.value;
  if (reset) {
    details.value = null;
    loading.value = true;
    loadingMore.value = false;
    items.value = [];
    nextCursor.value = null;
  } else {
    loadingMore.value = true;
  }
  errorMessage.value = null;
  moreError.value = null;
  if (id === '') {
    loading.value = false;
    return;
  }
  const query = { limit: 25, cursor: reset ? null : nextCursor.value, ...appliedFilters.value };
  try {
    await Promise.resolve();
    if (!current()) return;
    const page = await commercialAudit.events(id, query, signal);
    if (!current()) return;
    // Cursor retries may overlap at the boundary; never render an event twice.
    const seen = new Set(reset ? [] : items.value.map((item) => item.id));
    items.value = [
      ...(reset ? [] : items.value),
      ...page.items.filter((item) => {
        if (seen.has(item.id) || !supportsAuditAction(item.action, item.resource_type))
          return false;
        seen.add(item.id);
        return true;
      }),
    ];
    nextCursor.value = page.next_cursor;
  } catch (error) {
    if (error instanceof RequestAbortedError || !current()) return;
    if (reset) errorMessage.value = resolveErrorMessage(error);
    else moreError.value = resolveErrorMessage(error);
  } finally {
    if (current()) {
      loading.value = false;
      loadingMore.value = false;
    }
  }
}

function applyFilters(): void {
  appliedFilters.value = { action: actionFilter.value.trim(), outcome: outcomeFilter.value };
  void load(true);
}

function resetFilters(): void {
  actionFilter.value = '';
  outcomeFilter.value = '';
  applyFilters();
}

function outcomeVariant(outcome: AuditEvent['outcome']): 'success' | 'danger' | 'warning' {
  return outcome === 'success' ? 'success' : outcome === 'denied' ? 'warning' : 'danger';
}

watch([accountId, sessionEpoch], resetFilters, { immediate: true, flush: 'sync' });
</script>

<template>
  <AppCollectionPage
    class="audit"
    :title="$t('audit.title')"
    title-class="audit__title"
    :heading-level="2"
    width="full"
    :loading="loading"
    loading-variant="list"
    :error="errorMessage"
    :empty="items.length === 0 ? $t('audit.emptyTitle') : null"
    :empty-description="filtered ? undefined : $t('audit.emptyText')"
    :search-active="filtered"
    :search-empty="filtered && !items.length ? t('audit.noMatches') : null"
    mode="cursor"
    :has-more="nextCursor !== null"
    :pagination-loading="loadingMore"
    :pagination-next-label="$t(moreError ? 'common.retry' : 'audit.loadMore')"
    @retry="load(true)"
    @clear-search="resetFilters"
    @next="load(false)"
  >
    <template
      v-if="items.length || filtered || actionFilter || outcomeFilter"
      #toolbar
    >
      <AppTableToolbar :advanced-active="filtered || !!outcomeFilter">
        <template #search>
          <AppSearchField
            id="audit-action"
            v-model="actionFilter"
            :maxlength="160"
            :label="t('audit.actionFilter')"
            :placeholder="t('audit.searchAction')"
            :submit-label="t('audit.apply')"
            :loading="loading"
            @submit="applyFilters"
            @clear="applyFilters"
          />
        </template>
        <template #advanced>
          <AppAuditFilters
            v-model:outcome="outcomeFilter"
            include-denied
            :can-reset="filtered || !!actionFilter || !!outcomeFilter"
            :disabled="loading"
            @apply="applyFilters"
            @reset="resetFilters"
          />
        </template>
      </AppTableToolbar>
    </template>
    <template #empty-action>
      <AppButton
        v-if="!filtered"
        leading-icon="restart"
        @click="load(true)"
      >
        {{ t('common.refresh') }}
      </AppButton>
    </template>
    <AppDataTable
      :label="$t('audit.title')"
      :columns="columns"
      :rows="items"
      row-key="id"
      mobile-layout="accordion"
      min-width="46rem"
    >
      <template #cell-action="{ row, value }">
        <template v-if="row.resource_type === 'refund'">{{ value }}</template>
        <AppAuditAction
          v-else
          :code="row.action"
          :title="value"
        />
      </template>
      <template #cell-outcome="{ row }">
        <template v-if="row.resource_type === 'refund'">—</template>
        <AppBadge
          v-else
          :variant="outcomeVariant(row.outcome)"
          dot
        >
          {{ $t(`audit.${row.outcome}`) }}
        </AppBadge>
      </template>
      <template #cell-metadata="{ row }">
        <template v-if="row.resource_type === 'refund'">
          {{ refundPublicationReason(row) }}
        </template>
        <AppButton
          v-else-if="row.metadata && Object.keys(row.metadata).length > 0"
          variant="secondary"
          icon="info"
          :label="$t('audit.metadata')"
          @click="details = row"
        />
        <template v-else>—</template>
      </template>
    </AppDataTable>
    <template #overlays>
      <AppRecordDetailsDialog
        :model-value="!!details"
        :title="t('audit.metadata')"
        :data="details?.metadata"
        @update:model-value="details = null"
      />
    </template>
    <template
      v-if="moreError"
      #pagination-start
    >
      <p role="alert">{{ moreError }}</p>
    </template>
  </AppCollectionPage>
</template>
