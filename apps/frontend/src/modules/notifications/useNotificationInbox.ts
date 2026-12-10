import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  notificationsApi,
  type NotificationGroup,
  type NotificationItem,
  type PushStatusInfo,
} from '@/shared/api/notificationsApi';
import { ApiError } from '@/shared/api/errors';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { chatT } from '@/modules/chat/chatI18n';
import { useNotifications } from './useNotifications';
import { NOTIFICATION_CATEGORIES } from './notificationCategories';

interface InboxOptions {
  pageSize?: number;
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
  const offset = ref(0);
  const pageSize = options.pageSize ?? 50;
  const hasMore = ref(false);
  const loading = ref(false);
  const loadError = ref('');
  const selectedIds = ref<string[]>([]);
  const bulkBusy = ref(false);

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

  const displayedGroups = computed<NotificationGroup[]>(() => {
    if (!groupedView.value) {
      return [{ key: 'all', count: items.value.length, items: items.value }];
    }
    const map = new Map<string, NotificationItem[]>();
    for (const item of items.value) {
      const key = item.groupKey || item.category;
      const list = map.get(key) ?? [];
      list.push(item);
      map.set(key, list);
    }
    return Array.from(map.entries()).map(([key, groupItems]) => {
      const category = key.includes(':') ? key.split(':')[0] : key;
      const label = NOTIFICATION_CATEGORIES.find(([value]) => value === category)?.[1];
      return {
        key,
        category: groupItems[0]?.category,
        label: label ? chatT(label) : key,
        count: groupItems.length,
        unreadCount: groupItems.filter((it) => !it.readAt && !it.archivedAt).length,
        items: groupItems,
      };
    });
  });

  const allSelected = computed(
    () => items.value.length > 0 && selectedIds.value.length === items.value.length,
  );

  const hasSelectedRead = computed(() =>
    items.value.some(
      (item) => selectedIds.value.includes(item.id) && item.readAt && !item.archivedAt,
    ),
  );

  const hasSelectedArchived = computed(() =>
    items.value.some((item) => selectedIds.value.includes(item.id) && item.archivedAt),
  );

  function isSelected(id: string): boolean {
    return selectedIds.value.includes(id);
  }

  function toggleSelect(id: string): void {
    if (isSelected(id)) {
      selectedIds.value = selectedIds.value.filter((x) => x !== id);
    } else {
      selectedIds.value = [...selectedIds.value, id];
    }
  }

  function toggleSelectAll(): void {
    if (allSelected.value) {
      selectedIds.value = [];
    } else {
      selectedIds.value = items.value.map((it) => it.id);
    }
  }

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
          limit: pageSize,
          category: categoryFilter.value || undefined,
          unreadOnly: unreadOnly.value || undefined,
          includeArchived: includeArchived.value || undefined,
          subscriptionId: options.getSubscriptionId() || undefined,
          grouped: groupedView.value || undefined,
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
      selectedIds.value = selectedIds.value.filter((id) =>
        items.value.some((item) => item.id === id),
      );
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
    const scope = currentScope();
    const token = scopeRevision;
    try {
      const res = await notificationsApi.markAllRead(
        scope.organizationId,
        categoryFilter.value || undefined,
        scope.parentStudentId,
      );
      if (!isScopeCurrent(token)) return;
      for (const it of items.value) {
        if (!it.readAt && !it.archivedAt) it.readAt = new Date().toISOString();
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
    }
  }

  async function handleBulkRead(read = true): Promise<void> {
    if (selectedIds.value.length === 0) return;
    const scope = currentScope();
    const token = scopeRevision;
    bulkBusy.value = true;
    try {
      const res = await notificationsApi.bulkRead(
        scope.organizationId,
        { ids: selectedIds.value, category: categoryFilter.value || undefined, read },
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
    if (!readOnly && selectedIds.value.length === 0) return;
    const scope = currentScope();
    const token = scopeRevision;
    bulkBusy.value = true;
    try {
      const res = await notificationsApi.bulkArchive(
        scope.organizationId,
        readOnly
          ? { readOnly: true, category: categoryFilter.value || undefined }
          : { ids: selectedIds.value, category: categoryFilter.value || undefined, archived },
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
      if (groupedView.value) {
        void refresh();
      }
    } catch (caught) {
      if (isScopeCurrent(token)) mutationFailed(caught);
    } finally {
      if (isScopeCurrent(token)) bulkBusy.value = false;
    }
  }

  watch(
    [categoryFilter, groupedView, unreadOnly, includeArchived],
    () => {
      if (suppressFilterWatch) return;
      if (offset.value) offset.value = 0;
      else void refresh();
    },
    { flush: 'sync' },
  );

  watch(
    offset,
    () => {
      if (!suppressFilterWatch) void refresh();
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

  function reset(): void {
    scopeRevision += 1;
    latestRequest += 1;
    listController?.abort();
    mutationController.abort();
    mutationController = new AbortController();
    suppressFilterWatch = true;
    try {
      items.value = [];
      unreadCount.value = 0;
      categoryFilter.value = '';
      groupedView.value = false;
      unreadOnly.value = false;
      includeArchived.value = false;
      offset.value = 0;
      hasMore.value = false;
      loading.value = false;
      loadError.value = '';
      selectedIds.value = [];
      bulkBusy.value = false;
    } finally {
      suppressFilterWatch = false;
    }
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
    offset,
    pageSize,
    hasMore,
    loading,
    loadError,
    selectedIds,
    bulkBusy,
    displayedGroups,
    allSelected,
    hasSelectedRead,
    hasSelectedArchived,
    isSelected,
    toggleSelect,
    toggleSelectAll,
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
