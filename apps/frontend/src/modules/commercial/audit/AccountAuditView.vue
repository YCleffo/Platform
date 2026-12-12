<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { commercialAudit } from '@/core/api';
import { sessionEpoch } from '@/core/auth/session';
import { RequestAbortedError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import type { AuditEvent } from '@/shared/types';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';

const route = useRoute();
const { t } = useI18n();
const accountId = computed(() => String(route.params.accountId ?? ''));
const items = ref<AuditEvent[]>([]);
const nextCursor = ref<string | null>(null);
const loading = ref(true);
const loadingMore = ref(false);
const errorMessage = ref<string | null>(null);
const moreError = ref<string | null>(null);
const actionFilter = ref('');
const outcomeFilter = ref<'' | 'success' | 'failure' | 'denied'>('');
let appliedFilters = { action: '', outcome: outcomeFilter.value };
let generation = 0;
let active = true;
onBeforeUnmount(() => {
  active = false;
  generation += 1;
});

const outcomeOptions = computed(() => [
  { value: '', label: t('audit.allOutcomes') },
  { value: 'success', label: t('audit.success') },
  { value: 'failure', label: t('audit.failure') },
  { value: 'denied', label: t('audit.denied') },
]);
const columns = computed<AppDataTableColumn<AuditEvent>[]>(() => [
  { key: 'action', label: t('audit.actionFilter'), mobile: 'primary' },
  { key: 'outcome', label: t('audit.outcome') },
  { key: 'occurred_at', label: t('picker.dateTime'), format: 'datetime' },
  {
    key: 'actor',
    label: t('audit.actor'),
    value: ({ actor_type, actor_id }) => [actor_type, actor_id].filter(Boolean).join(' · '),
  },
  {
    key: 'resource',
    label: t('audit.resource'),
    value: ({ resource_type, resource_id }) =>
      [resource_type, resource_id].filter(Boolean).join(' · '),
  },
  { key: 'metadata', label: t('audit.metadata') },
]);

async function load(reset: boolean): Promise<void> {
  if (!reset && (loading.value || loadingMore.value || nextCursor.value === null)) return;
  const request = ++generation;
  const id = accountId.value;
  const epoch = sessionEpoch.value;
  const current = () => active && request === generation && epoch === sessionEpoch.value;
  if (reset) {
    appliedFilters = { action: actionFilter.value.trim(), outcome: outcomeFilter.value };
    loading.value = true;
    loadingMore.value = false;
    items.value = [];
    nextCursor.value = null;
  } else {
    loadingMore.value = true;
  }
  if (id === '') {
    loading.value = false;
    return;
  }
  errorMessage.value = null;
  moreError.value = null;
  const query = { limit: 25, cursor: reset ? null : nextCursor.value, ...appliedFilters };
  try {
    await Promise.resolve();
    if (!current()) return;
    const page = await commercialAudit.events(id, query);
    if (!current()) return;
    // Cursor retries may overlap at the boundary; never render an event twice.
    const seen = new Set(reset ? [] : items.value.map((item) => item.id));
    items.value = [
      ...(reset ? [] : items.value),
      ...page.items.filter((item) => {
        if (seen.has(item.id)) return false;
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
  void load(true);
}

function resetFilters(): void {
  actionFilter.value = '';
  outcomeFilter.value = '';
  void load(true);
}

function outcomeVariant(outcome: AuditEvent['outcome']): 'success' | 'danger' | 'warning' {
  return outcome === 'success' ? 'success' : outcome === 'denied' ? 'warning' : 'danger';
}

watch(
  [accountId, sessionEpoch],
  () => {
    void load(true);
  },
  { immediate: true, flush: 'sync' },
);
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
    :empty-description="$t('audit.emptyText')"
    mode="cursor"
    :has-more="nextCursor !== null"
    :pagination-loading="loadingMore"
    :pagination-next-label="$t(moreError ? 'common.retry' : 'audit.loadMore')"
    @retry="applyFilters"
    @next="load(false)"
  >
    <template #toolbar>
      <AppToolbar :label="$t('audit.title')">
        <template #filters>
          <AppInput
            id="audit-action"
            v-model="actionFilter"
            :label="$t('audit.actionFilter')"
            :placeholder="$t('audit.actionPlaceholder')"
          />
          <AppDropdown
            id="audit-outcome"
            v-model="outcomeFilter"
            :label="$t('audit.outcome')"
            :options="outcomeOptions"
          />
        </template>
        <template #actions>
          <div class="audit__filter-actions">
            <AppButton
              leading-icon="check"
              @click="applyFilters"
            >
              {{ $t('audit.apply') }}
            </AppButton>
            <AppButton
              variant="secondary"
              @click="resetFilters"
            >
              {{ $t('audit.reset') }}
            </AppButton>
          </div>
        </template>
      </AppToolbar>
    </template>
    <AppDataTable
      :label="$t('audit.title')"
      :columns="columns"
      :rows="items"
      row-key="id"
      mobile-layout="accordion"
      min-width="46rem"
    >
      <template #cell-outcome="{ row }">
        <AppBadge
          :variant="outcomeVariant(row.outcome)"
          dot
        >
          {{ $t(`audit.${row.outcome}`) }}
        </AppBadge>
      </template>
      <template #cell-metadata="{ row }">
        <AppDisclosure
          v-if="Object.keys(row.metadata).length > 0"
          :label="$t('audit.metadata')"
        >
          <pre class="audit__metadata">{{ JSON.stringify(row.metadata, null, 2) }}</pre>
        </AppDisclosure>
      </template>
    </AppDataTable>
    <template
      v-if="moreError"
      #pagination-start
    >
      <p role="alert">{{ moreError }}</p>
    </template>
  </AppCollectionPage>
</template>

<style scoped>
.audit__filter-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
.audit__metadata {
  margin-top: var(--space-8);
  padding: var(--space-8);
  overflow-wrap: anywhere;
  white-space: pre-wrap;
  border-radius: var(--radius-control-s);
  background: var(--surface-2);
  color: var(--text-1);
  font-family: var(--font-mono);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}
</style>
