<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  extractRestoreConflict,
  workspaceApi,
  type RestoreConflictDetails,
  type TrashItem,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { useOperationsCenter } from './useOperationsCenter';
import WorkspaceNavigation from './WorkspaceNavigation.vue';

const TRASH_CATEGORIES = [
  'all',
  'files',
  'documents',
  'lessons',
  'homework',
  'tests',
  'chats',
] as const;

const { t, te, locale } = useI18n();
const toast = useToast();
const operations = useOperationsCenter();

const loading = ref(true);
const needsOrganization = ref(false);
const error = ref('');
const items = ref<TrashItem[]>([]);
const total = ref(0);
const offset = ref(0);
const limit = ref(25);
const hasMore = ref(false);
const category = ref<string>('all');
const nowMs = ref(Date.now());
let ticker: ReturnType<typeof setInterval> | null = null;
let loadRequest: AbortController | undefined;

// Conflict modal state
const conflictOpen = ref(false);
const conflictItem = ref<TrashItem | null>(null);
const conflictDetails = ref<RestoreConflictDetails | null>(null);

// Purge single item modal state
const purgeOpen = ref(false);
const purgeTarget = ref<TrashItem | null>(null);

// Empty trash modal state
const emptyOpen = ref(false);
interface TrashMutation {
  action: 'restore' | 'rename' | 'purge' | 'empty';
  organizationId: string;
  category: string;
  itemId?: string;
}
const activeMutation = shallowRef<TrashMutation | null>(null);
const columns = computed<AppDataTableColumn<TrashItem>[]>(() => [
  { key: 'title', label: t('workspace.trashItem'), mobile: 'primary' },
  { key: 'category', label: t('workspace.trashCategory') },
  { key: 'deletedAt', label: t('workspace.trashDeletedAt'), format: 'datetime' },
  { key: 'originalPath', label: t('workspace.trashOriginalPath') },
]);

const categoryOptions = computed(() => {
  const dynamic = new Set<string>(TRASH_CATEGORIES);
  for (const item of items.value) {
    if (item.category) dynamic.add(item.category);
  }
  return Array.from(dynamic);
});

function categoryLabel(cat: string): string {
  const key = `workspace.cat_${cat}`;
  return te(key) ? t(key) : cat;
}

const categoryFilterOptions = computed(() =>
  categoryOptions.value.map((cat) => ({ value: cat, label: categoryLabel(cat) })),
);

function formatExpiryCountdown(expiresAt?: string | null): string {
  if (!expiresAt) return '';
  const diffMs = Date.parse(expiresAt) - nowMs.value;
  if (!Number.isFinite(diffMs)) return '';
  if (diffMs <= 0) return t('workspace.trashExpired');
  const totalSec = Math.floor(diffMs / 1000);
  const days = Math.floor(totalSec / 86400);
  const hours = Math.floor((totalSec % 86400) / 3600);
  const minutes = Math.floor((totalSec % 3600) / 60);
  const format = (value: number, unit: 'day' | 'hour' | 'minute') =>
    new Intl.NumberFormat(locale.value, { style: 'unit', unit, unitDisplay: 'short' }).format(
      value,
    );
  const time =
    days > 0
      ? `${format(days, 'day')} ${format(hours, 'hour')}`
      : hours > 0
        ? `${format(hours, 'hour')} ${format(minutes, 'minute')}`
        : format(Math.max(1, minutes), 'minute');
  return t('workspace.trashExpiresIn', { time });
}

async function loadTrash(
  refresh = false,
  nextOffset = offset.value,
  nextLimit = limit.value,
): Promise<void> {
  loadRequest?.abort();
  const request = new AbortController();
  loadRequest = request;
  loading.value = true;
  error.value = '';
  try {
    const orgId = await operations.ensureOrganization(refresh);
    if (request.signal.aborted) return;
    needsOrganization.value = !orgId;
    if (!orgId) return;
    const res = await workspaceApi.listTrash(
      {
        category: category.value,
        limit: nextLimit,
        offset: nextOffset,
        organizationId: orgId,
      },
      request.signal,
    );
    if (request.signal.aborted || orgId !== operations.organizationId) return;
    items.value = res.items ?? [];
    total.value = res.total ?? items.value.length;
    limit.value = nextLimit;
    offset.value = res.offset ?? nextOffset;
    hasMore.value =
      res.hasMore ??
      (category.value === 'all'
        ? offset.value + items.value.length < total.value
        : items.value.length === limit.value);
  } catch (caught) {
    if (!request.signal.aborted) error.value = resolveErrorMessage(caught);
  } finally {
    if (loadRequest === request) loading.value = false;
  }
}

