import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  notificationsApi,
  type NotificationItem,
  type PushStatusInfo,
} from '@/shared/api/notificationsApi';
import { ApiError } from '@/shared/api/errors';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import {
  defaultCollectionPageSize,
  readCollectionPageSize,
} from '@/shared/ui/data/collectionPreferences';
import { useNotifications } from './useNotifications';

interface InboxOptions {
  preview?: boolean;
  searchKinds: (query: string) => string[];
  organizationId: () => string;
  personId: () => string;
  parentStudentId: () => string | undefined;
  getSubscriptionId: () => string | null;
  onPushStatus: (status: PushStatusInfo | null) => void;
  onAccessDenied: () => void;
}

interface InboxScope {
  organizationId: string;
  personId: string;
  parentStudentId?: string;
}

export function useNotificationInbox(options: InboxOptions) {
  const { t } = useI18n();
  const notifications = useNotifications();
  const toast = useToast();

  const items = ref<NotificationItem[]>([]);
  const unreadCount = ref(0);
  const categoryFilter = ref('');
  const groupedView = ref(false);
  const unreadOnly = ref(false);
  const includeArchived = ref(false);
  const query = ref('');
  const search = ref('');
  const offset = ref(0);
  const pageSize = ref(options.preview ? 5 : defaultCollectionPageSize);
  const total = ref<number | null>(null);
  const hasMore = ref(false);
  const loading = ref(false);
  const loadError = ref('');
  const selectedIds = ref<string[]>([]);
  const selecting = ref(false);
  const bulkBusy = ref(false);
  const markingAllRead = ref(false);

  let latestRequest = 0;
  let listController: AbortController | null = null;
  let mutationController = new AbortController();
  let scopeRevision = 0;
  let suppressFilterWatch = false;

  function currentScope(): InboxScope {
    return {
      organizationId: options.organizationId(),
      personId: options.personId(),
      parentStudentId: options.parentStudentId(),
    };
  }

  function scopeToken(): number {
    return scopeRevision;
  }

  function isScopeCurrent(token: number): boolean {
    return token === scopeRevision;
  }

  function mutationFailed(error: unknown): void {
    if (options.parentStudentId() && error instanceof ApiError) {
      if (error.status === 403) {
        options.onAccessDenied();
        return;
      }
      if (error.status === 404) {
        void refresh();
        return;
      }
    }
    toast.error(resolveErrorMessage(error));
  }

  const targets = computed(() => {
    const selection = new Set(selectedIds.value);
    const read: string[] = [];
    const unread: string[] = [];
    const archive: string[] = [];
    const restore: string[] = [];
    for (const item of items.value) {
      if (!selection.has(item.id)) continue;
      if (item.archivedAt) {
        restore.push(item.id);
      } else {
        archive.push(item.id);
        (item.readAt ? unread : read).push(item.id);
      }
    }
    return { read, unread, archive, restore };
  });

  async function refresh(): Promise<void> {
    const scope = currentScope();
    if (!scope.organizationId || !scope.personId) return;
    listController?.abort();
    const controller = new AbortController();
    listController = controller;
    const request = ++latestRequest;
    loading.value = true;
    loadError.value = '';
    try {
      const res = await notificationsApi.list(
        scope.organizationId,
        {
          offset: offset.value,
          limit: pageSize.value,
          category: categoryFilter.value || undefined,
          ...(options.preview ? {} : { includeTotal: true }),
          ...(search.value
            ? { q: search.value, searchKinds: options.searchKinds(search.value) }
            : {}),
          unreadOnly: unreadOnly.value || undefined,
          includeArchived: includeArchived.value || undefined,
          subscriptionId: options.getSubscriptionId() || undefined,
        },
        controller.signal,
        scope.parentStudentId,
      );
      if (request !== latestRequest) return;
      items.value = res.items ?? [];
      unreadCount.value = res.unreadCount;
      notifications.acceptCount(
        scope.organizationId,
        scope.personId,
        scope.parentStudentId,
        res.unreadCount,
      );
      options.onPushStatus(res.pushStatus ?? null);
      hasMore.value = res.hasMore;
      total.value = res.total ?? null;
      selectedIds.value = selectedIds.value.filter((id) =>
        items.value.some((item) => item.id === id),
      );
      if (total.value !== null && offset.value > 0 && offset.value >= total.value) {
        offset.value = Math.floor(Math.max(0, total.value - 1) / pageSize.value) * pageSize.value;
      }
    } catch (caught) {
      if (request === latestRequest) {
        if (
          scope.parentStudentId &&
          caught instanceof ApiError &&
          [403, 404].includes(caught.status)
        ) {
          items.value = [];
          options.onAccessDenied();
        }
        loadError.value = resolveErrorMessage(caught);
      }
    } finally {
      if (request === latestRequest) loading.value = false;
    }
  }

  async function markRead(item: NotificationItem): Promise<void> {
    const scope = currentScope();
    const token = scopeRevision;
    try {
      const res = await notificationsApi.markRead(
        scope.organizationId,
        item.id,
        scope.parentStudentId,
        mutationController.signal,
      );
      if (!isScopeCurrent(token)) return;
      item.readAt = new Date().toISOString();
      unreadCount.value = res.unreadCount;
      notifications.changed(
        scope.organizationId,
        scope.personId,
        scope.parentStudentId,
        res.unreadCount,
      );
      if (unreadOnly.value) void refresh();
    } catch (caught) {
      if (isScopeCurrent(token)) mutationFailed(caught);
    }
  }

  async function markAllRead(): Promise<void> {
    if (markingAllRead.value || !unreadCount.value) return;
    const scope = currentScope();
    const token = scopeRevision;
    const category = categoryFilter.value || undefined;
    markingAllRead.value = true;
    try {
      const res = await notificationsApi.markAllRead(
        scope.organizationId,
        category,
        scope.parentStudentId,
        mutationController.signal,
      );
      if (!isScopeCurrent(token)) return;
      const now = new Date().toISOString();
      for (const it of items.value) {
        if (!it.readAt && !it.archivedAt && (!category || it.category === category))
          it.readAt = now;
      }
      unreadCount.value = res.unreadCount;
      notifications.changed(
        scope.organizationId,
        scope.personId,
        scope.parentStudentId,
        res.unreadCount,
      );
      if (unreadOnly.value) void refresh();
    } catch (caught) {
      if (isScopeCurrent(token)) mutationFailed(caught);
    } finally {
      if (isScopeCurrent(token)) markingAllRead.value = false;
    }
  }

  async function handleBulkRead(read = true): Promise<void> {
    const ids = read ? targets.value.read : targets.value.unread;
    if (bulkBusy.value || !ids.length) return;
    const scope = currentScope();
    const token = scopeRevision;
    bulkBusy.value = true;
    try {
      const res = await notificationsApi.bulkRead(
        scope.organizationId,
        { ids, category: categoryFilter.value || undefined, read },
        scope.parentStudentId,
      );
      if (!isScopeCurrent(token)) return;
      const now = new Date().toISOString();
      for (const item of items.value) {
        if (res.ids.includes(item.id)) item.readAt = read ? now : null;
      }
      unreadCount.value = res.unreadCount;
      selectedIds.value = [];
      notifications.changed(
        scope.organizationId,
        scope.personId,
        scope.parentStudentId,
        res.unreadCount,
      );
      if (read) toast.success(t('workspace.notificationsBulkReadDone'));
      if (unreadOnly.value) void refresh();
    } catch (caught) {
      if (isScopeCurrent(token)) mutationFailed(caught);
    } finally {
      if (isScopeCurrent(token)) bulkBusy.value = false;
    }
  }

  async function handleBulkArchive(readOnly = false, archived = true): Promise<void> {
    const ids = archived ? targets.value.archive : targets.value.restore;
    if (bulkBusy.value || (!readOnly && !ids.length)) return;
    const scope = currentScope();
    const token = scopeRevision;
    bulkBusy.value = true;
    try {
      const res = await notificationsApi.bulkArchive(
        scope.organizationId,
        readOnly
          ? { readOnly: true, category: categoryFilter.value || undefined }
          : { ids, category: categoryFilter.value || undefined, archived },
        scope.parentStudentId,
      );
      if (!isScopeCurrent(token)) return;
      unreadCount.value = res.unreadCount;
      for (const item of items.value) {
        if (res.ids.includes(item.id)) {
          item.archivedAt = archived ? new Date().toISOString() : null;
        }
      }
      if (!includeArchived.value) items.value = items.value.filter((item) => !item.archivedAt);
      selectedIds.value = [];
      notifications.changed(
        scope.organizationId,
        scope.personId,
        scope.parentStudentId,
        res.unreadCount,
      );
      if (archived) toast.success(t('workspace.notificationsBulkArchivedDone'));
    } catch (caught) {
      if (isScopeCurrent(token)) mutationFailed(caught);
    } finally {
      if (isScopeCurrent(token)) bulkBusy.value = false;
    }
  }

  function applySearch(): void {
    search.value = query.value.trim();
  }

  watch(query, (value, _previous, onCleanup) => {
    if (value.trim() === search.value) return;
    const timer = setTimeout(applySearch, value.trim() ? 240 : 0);
    onCleanup(() => clearTimeout(timer));
  });

  watch(
    [categoryFilter, unreadOnly, includeArchived, search, pageSize],
    () => {
      if (suppressFilterWatch) return;
      selectedIds.value = [];
      items.value = [];
      hasMore.value = false;
      total.value = null;
      if (offset.value) offset.value = 0;
      else void refresh();
    },
    { flush: 'sync' },
  );

  function setSelectionMode(active: boolean): void {
    selecting.value = active;
    if (!active) selectedIds.value = [];
  }

  function setPageSize(size: number): void {
    pageSize.value = readCollectionPageSize(size);
  }

  watch(
    offset,
    () => {
      if (suppressFilterWatch) return;
      selectedIds.value = [];
      void refresh();
    },
    { flush: 'sync' },
  );

  watch(
    () => notifications.revision,
    () => {
      const scope = currentScope();
      if (notifications.matches(scope.organizationId, scope.personId, scope.parentStudentId)) {
        void refresh();
      }
    },
  );

  function resetFilters(): void {
    suppressFilterWatch = true;
    try {
      categoryFilter.value = '';
      unreadOnly.value = false;
      includeArchived.value = false;
      query.value = '';
      search.value = '';
      offset.value = 0;
      selectedIds.value = [];
    } finally {
      suppressFilterWatch = false;
    }
  }

  function clearFilters(): void {
    resetFilters();
    items.value = [];
    hasMore.value = false;
    total.value = null;
    void refresh();
  }

  function reset(): void {
    scopeRevision += 1;
    latestRequest += 1;
    listController?.abort();
    mutationController.abort();
    mutationController = new AbortController();
    resetFilters();
    setSelectionMode(false);
    items.value = [];
    unreadCount.value = 0;
    groupedView.value = false;
    hasMore.value = false;
    total.value = null;
    loading.value = false;
    loadError.value = '';
    bulkBusy.value = false;
    markingAllRead.value = false;
    const scope = currentScope();
    if (!scope.organizationId || !scope.personId) return;
    void refresh();
  }

  function dispose(): void {
    scopeRevision += 1;
    latestRequest += 1;
    listController?.abort();
    mutationController.abort();
  }

  return {
    items,
    unreadCount,
    categoryFilter,
    groupedView,
    unreadOnly,
    includeArchived,
    query,
    search,
    applySearch,
    offset,
    pageSize,
    setPageSize,
    total,
    hasMore,
    loading,
    loadError,
    selectedIds,
    selecting,
    setSelectionMode,
    bulkBusy,
    markingAllRead,
    targets,
    clearFilters,
    refresh,
    markRead,
    markAllRead,
    handleBulkRead,
    handleBulkArchive,
    scopeToken,
    isScopeCurrent,
    reset,
    dispose,
  };
}
