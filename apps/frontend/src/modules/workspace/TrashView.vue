<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { RotateCw, Trash2 } from '@/shared/ui/icons';
import {
  extractRestoreConflict,
  workspaceApi,
  type RestoreConflictDetails,
  type TrashItem,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { formatDateTime } from '@/shared/formatting/date';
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

const { t, locale } = useI18n();
const toast = useToast();
const operations = useOperationsCenter();

const loading = ref(true);
const needsOrganization = ref(false);
const error = ref('');
const items = ref<TrashItem[]>([]);
const total = ref(0);
const category = ref<string>('all');
const busyId = ref<string | null>(null);
const nowMs = ref(Date.now());
let ticker: ReturnType<typeof setInterval> | null = null;
let loadRequest: AbortController | undefined;

// Conflict modal state
const conflictOpen = ref(false);
const conflictBusy = ref(false);
const conflictItem = ref<TrashItem | null>(null);
const conflictDetails = ref<RestoreConflictDetails | null>(null);

// Purge single item modal state
const purgeOpen = ref(false);
const purgeBusy = ref(false);
const purgeTarget = ref<TrashItem | null>(null);

// Empty trash modal state
const emptyOpen = ref(false);
const emptyBusy = ref(false);

const categoryOptions = computed(() => {
  const dynamic = new Set<string>(TRASH_CATEGORIES);
  for (const item of items.value) {
    if (item.category) dynamic.add(item.category);
  }
  return Array.from(dynamic);
});

function categoryLabel(cat: string): string {
  const key = `workspace.cat_${cat}`;
  const translated = t(key);
  return translated === key ? cat : translated;
}

const categoryTabs = computed<AppTabItem[]>(() =>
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

async function loadTrash(refresh = false): Promise<void> {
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
        limit: 100,
        organizationId: orgId,
      },
      request.signal,
    );
    if (request.signal.aborted || orgId !== operations.organizationId) return;
    items.value = res.items ?? [];
    total.value = res.total ?? items.value.length;
  } catch (caught) {
    if (!request.signal.aborted) error.value = resolveErrorMessage(caught);
  } finally {
    if (loadRequest === request) loading.value = false;
  }
}

async function handleRestore(item: TrashItem, renameOnConflict = false): Promise<void> {
  busyId.value = item.id;
  try {
    const res = await workspaceApi.restoreTrashItem(item.id, {
      renameOnConflict,
      organizationId: operations.organizationId,
    });
    if (res.restored) {
      items.value = items.value.filter((entry) => entry.id !== item.id);
      total.value = Math.max(0, total.value - 1);
      toast.success(t('workspace.trashRestored'));
      conflictOpen.value = false;
      conflictItem.value = null;
      conflictDetails.value = null;
    }
  } catch (caught) {
    const conflict = extractRestoreConflict(caught);
    if (conflict && !renameOnConflict) {
      conflictItem.value = item;
      conflictDetails.value = conflict;
      conflictOpen.value = true;
      return;
    }
    toast.error(resolveErrorMessage(caught));
  } finally {
    busyId.value = null;
  }
}

async function confirmConflictRename(): Promise<void> {
  if (!conflictItem.value) return;
  conflictBusy.value = true;
  try {
    await handleRestore(conflictItem.value, true);
  } finally {
    conflictBusy.value = false;
  }
}

function askPurge(item: TrashItem): void {
  purgeTarget.value = item;
  purgeOpen.value = true;
}