function startMutation(
  action: TrashMutation['action'],
  item?: TrashItem,
): TrashMutation | undefined {
  const organizationId = operations.organizationId;
  if (!organizationId || activeMutation.value) return;
  const mutation = { action, organizationId, itemId: item?.id, category: category.value };
  activeMutation.value = mutation;
  return mutation;
}

function finishMutation(mutation: TrashMutation): void {
  if (activeMutation.value === mutation) activeMutation.value = null;
}

function removeItem(item: TrashItem, mutation: TrashMutation): void {
  if (loading.value || category.value !== mutation.category) {
    void loadTrash();
    return;
  }
  items.value = items.value.filter((entry) => entry.id !== item.id);
  total.value = Math.max(0, total.value - 1);
  if (items.value.length === 0 && offset.value > 0) {
    void loadTrash(false, Math.max(0, offset.value - limit.value));
  } else if (hasMore.value) {
    void loadTrash();
  }
}

async function handleRestore(item: TrashItem, renameOnConflict = false): Promise<void> {
  const mutation = startMutation(renameOnConflict ? 'rename' : 'restore', item);
  if (!mutation) return;
  try {
    const res = await workspaceApi.restoreTrashItem(item.id, {
      renameOnConflict,
      organizationId: mutation.organizationId,
    });
    if (activeMutation.value !== mutation) return;
    if (res.restored) {
      removeItem(item, mutation);
      toast.success(t('workspace.trashRestored'));
      conflictOpen.value = false;
      conflictItem.value = null;
      conflictDetails.value = null;
    }
  } catch (caught) {
    if (activeMutation.value !== mutation) return;
    const conflict = extractRestoreConflict(caught);
    if (conflict && !renameOnConflict && category.value === mutation.category) {
      conflictItem.value = item;
      conflictDetails.value = conflict;
      conflictOpen.value = true;
      return;
    }
    toast.error(resolveErrorMessage(caught));
  } finally {
    finishMutation(mutation);
  }
}

async function confirmConflictRename(): Promise<void> {
  if (conflictOpen.value && conflictItem.value) {
    await handleRestore(conflictItem.value, true);
  }
}

function askPurge(item: TrashItem): void {
  if (activeMutation.value) return;
  purgeTarget.value = item;
  purgeOpen.value = true;
}

async function confirmPurge(): Promise<void> {
  const item = purgeTarget.value;
  if (!purgeOpen.value || !item) return;
  const mutation = startMutation('purge', item);
  if (!mutation) return;
  try {
    await workspaceApi.purgeTrashItem(item.id, mutation.organizationId);
    if (activeMutation.value !== mutation) return;
    removeItem(item, mutation);
    purgeOpen.value = false;
    purgeTarget.value = null;
    toast.success(t('workspace.trashPurged'));
  } catch (caught) {
    if (activeMutation.value === mutation) toast.error(resolveErrorMessage(caught));
  } finally {
    finishMutation(mutation);
  }
}

async function confirmEmptyTrash(): Promise<void> {
  if (!emptyOpen.value) return;
  const mutation = startMutation('empty');
  if (!mutation) return;
  try {
    const res = await workspaceApi.emptyTrash(mutation.organizationId);
    if (activeMutation.value !== mutation) return;
    loadRequest?.abort();
    loading.value = false;
    items.value = [];
    total.value = 0;
    offset.value = 0;
    hasMore.value = false;
    emptyOpen.value = false;
    toast.success(t('workspace.trashEmptied', { count: res.purgedCount }));
  } catch (caught) {
    if (activeMutation.value === mutation) toast.error(resolveErrorMessage(caught));
  } finally {
    finishMutation(mutation);
  }
}

watch(
  [category, () => operations.organizationId, coreAdminSessionEpoch],
  ([, organization, session], [, previousOrganization, previousSession]) => {
    if (organization !== previousOrganization || session !== previousSession) {
      activeMutation.value = null;
    }
    items.value = [];
    total.value = 0;
    offset.value = 0;
    hasMore.value = false;
    conflictOpen.value = purgeOpen.value = emptyOpen.value = false;
    conflictItem.value = purgeTarget.value = null;
    conflictDetails.value = null;
    void loadTrash();
  },
  { flush: 'sync' },
);

onMounted(() => {
  void loadTrash();
  ticker = setInterval(() => {
    nowMs.value = Date.now();
  }, 60_000);
});

onBeforeUnmount(() => {
  loadRequest?.abort();
  activeMutation.value = null;
  if (ticker) clearInterval(ticker);
});
</script>

