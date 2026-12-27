<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { useWorkspacePreference } from '@/shared/composables/useWorkspacePreference';
import { readCollectionPagination } from '@/shared/ui/data/collectionPreferences';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  extractRestoreConflict,
  workspaceApi,
  type RestoreConflictDetails,
  type TrashItem,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { useOperationsCenter } from './useOperationsCenter';
import { categoryLabel } from './workspaceLabels';
import TrashItemPreview from './TrashItemPreview.vue';

const TRASH_CATEGORIES = ['all', 'files', 'homework', 'activities'] as const;

const { t, locale } = useI18n();
const toast = useToast();
const operations = useOperationsCenter();
const auth = useAdminAuthStore();

const loading = ref(true);
const needsOrganization = ref(false);
const error = ref('');
const items = ref<TrashItem[]>([]);
const total = ref(0);
const offset = ref(0);
const preferenceOrganization = () => operations.organizationId ?? undefined;
const { value: savedPagination, ready: preferencesReady } = useWorkspacePreference(
  () => 'collections.trash.pagination',
  readCollectionPagination,
  preferenceOrganization,
);
const limit = computed(() => savedPagination.value.size);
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
const canEmptyOrganizationTrash = ref(false);
const emptyScope = ref<'personal' | 'organization' | null>(null);
const emptyOrganization = computed(() => emptyScope.value === 'organization');
interface TrashMutation {
  action: 'restore' | 'rename' | 'purge' | 'empty';
  organizationId: string;
  category: string;
}
const activeMutation = shallowRef<TrashMutation | null>(null);
const columns = computed<AppDataTableColumn<TrashItem>[]>(() => [
  { key: 'title', label: t('workspace.trashItem'), mobile: 'primary', width: '53%' },
  { key: 'category', label: t('workspace.trashCategory'), mobile: 'hidden', width: '17%' },
  { key: 'expiresAt', label: t('workspace.trashPermanentAt') },
]);

const categoryFilterOptions = computed(() =>
  TRASH_CATEGORIES.map((cat) => ({ value: cat, label: categoryLabel(cat) })),
);

function displayDate(value: string): string {
  return formatDateTime(value, locale.value, auth.identity?.timezone ?? undefined);
}

function itemDetails(item: TrashItem): string {
  const location = item.originalPath ?? (item.entityType === 'media.asset' ? null : item.subtitle);
  const size = item.metadata?.sizeBytes;
  return [
    location === item.title ? null : location,
    typeof size === 'number' ? formatFileSize(size, locale.value) : null,
  ]
    .filter(Boolean)
    .join(' · ');
}

function rowMenu(item: TrashItem): ContextMenuItem[] {
  const disabled = activeMutation.value !== null;
  const actions: ContextMenuItem[] = [];
  if (item.canRestore !== false) {
    actions.push({ id: 'restore', icon: 'undo', label: t('workspace.trashRestore'), disabled });
  }
  actions.push({
    id: 'purge',
    icon: 'trash',
    label: t('workspace.trashPurge'),
    danger: true,
    disabled,
  });
  return actions;
}

function selectRowCommand(command: MenuItem, item: TrashItem): void {
  if (command.id === 'restore') void handleRestore(item);
  if (command.id === 'purge') askPurge(item);
}