async function confirmPurge(): Promise<void> {
  if (!purgeTarget.value) return;
  purgeBusy.value = true;
  try {
    await workspaceApi.purgeTrashItem(purgeTarget.value.id, operations.organizationId);
    items.value = items.value.filter((entry) => entry.id !== purgeTarget.value!.id);
    total.value = Math.max(0, total.value - 1);
    purgeOpen.value = false;
    purgeTarget.value = null;
    toast.success(t('workspace.trashPurged'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  } finally {
    purgeBusy.value = false;
  }
}

async function confirmEmptyTrash(): Promise<void> {
  emptyBusy.value = true;
  try {
    const res = await workspaceApi.emptyTrash(operations.organizationId);
    items.value = [];
    total.value = 0;
    emptyOpen.value = false;
    toast.success(t('workspace.trashEmptied', { count: res.purgedCount }));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  } finally {
    emptyBusy.value = false;
  }
}

watch([category, () => operations.organizationId], () => {
  items.value = [];
  total.value = 0;
  conflictOpen.value = purgeOpen.value = emptyOpen.value = false;
  void loadTrash();
});

onMounted(() => {
  void loadTrash();
  ticker = setInterval(() => {
    nowMs.value = Date.now();
  }, 60_000);
});

onBeforeUnmount(() => {
  loadRequest?.abort();
  if (ticker) clearInterval(ticker);
});
</script>

<template>
  <AppCollectionPage
    class="ws-trash"
    :title="$t('workspace.trashTitle')"
    title-visually-hidden
    :loading="loading"
    :error="error || null"
    :empty="
      needsOrganization
        ? t('workspace.noOrganization')
        : items.length === 0
          ? t('workspace.trashEmptyState')
          : null
    "
    :show-pagination="false"
    data-testid="trash-page"
    @retry="loadTrash(true)"
  >
    <template #toolbar>
      <WorkspaceNavigation>
        <template #actions>
          <AppIconButton
            :label="$t('common.refresh')"
            :disabled="loading"
            @click="loadTrash(true)"
          >
            <RotateCw
              :size="18"
              aria-hidden="true"
            />
          </AppIconButton>
          <AppButton
            v-if="items.length > 0"
            size="s"
            variant="danger"
            data-testid="trash-empty-btn"
            @click="emptyOpen = true"
          >
            <Trash2
              :size="16"
              aria-hidden="true"
            />
            {{ $t('workspace.trashEmptyAction') }}
          </AppButton>
        </template>
      </WorkspaceNavigation>
      <AppTabs
        v-model="category"
        :items="categoryTabs"
        :label="t('workspace.trashTitle')"
        size="s"
        scrollable
      />
    </template>

    <div class="ws-trash__list">
      <AppCard
        v-for="item in items"
        :key="item.id"
        class="ws-trash__item"
        data-testid="trash-item"
      >
        <div class="ws-trash__item-row">
          <div class="ws-trash__item-info">
            <div class="ws-trash__item-head">
              <strong class="ws-trash__item-title">{{ item.title }}</strong>
              <AppBadge variant="neutral">{{ categoryLabel(item.category) }}</AppBadge>
              <AppBadge
                v-if="item.expiresAt"
                variant="warning"
              >
                {{ formatExpiryCountdown(item.expiresAt) }}
              </AppBadge>
            </div>
            <p
              v-if="item.subtitle"
              class="ws-trash__item-meta"
            >
              {{ item.subtitle }}
            </p>
            <p class="ws-trash__item-meta">
              {{ $t('workspace.trashDeletedAt') }}: {{ formatDateTime(item.deletedAt, locale) }}
              <template v-if="item.originalPath">
                · {{ $t('workspace.trashOriginalPath') }}: {{ item.originalPath }}
              </template>
            </p>
          </div>

          <div class="ws-trash__item-actions">
            <AppButton
              icon="undo"
              :label="$t('workspace.trashRestore')"
              v-if="item.canRestore !== false"
              size="s"
              variant="secondary"
              :loading="busyId === item.id"
              data-testid="trash-restore-btn"
              @click="handleRestore(item)"
            />
            <AppButton
              icon="trash"
              :label="$t('workspace.trashPurge')"
              size="s"
              variant="danger"
              :disabled="busyId === item.id"
              data-testid="trash-purge-btn"
              @click="askPurge(item)"
            />
          </div>
        </div>
      </AppCard>
    </div>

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
          :busy="conflictBusy"
          @confirm="confirmConflictRename"
        />
      </div>

      <!-- Purge Single Confirmation -->
      <AppConfirmDialog
        v-model="purgeOpen"
        :title="$t('workspace.trashPurgeConfirmTitle')"
        :description="$t('workspace.trashPurgeConfirmDesc', { name: purgeTarget?.title ?? '' })"
        :confirm-label="$t('workspace.trashPurge')"
        :busy="purgeBusy"
        danger
        @confirm="confirmPurge"
      />

      <!-- Empty Trash Confirmation -->
      <AppConfirmDialog
        v-model="emptyOpen"
        :title="$t('workspace.trashEmptyConfirmTitle')"
        :description="$t('workspace.trashEmptyConfirmDesc')"
        :confirm-label="$t('workspace.trashEmptyAction')"
        :busy="emptyBusy"
        danger
        @confirm="confirmEmptyTrash"
      />
    </template>
  </AppCollectionPage>
</template>

<style scoped>
.ws-trash__list {
  display: flex;
  flex-direction: column;
  gap: var(--space-10);
}

.ws-trash__item-row {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-12);
}

.ws-trash__item-info {
  min-width: 0;
  flex: 1 1 260px;
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.ws-trash__item-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}

.ws-trash__item-title {
  font-size: var(--type-body-large-size);
  line-height: var(--type-body-large-line);
  font-weight: var(--type-body-large-emphasis-weight);
  color: var(--text-1);
}

.ws-trash__item-meta {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.ws-trash__item-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