<template>
  <AppCollectionPage
    class="ws-trash"
    :title="t('workspace.trashTitle')"
    title-visually-hidden
    :show-pagination="false"
    data-testid="trash-page"
  >
    <template #toolbar>
      <WorkspaceNavigation />
    </template>

    <AppDataTable
      :columns="columns"
      :rows="items"
      row-key="id"
      :row-attrs="() => ({ 'data-testid': 'trash-item' })"
      :label="t('workspace.trashTitle')"
      :loading="loading"
      :error="error || null"
      :empty="needsOrganization ? t('workspace.noOrganization') : t('workspace.trashEmptyState')"
      :pagination="
        needsOrganization
          ? undefined
          : {
              offset,
              limit,
              total: category === 'all' ? total : null,
              hasMore,
              selectPageSize: true,
            }
      "
      mobile-layout="accordion"
      @retry="loadTrash(true)"
      @update:offset="loadTrash(false, $event)"
      @update:page-size="loadTrash(false, 0, $event)"
    >
      <template #filters>
        <AppDropdown
          v-model="category"
          :label="t('workspace.trashCategory')"
          :options="categoryFilterOptions"
        />
      </template>
      <template #toolbar-actions>
        <AppButton
          icon="restart"
          :label="t('common.refresh')"
          :disabled="loading"
          @click="loadTrash(true)"
        />
        <AppButton
          v-if="items.length > 0"
          leading-icon="trash"
          size="s"
          variant="danger"
          :disabled="!!activeMutation"
          data-testid="trash-empty-btn"
          @click="emptyOpen = true"
        >
          {{ t('workspace.trashEmptyAction') }}
        </AppButton>
      </template>
      <template #cell-title="{ row }">
        <strong>{{ row.title }}</strong>
        <div v-if="row.subtitle">{{ row.subtitle }}</div>
      </template>
      <template #cell-category="{ row }">
        <AppBadge variant="neutral">{{ categoryLabel(row.category) }}</AppBadge>
        <AppBadge
          v-if="row.expiresAt"
          variant="warning"
        >
          {{ formatExpiryCountdown(row.expiresAt) }}
        </AppBadge>
      </template>
      <template #actions="{ row }">
        <AppButton
          v-if="row.canRestore !== false"
          icon="undo"
          :label="t('workspace.trashRestore')"
          size="s"
          variant="secondary"
          :disabled="!!activeMutation"
          :loading="activeMutation?.action === 'restore' && activeMutation.itemId === row.id"
          data-testid="trash-restore-btn"
          @click="handleRestore(row)"
        />
        <AppButton
          icon="trash"
          :label="t('workspace.trashPurge')"
          size="s"
          variant="danger"
          :disabled="!!activeMutation"
          data-testid="trash-purge-btn"
          @click="askPurge(row)"
        />
      </template>
    </AppDataTable>

    <template #overlays>
      <!-- Restore Conflict Dialog -->
      <div data-testid="trash-conflict-dialog">
        <AppConfirmDialog
          v-model="conflictOpen"
          :title="$t('workspace.trashConflictTitle')"
          :description="
            conflictDetails?.suggestedName
              ? $t('workspace.trashConflictDesc', { suggested: conflictDetails.suggestedName })
              : conflictDetails?.message
          "
          :confirm-label="
            conflictDetails?.suggestedName
              ? $t('workspace.trashConflictRename', { suggested: conflictDetails.suggestedName })
              : $t('workspace.trashRestore')
          "
          :busy="activeMutation?.action === 'rename'"
          @confirm="confirmConflictRename"
        />
      </div>

      <!-- Purge Single Confirmation -->
      <AppConfirmDialog
        v-model="purgeOpen"
        :title="$t('workspace.trashPurgeConfirmTitle')"
        :description="$t('workspace.trashPurgeConfirmDesc', { name: purgeTarget?.title ?? '' })"
        :confirm-label="$t('workspace.trashPurge')"
        :busy="activeMutation?.action === 'purge'"
        danger
        @confirm="confirmPurge"
      />

      <!-- Empty Trash Confirmation -->
      <AppConfirmDialog
        v-model="emptyOpen"
        :title="$t('workspace.trashEmptyConfirmTitle')"
        :description="$t('workspace.trashEmptyConfirmDesc')"
        :confirm-label="$t('workspace.trashEmptyAction')"
        :busy="activeMutation?.action === 'empty'"
        danger
        @confirm="confirmEmptyTrash"
      />
    </template>
  </AppCollectionPage>
</template>