async function loadTrash(refresh = false, nextOffset = offset.value): Promise<void> {
  if (!preferencesReady.value) return;
  loadRequest?.abort();
  const request = new AbortController();
  loadRequest = request;
  loading.value = true;
  error.value = '';
  try {
    const orgId = await operations.ensureOrganization(refresh);
    if (request.signal.aborted) return;
    needsOrganization.value = !orgId;
    if (!orgId || !preferencesReady.value) return;
    const nextLimit = limit.value;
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
    canEmptyOrganizationTrash.value = res.canEmptyOrganizationTrash === true;
    total.value = res.total ?? items.value.length;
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

function goToPage(next: number): void {
  if (category.value === 'all') savedPagination.value = { size: limit.value, offset: next };
  void loadTrash(false, next);
}

function selectPageSize(size: number): void {
  savedPagination.value = { size, offset: 0 };
  void loadTrash(false, 0);
}

function startMutation(action: TrashMutation['action']): TrashMutation | undefined {
  const organizationId = operations.organizationId;
  if (!organizationId || activeMutation.value) return;
  const mutation = { action, organizationId, category: category.value };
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
  const mutation = startMutation(renameOnConflict ? 'rename' : 'restore');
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
  const mutation = startMutation('purge');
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
  if (!emptyScope.value || (emptyOrganization.value && !canEmptyOrganizationTrash.value)) return;
  const mutation = startMutation('empty');
  if (!mutation) return;
  try {
    const res = emptyOrganization.value
      ? await workspaceApi.emptyOrganizationTrash(mutation.organizationId)
      : await workspaceApi.emptyTrash(mutation.organizationId);
    if (activeMutation.value !== mutation) return;
    emptyScope.value = null;
    toast.success(t('workspace.trashEmptied', { count: res.purgedCount }));
    await loadTrash(false, 0);
  } catch (caught) {
    if (activeMutation.value === mutation) toast.error(resolveErrorMessage(caught));
  } finally {
    finishMutation(mutation);
  }
}

watch(
  [category, () => operations.organizationId, coreAdminSessionEpoch, preferencesReady],
  (
    [currentCategory, organization, session, ready],
    [previousCategory, previousOrganization, previousSession],
  ) => {
    if (!ready || organization !== previousOrganization || session !== previousSession) {
      activeMutation.value = null;
    }
    items.value = [];
    total.value = 0;
    offset.value =
      currentCategory === 'all' && previousCategory === currentCategory
        ? savedPagination.value.offset
        : 0;
    hasMore.value = false;
    conflictOpen.value = purgeOpen.value = false;
    emptyScope.value = null;
    canEmptyOrganizationTrash.value = false;
    conflictItem.value = purgeTarget.value = null;
    conflictDetails.value = null;
    loadRequest?.abort();
    loading.value = true;
    if (ready) void loadTrash();
  },
  { flush: 'sync' },
);

onMounted(() => {
  void loadTrash(false, category.value === 'all' ? savedPagination.value.offset : 0);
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
    :show-pagination="false"
    data-testid="trash-page"
  >
    <AppDataTable
      refreshable
      :columns="columns"
      :rows="items"
      row-key="id"
      :row-attrs="() => ({ 'data-testid': 'trash-item' })"
      :row-menu="rowMenu"
      :label="t('workspace.trashTitle')"
      :loading="loading"
      :error="error || null"
      :empty="needsOrganization ? t('workspace.noOrganization') : t('workspace.trashEmptyState')"
      :search-active="!needsOrganization && category !== 'all'"
      @clear-search="category = 'all'"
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
      mobile-layout="list"
      fixed
      @retry="loadTrash(true)"
      @update:offset="goToPage"
      @update:page-size="selectPageSize"
      @row-command="selectRowCommand"
    >
      <template #filters>
        <AppDropdown
          v-model="category"
          :label="t('workspace.trashCategory')"
          :options="categoryFilterOptions"
          fit="content"
        />
      </template>
      <template #toolbar-actions>
        <AppButton
          v-if="items.length > 0"
          leading-icon="trash"
          size="m"
          variant="danger"
          :disabled="!!activeMutation"
          data-testid="trash-empty-btn"
          @click="emptyScope = 'personal'"
        >
          {{ t('workspace.trashEmptyAction') }}
        </AppButton>
        <AppButton
          v-if="canEmptyOrganizationTrash && items.length > 0"
          leading-icon="trash"
          size="m"
          variant="danger"
          :disabled="!!activeMutation"
          data-testid="trash-empty-organization-btn"
          @click="emptyScope = 'organization'"
        >
          {{ t('workspace.trashOrganizationAction') }}
        </AppButton>
      </template>
      <template #cell-title="{ row }">
        <div class="ws-trash__file">
          <TrashItemPreview
            v-if="
              row.entityType === 'media.asset' ||
              row.entityType === 'storage.file' ||
              row.category === 'files'
            "
            :item="row"
            :organization-id="operations.organizationId"
          />
          <div class="ws-trash__file-text">
            <strong>{{ row.title }}</strong>
            <span
              v-if="itemDetails(row)"
              class="app-caption"
            >
              {{ itemDetails(row) }}
            </span>
          </div>
        </div>
      </template>
      <template #cell-category="{ row }">
        <AppBadge variant="neutral">{{ categoryLabel(row.category) }}</AppBadge>
      </template>
      <template #cell-expiresAt="{ row }">
        <div class="ws-trash__file-text">
          <time
            v-if="row.expiresAt && Date.parse(row.expiresAt) > nowMs"
            :datetime="row.expiresAt"
          >
            {{ displayDate(row.expiresAt) }}
          </time>
          <AppBadge
            v-else-if="row.expiresAt && Date.parse(row.expiresAt) <= nowMs"
            variant="warning"
          >
            {{ t('workspace.trashExpired') }}
          </AppBadge>
          <span
            v-else
            class="app-caption"
          >
            {{ t('workspace.trashNoExpiry') }}
          </span>
          <span class="app-caption">
            {{ t('workspace.trashMovedOn', { date: displayDate(row.deletedAt) }) }}
          </span>
        </div>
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
              : $t('workspace.trashConflictWithoutSuggestion')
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
        :model-value="emptyScope !== null"
        :title="
          emptyOrganization
            ? t('workspace.trashOrganizationConfirmTitle')
            : t('workspace.trashEmptyConfirmTitle')
        "
        :description="
          emptyOrganization
            ? t('workspace.trashOrganizationConfirmDesc')
            : t('workspace.trashEmptyConfirmDesc')
        "
        :confirm-label="
          emptyOrganization
            ? t('workspace.trashOrganizationAction')
            : t('workspace.trashEmptyAction')
        "
        @update:model-value="emptyScope = null"
        :busy="activeMutation?.action === 'empty'"
        danger
        @confirm="confirmEmptyTrash"
      />
    </template>
  </AppCollectionPage>
</template>

<style scoped>
.ws-trash__file {
  display: flex;
  align-items: center;
  gap: var(--space-12);
  min-inline-size: 0;
}

.ws-trash__file-text {
  display: grid;
  justify-items: start;
  gap: var(--space-4);
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
</style>
