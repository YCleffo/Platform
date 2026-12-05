<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { formatZonedTime } from '@/shared/formatting/calendar';
import { useNotifications } from './useNotifications';
import { useEducationI18n } from '@/modules/education/i18n';
import { notificationTarget } from './notificationTarget';
import {
  notificationsApi,
  type NotificationDeliverySettings,
  type NotificationGroup,
  type NotificationItem,
  type NotificationPreference,
  type PushStatusInfo,
} from '@/shared/api/notificationsApi';
import { useToast } from '@/shared/composables/useToast';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { Archive, Bell, Check } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { chatT } from '@/modules/chat/chatI18n';

const props = defineProps<{
  organizationId: string;
  personId: string;
  education?: boolean;
  student?: boolean;
  timezone?: string;
  parentStudentId?: string;
}>();
const emit = defineEmits<{ accessDenied: [] }>();

const categories = [
  ['', 'catAll'],
  ['message', 'catMessage'],
  ['homework', 'catHomework'],
  ['assessment', 'catAssessment'],
  ['activity', 'catActivity'],
  ['schedule', 'catSchedule'],
  ['family', 'catFamily'],
  ['security', 'catSecurity'],
  ['system', 'catSystem'],
  ['general', 'catGeneral'],
] as const;

const router = useRouter();
const { t, locale } = useI18n();
const { t: educationT } = useEducationI18n();
const notifications = useNotifications();
const toast = useToast();

const items = ref<NotificationItem[]>([]);
const unreadCount = ref(0);
const categoryFilter = ref<string>('');
const groupedView = ref(false);
const unreadOnly = ref(false);
const includeArchived = ref(false);
const offset = ref(0);
const pageSize = 50;
const hasMore = ref(false);
const loading = ref(false);
const loadError = ref('');
const selectedIds = ref<string[]>([]);
const bulkBusy = ref(false);
const preferences = ref<NotificationPreference[]>([]);
const deliveryDraft = ref<NotificationDeliverySettings | null>(null);
const showPreferences = ref(false);
const savingPreferences = ref(false);
const loadingPreferences = ref(false);
const preferencesError = ref('');
const serverPushStatus = ref<PushStatusInfo | null>(null);
const browserPermission = ref<NotificationPermission>(
  typeof Notification === 'undefined' ? 'default' : Notification.permission,
);
const pushSubscriptionId = ref<string | null>(null);
const changingPush = ref(false);
let scopeRevision = 0;
let latestRequest = 0;
let listController: AbortController | null = null;
let scopeController = new AbortController();
function mutationFailed(error: unknown): void {
  if (props.parentStudentId && error instanceof ApiError) {
    if (error.status === 403) {
      emit('accessDenied');
      return;
    }
    if (error.status === 404) {
      void refresh();
      return;
    }
  }
  toast.error(resolveErrorMessage(error));
}

const effectivePushState = computed<{
  status:
    | 'active'
    | 'permission_denied'
    | 'not_configured'
    | 'delivery_unavailable'
    | 'unsupported'
    | 'unsubscribed';
  badgeVariant: 'success' | 'danger' | 'warning' | 'neutral';
  label: string;
}>(() => {
  if (serverPushStatus.value?.status === 'delivery_unavailable') {
    return {
      status: 'delivery_unavailable',
      badgeVariant: 'warning',
      label: t('workspace.notificationsPushUnavailable'),
    };
  }
  if (!serverPushStatus.value?.configured) {
    return {
      status: 'not_configured',
      badgeVariant: 'warning',
      label: t('workspace.notificationsPushNotConfigured'),
    };
  }
  if (
    typeof Notification === 'undefined' ||
    !('serviceWorker' in navigator) ||
    typeof PushManager === 'undefined'
  ) {
    return {
      status: 'unsupported',
      badgeVariant: 'neutral',
      label: t('workspace.notificationsPushUnsupported'),
    };
  }
  if (browserPermission.value === 'denied') {
    return {
      status: 'permission_denied',
      badgeVariant: 'danger',
      label: t('workspace.notificationsPushDenied'),
    };
  }
  if (
    browserPermission.value === 'granted' &&
    serverPushStatus.value.active &&
    pushSubscriptionId.value
  ) {
    return {
      status: 'active',
      badgeVariant: 'success',
      label: t('workspace.notificationsPushActive'),
    };
  }
  return {
    status: 'unsubscribed',
    badgeVariant: 'neutral',
    label: t('workspace.notificationsPushUnsubscribed'),
  };
});

function pushStorageKey(org: string, person: string): string {
  return `platform.webPush:${org}:${person}`;
}

async function enablePush(): Promise<void> {
  const publicKey = serverPushStatus.value?.vapidPublicKey;
  if (changingPush.value || !publicKey) return;
  const scope = scopeRevision;
  const org = props.organizationId;
  const storageKey = pushStorageKey(org, props.personId);
  changingPush.value = true;
  try {
    browserPermission.value = await Notification.requestPermission();
    if (browserPermission.value !== 'granted' || scope !== scopeRevision) return;
    const registration = await navigator.serviceWorker.register('/platform-web-push.js');
    const ready = registration.active ? registration : await navigator.serviceWorker.ready;
    const existing = await ready.pushManager.getSubscription();
    const applicationServerKey = Uint8Array.from(
      atob(publicKey.replace(/-/g, '+').replace(/_/g, '/')),
      (character) => character.charCodeAt(0),
    );
    const subscription =
      existing ??
      (await ready.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey }));
    if (scope !== scopeRevision) return;
    const { endpoint, keys } = subscription.toJSON();
    if (!endpoint || !keys?.p256dh || !keys.auth)
      throw new Error('Browser push subscription is incomplete');
    const result = await notificationsApi.registerPushSubscription(org, {
      endpoint,
      p256dh: keys.p256dh,
      authSecret: keys.auth,
    });
    localStorage.setItem(storageKey, result.id);
    if (scope === scopeRevision) {
      pushSubscriptionId.value = result.id;
      await refresh();
    }
  } catch (error) {
    if (scope === scopeRevision) toast.error(resolveErrorMessage(error));
  } finally {
    if (scope === scopeRevision) changingPush.value = false;
  }
}

async function disablePush(): Promise<void> {
  const id = pushSubscriptionId.value;
  if (changingPush.value || !id) return;
  const scope = scopeRevision;
  const org = props.organizationId;
  const storageKey = pushStorageKey(org, props.personId);
  changingPush.value = true;
  try {
    await notificationsApi.revokePushSubscription(org, id);
    if (scope !== scopeRevision) return;
    localStorage.removeItem(storageKey);
    pushSubscriptionId.value = null;
    await refresh();
  } catch (error) {
    if (scope === scopeRevision) toast.error(resolveErrorMessage(error));
  } finally {
    if (scope === scopeRevision) changingPush.value = false;
  }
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
    const label = categories.find(([category]) => category === key)?.[1];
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
  if (!props.organizationId || !props.personId) return;
  listController?.abort();
  const controller = new AbortController();
  listController = controller;
  const request = ++latestRequest;
  loading.value = true;
  loadError.value = '';
  try {
    const res = await notificationsApi.list(
      props.organizationId,
      {
        offset: offset.value,
        limit: pageSize,
        category: categoryFilter.value || undefined,
        unreadOnly: unreadOnly.value || undefined,
        includeArchived: includeArchived.value || undefined,
        subscriptionId: pushSubscriptionId.value || undefined,
        grouped: groupedView.value || undefined,
      },
      controller.signal,
      props.parentStudentId,
    );
    if (request !== latestRequest) return;
    items.value = res.items ?? [];
    unreadCount.value = res.unreadCount;
    notifications.acceptCount(
      props.organizationId,
      props.personId,
      props.parentStudentId,
      res.unreadCount,
    );
    serverPushStatus.value = res.pushStatus ?? null;
    hasMore.value = res.hasMore;
    selectedIds.value = selectedIds.value.filter((id) =>
      items.value.some((item) => item.id === id),
    );
  } catch (caught) {
    if (request === latestRequest) {
      if (
        props.parentStudentId &&
        caught instanceof ApiError &&
        [403, 404].includes(caught.status)
      ) {
        items.value = [];
        emit('accessDenied');
      }
      loadError.value = resolveErrorMessage(caught);
    }
  } finally {
    if (request === latestRequest) loading.value = false;
  }
}

async function markRead(item: NotificationItem): Promise<void> {
  const scope = scopeRevision;
  try {
    const res = await notificationsApi.markRead(
      props.organizationId,
      item.id,
      props.parentStudentId,
      scopeController.signal,
    );
    if (scope !== scopeRevision) return;
    item.readAt = new Date().toISOString();
    unreadCount.value = res.unreadCount;
    notifications.changed(
      props.organizationId,
      props.personId,
      props.parentStudentId,
      res.unreadCount,
    );
    if (unreadOnly.value) void refresh();
  } catch (caught) {
    if (scope === scopeRevision) mutationFailed(caught);
  }
}

async function markAllRead(): Promise<void> {
  const scope = scopeRevision;
  try {
    const res = await notificationsApi.markAllRead(
      props.organizationId,
      categoryFilter.value || undefined,
      props.parentStudentId,
    );
    if (scope !== scopeRevision) return;
    for (const it of items.value) {
      if (!it.readAt && !it.archivedAt) it.readAt = new Date().toISOString();
    }
    unreadCount.value = res.unreadCount;
    notifications.changed(
      props.organizationId,
      props.personId,
      props.parentStudentId,
      res.unreadCount,
    );
    if (unreadOnly.value) void refresh();
  } catch (caught) {
    if (scope === scopeRevision) mutationFailed(caught);
  }
}

async function handleBulkRead(read = true): Promise<void> {
  if (selectedIds.value.length === 0) return;
  const scope = scopeRevision;
  bulkBusy.value = true;
  try {
    const res = await notificationsApi.bulkRead(
      props.organizationId,
      { ids: selectedIds.value, category: categoryFilter.value || undefined, read },
      props.parentStudentId,
    );
    if (scope !== scopeRevision) return;
    const now = new Date().toISOString();
    for (const item of items.value) {
      if (res.ids.includes(item.id)) item.readAt = read ? now : null;
    }
    unreadCount.value = res.unreadCount;
    selectedIds.value = [];
    notifications.changed(
      props.organizationId,
      props.personId,
      props.parentStudentId,
      res.unreadCount,
    );
    if (read) toast.success(t('workspace.notificationsBulkReadDone'));
    if (unreadOnly.value) void refresh();
  } catch (caught) {
    if (scope === scopeRevision) mutationFailed(caught);
  } finally {
    if (scope === scopeRevision) bulkBusy.value = false;
  }
}

async function handleBulkArchive(readOnly = false, archived = true): Promise<void> {
  if (!readOnly && selectedIds.value.length === 0) return;
  const scope = scopeRevision;
  bulkBusy.value = true;
  try {
    const res = await notificationsApi.bulkArchive(
      props.organizationId,
      readOnly
        ? { readOnly: true, category: categoryFilter.value || undefined }
        : { ids: selectedIds.value, category: categoryFilter.value || undefined, archived },
      props.parentStudentId,
    );
    if (scope !== scopeRevision) return;
    unreadCount.value = res.unreadCount;
    for (const item of items.value) {
      if (res.ids.includes(item.id)) item.archivedAt = archived ? new Date().toISOString() : null;
    }
    if (!includeArchived.value) items.value = items.value.filter((item) => !item.archivedAt);
    selectedIds.value = [];
    notifications.changed(
      props.organizationId,
      props.personId,
      props.parentStudentId,
      res.unreadCount,
    );
    if (archived) toast.success(t('workspace.notificationsBulkArchivedDone'));
    if (groupedView.value) {
      void refresh();
    }
  } catch (caught) {
    if (scope === scopeRevision) mutationFailed(caught);
  } finally {
    if (scope === scopeRevision) bulkBusy.value = false;
  }
}

function itemTitle(item: NotificationItem): string {
  const labels: Record<string, string> = {
    core_account_security_changed: 'workspace.notificationCoreSecurity',
    storage_file_conflict: 'workspace.notificationStorageConflict',
    classroom_session_needs_attention: 'workspace.notificationClassroomAttention',
  };
  const label = labels[item.kind];
  if (label) return t(label);
  if (item.parentStudentId) {
    const key = 'education.parentNotice_' + item.kind;
    return educationT(key);
  }
  return item.kind === 'achievement_unlocked' ? educationT('education.achievements') : item.title;
}

function resourceTarget(item: NotificationItem): string | null {
  const roomsPath = props.student ? '/student/messages' : props.education ? '/messages' : '/chat';
  return notificationTarget(item, router, roomsPath);
}

async function openResource(item: NotificationItem): Promise<void> {
  const path = resourceTarget(item);
  if (item.resourceAvailable === false || !path) return;
  const scope = scopeRevision;
  if (!item.readAt && !item.archivedAt) await markRead(item);
  if (scope === scopeRevision) await router.push(path);
}

async function loadPreferences(): Promise<void> {
  const scope = scopeRevision;
  loadingPreferences.value = true;
  preferencesError.value = '';
  try {
    const [res, delivery] = await Promise.all([
      notificationsApi.getPreferences(props.organizationId),
      notificationsApi.deliverySettings(props.organizationId, scopeController.signal),
    ]);
    if (scope === scopeRevision) {
      preferences.value = res.items;
      deliveryDraft.value = delivery;
    }
  } catch (caught) {
    if (scope === scopeRevision) {
      preferencesError.value = resolveErrorMessage(caught);
      toast.error(preferencesError.value);
    }
  } finally {
    if (scope === scopeRevision) {
      loadingPreferences.value = false;
    }
  }
}

async function togglePrefs(): Promise<void> {
  showPreferences.value = !showPreferences.value;
  if (showPreferences.value && (preferences.value.length === 0 || preferencesError.value)) {
    await loadPreferences();
  }
}

async function savePref(
  pref: NotificationPreference,
  channel: Exclude<keyof NotificationPreference, 'category'>,
): Promise<void> {
  if (savingPreferences.value) return;
  const scope = scopeRevision;
  savingPreferences.value = true;
  try {
    const res = await notificationsApi.updatePreference(props.organizationId, {
      category: pref.category,
      [channel]: pref[channel],
    });
    if (scope === scopeRevision) preferences.value = res.items;
  } catch (caught) {
    if (scope === scopeRevision) {
      preferences.value = [];
      showPreferences.value = false;
      toast.error(resolveErrorMessage(caught));
    }
  } finally {
    if (scope === scopeRevision) savingPreferences.value = false;
  }
}

async function saveDelivery(): Promise<void> {
  if (!deliveryDraft.value || savingPreferences.value) return;
  const scope = scopeRevision;
  const org = props.organizationId;
  const draft = deliveryDraft.value;
  savingPreferences.value = true;
  try {
    const saved = await notificationsApi.saveDeliverySettings(org, {
      ...draft,
      quietStart: draft.quietStart || null,
      quietEnd: draft.quietEnd || null,
    });
    if (scope === scopeRevision) {
      deliveryDraft.value = saved;
      notifications.acceptDeliverySettings(org, saved);
    }
  } catch (error) {
    if (scope === scopeRevision) toast.error(resolveErrorMessage(error));
  } finally {
    if (scope === scopeRevision) savingPreferences.value = false;
  }
}

watch([categoryFilter, groupedView, unreadOnly, includeArchived], () => {
  if (offset.value) offset.value = 0;
  else void refresh();
});
watch(offset, () => {
  void refresh();
});

watch(
  () => [props.organizationId, props.personId, props.parentStudentId] as const,
  ([org, person]) => {
    scopeRevision += 1;
    latestRequest += 1;
    listController?.abort();
    scopeController.abort();
    scopeController = new AbortController();
    items.value = [];
    serverPushStatus.value = null;
    pushSubscriptionId.value =
      org && person && !props.parentStudentId
        ? localStorage.getItem(pushStorageKey(org, person))
        : null;
    changingPush.value = false;
    unreadCount.value = 0;
    selectedIds.value = [];
    bulkBusy.value = false;
    savingPreferences.value = false;
    showPreferences.value = false;
    preferences.value = [];
    deliveryDraft.value = null;
    loading.value = false;
    loadError.value = '';
    if (!org || !person) return;
    if (offset.value) offset.value = 0;
    else void refresh();
  },
  { immediate: true },
);

watch(
  () => notifications.revision,
  () => {
    if (notifications.matches(props.organizationId, props.personId, props.parentStudentId))
      void refresh();
  },
);

onBeforeUnmount(() => {
  scopeRevision += 1;
  latestRequest += 1;
  listController?.abort();
  scopeController.abort();
});
</script>

<template>
  <section
    class="unotif"
    data-testid="notifications-center"
  >
    <header class="unotif__header">
      <div class="unotif__heading">
        <h2 class="unotif__title">{{ chatT('notifTitle') }}</h2>
        <AppBadge variant="primary">{{ chatT('notifUnread') }}: {{ unreadCount }}</AppBadge>
      </div>
      <div class="unotif__actions">
        <AppButton
          icon="read-all"
          :label="chatT('notifMarkAllRead')"
          size="s"
          variant="secondary"
          data-testid="notif-mark-all-read"
          @click="markAllRead"
        />
        <AppButton
          icon="settings"
          :label="chatT('notifPrefs')"
          size="s"
          variant="ghost"
          @click="togglePrefs"
        />
      </div>
    </header>

    <!-- Honest Web Push Status Panel -->
    <div
      class="unotif__push-panel"
      data-testid="push-status-panel"
    >
      <div class="unotif__push-copy">
        <Bell
          :size="16"
          aria-hidden="true"
        />
        <span class="unotif__push-title">{{ $t('workspace.notificationsPushTitle') }}</span>
        <AppBadge :variant="effectivePushState.badgeVariant">
          {{ effectivePushState.label }}
        </AppBadge>
        <AppButton
          v-if="effectivePushState.status === 'unsubscribed'"
          size="s"
          variant="secondary"
          :loading="changingPush"
          @click="enablePush"
        >
          {{ $t('workspace.notificationsPushEnable') }}
        </AppButton>
        <AppButton
          v-if="pushSubscriptionId"
          size="s"
          variant="ghost"
          :loading="changingPush"
          @click="disablePush"
        >
          {{ $t('workspace.notificationsPushDisable') }}
        </AppButton>
      </div>
    </div>

    <!-- Category tabs -->
    <div
      class="unotif__tabs"
      role="tablist"
    >
      <button
        v-for="[cat, label] in categories"
        :key="cat || 'all'"
        type="button"
        role="tab"
        class="unotif__tab"
        :class="{ 'unotif__tab--active': categoryFilter === cat }"
        :aria-selected="categoryFilter === cat"
        @click="categoryFilter = cat"
      >
        {{ chatT(label) }}
      </button>
    </div>

    <!-- View & Bulk Toolbar -->
    <div class="unotif__toolbar">
      <div class="unotif__toggles">
        <label class="unotif__toggle">
          <input
            v-model="groupedView"
            type="checkbox"
            data-testid="notif-grouped-toggle"
          />
          <span>{{ $t('workspace.notificationsGroupToggle') }}</span>
        </label>
        <label class="unotif__toggle">
          <input
            v-model="unreadOnly"
            type="checkbox"
            data-testid="notif-unread-toggle"
          />
          <span>{{ $t('workspace.notificationsUnreadOnly') }}</span>
        </label>
        <label class="unotif__toggle">
          <input
            v-model="includeArchived"
            type="checkbox"
          />
          <span>{{ $t('workspace.notificationsIncludeArchived') }}</span>
        </label>
        <label
          v-if="items.length > 0"
          class="unotif__toggle"
        >
          <input
            type="checkbox"
            :checked="allSelected"
            data-testid="notif-select-all"
            @change="toggleSelectAll"
          />
          <span>{{ $t('workspace.notificationsSelectAll') }}</span>
        </label>
      </div>

      <div class="unotif__bulk-actions">
        <span
          v-if="selectedIds.length > 0"
          class="unotif__selected-count"
        >
          {{ $t('workspace.notificationsSelectedCount', { count: selectedIds.length }) }}
        </span>
        <AppButton
          v-if="selectedIds.length > 0"
          size="s"
          variant="secondary"
          :loading="bulkBusy"
          data-testid="notif-bulk-read"
          @click="handleBulkRead()"
        >
          <Check
            :size="14"
            aria-hidden="true"
          />
          {{ $t('workspace.notificationsBulkRead') }}
        </AppButton>
        <AppButton
          v-if="
            items.some((item) => selectedIds.includes(item.id) && item.readAt && !item.archivedAt)
          "
          size="s"
          variant="secondary"
          :disabled="bulkBusy"
          @click="handleBulkRead(false)"
        >
          {{ t('workspace.notificationsMarkUnread') }}
        </AppButton>
        <AppButton
          v-if="
            includeArchived &&
            items.some((item) => selectedIds.includes(item.id) && item.archivedAt)
          "
          size="s"
          variant="secondary"
          :disabled="bulkBusy"
          @click="handleBulkArchive(false, false)"
        >
          {{ t('workspace.notificationsRestore') }}
        </AppButton>
        <AppButton
          v-if="selectedIds.length > 0"
          size="s"
          variant="secondary"
          :loading="bulkBusy"
          data-testid="notif-bulk-archive"
          @click="handleBulkArchive(false)"
        >
          <Archive
            :size="14"
            aria-hidden="true"
          />
          {{ $t('workspace.notificationsBulkArchive') }}
        </AppButton>
        <AppButton
          size="s"
          variant="ghost"
          :loading="bulkBusy"
          data-testid="notif-archive-read"
          @click="handleBulkArchive(true)"
        >
          {{ $t('workspace.notificationsArchiveRead') }}
        </AppButton>
      </div>
    </div>

    <div
      v-if="showPreferences"
      class="unotif__prefs"
    >
      <p
        v-if="loadingPreferences"
        class="unotif__muted"
        role="status"
      >
        {{ $t('common.loading') }}
      </p>
      <div
        v-else-if="preferencesError && preferences.length === 0"
        class="unotif__pref-row"
        role="alert"
      >
        <span>{{ preferencesError }}</span>
        <AppButton
          variant="secondary"
          size="s"
          @click="void loadPreferences()"
        >
          {{ $t('common.retry') }}
        </AppButton>
      </div>
      <form
        v-if="deliveryDraft"
        class="unotif__pref-row"
        @submit.prevent="saveDelivery"
      >
        <label>
          <input
            v-model="deliveryDraft.displayToasts"
            type="checkbox"
          />
          {{ t('workspace.notificationsShowToasts') }}
        </label>
        <label>
          <input
            v-model="deliveryDraft.vibrate"
            type="checkbox"
          />
          {{ t('workspace.notificationsVibrate') }}
        </label>
        <AppInput
          id="notif-quiet-start"
          :model-value="deliveryDraft.quietStart ?? ''"
          type="time"
          :label="t('workspace.notificationsQuietStart')"
          size="s"
          @update:model-value="deliveryDraft.quietStart = String($event)"
        />
        <AppInput
          id="notif-quiet-end"
          :model-value="deliveryDraft.quietEnd ?? ''"
          type="time"
          :label="t('workspace.notificationsQuietEnd')"
          size="s"
          @update:model-value="deliveryDraft.quietEnd = String($event)"
        />
        <span>{{ deliveryDraft.timezone }}</span>
        <AppButton
          type="submit"
          size="s"
          :loading="savingPreferences"
        >
          {{ t('common.save') }}
        </AppButton>
      </form>
      <div
        v-for="pref in preferences"
        :key="pref.category"
        class="unotif__pref-row"
      >
        <strong>{{ pref.category }}</strong>
        <label>
          <input
            v-model="pref.inApp"
            type="checkbox"
            :disabled="savingPreferences"
            @change="savePref(pref, 'inApp')"
          />
          {{ chatT('prefInApp') }}
        </label>
        <label>
          <input
            v-model="pref.realtime"
            type="checkbox"
            :disabled="savingPreferences"
            @change="savePref(pref, 'realtime')"
          />
          {{ chatT('prefRealtime') }}
        </label>
        <label>
          <input
            v-model="pref.webPush"
            type="checkbox"
            :disabled="savingPreferences"
            @change="savePref(pref, 'webPush')"
          />
          {{ chatT('prefWebPush') }}
        </label>
        <label>
          <input
            v-model="pref.email"
            type="checkbox"
            :disabled="savingPreferences || pref.category === 'security'"
            @change="savePref(pref, 'email')"
          />
          {{ chatT('prefEmail') }}
        </label>
        <label>
          <input
            v-model="pref.sound"
            type="checkbox"
            :disabled="savingPreferences"
            @change="savePref(pref, 'sound')"
          />
          {{ chatT('prefSound') }}
        </label>
      </div>
    </div>

    <p
      v-if="loading && items.length === 0"
      role="status"
    >
      {{ t('common.loading') }}
    </p>
    <div
      v-if="loadError"
      role="alert"
    >
      <p>{{ loadError }}</p>
      <AppButton
        size="s"
        variant="secondary"
        @click="refresh"
      >
        {{ t('common.retry') }}
      </AppButton>
    </div>
    <p
      v-if="!loading && !loadError && items.length === 0"
      class="unotif__empty"
    >
      {{ parentStudentId ? educationT('education.noNotifications') : chatT('notifEmpty') }}
    </p>

    <div
      v-if="items.length"
      class="unotif__groups"
    >
      <section
        v-for="group in displayedGroups"
        :key="group.key"
        class="unotif__group"
      >
        <header
          v-if="groupedView"
          class="unotif__group-head"
        >
          <strong>{{ group.label ?? group.key }}</strong>
          <AppBadge variant="neutral">{{ group.count }}</AppBadge>
        </header>

        <ul class="unotif__list">
          <li
            v-for="item in group.items"
            :key="item.id"
            class="unotif__item"
            :class="{
              'unotif__item--unread': !item.readAt,
              'unotif__item--unavailable': item.resourceAvailable === false,
            }"
            data-testid="notif-item"
          >
            <div class="unotif__item-lead">
              <input
                type="checkbox"
                class="unotif__checkbox"
                :checked="isSelected(item.id)"
                :aria-label="itemTitle(item)"
                data-testid="notif-item-checkbox"
                @change="toggleSelect(item.id)"
              />
              <div class="unotif__item-body">
                <div class="unotif__item-title-row">
                  <strong>
                    {{ itemTitle(item) }}
                  </strong>
                  <AppBadge
                    v-if="item.resourceAvailable === false"
                    variant="warning"
                    data-testid="notif-unavailable-badge"
                  >
                    {{ $t('workspace.notificationsUnavailable') }}
                  </AppBadge>
                </div>
                <p v-if="item.body && !item.parentStudentId">
                  {{
                    item.kind === 'achievement_unlocked'
                      ? t('education.activityAwardNotice')
                      : item.body
                  }}
                </p>
                <small class="unotif__item-meta">
                  {{ item.category }} ·
                  {{ formatZonedTime(item.createdAt, locale, timezone ?? 'UTC') }}
                </small>
              </div>
            </div>

            <div class="unotif__item-actions">
              <AppButton
                icon="external-link"
                :label="$t('workspace.notificationsOpenTarget')"
                v-if="item.resourcePath || item.roomId"
                size="s"
                variant="secondary"
                :disabled="item.resourceAvailable === false || !resourceTarget(item)"
                data-testid="notif-open-target"
                @click="openResource(item)"
              />
              <AppButton
                icon="check"
                :label="educationT('education.markRead')"
                v-if="!item.readAt && !item.archivedAt"
                size="s"
                variant="ghost"
                :data-testid="'notif-mark-read'"
                @click="markRead(item)"
              />
            </div>
          </li>
        </ul>
      </section>
    </div>
    <div
      v-if="offset || hasMore"
      class="unotif__actions"
    >
      <AppButton
        icon="chevron-left"
        :label="t('common.previous')"
        v-if="offset"
        size="s"
        variant="secondary"
        :disabled="loading"
        @click="offset -= pageSize"
      />
      <AppButton
        icon="chevron-right"
        :label="t('common.next')"
        v-if="hasMore"
        size="s"
        variant="secondary"
        :disabled="loading"
        @click="offset += pageSize"
      />
    </div>
  </section>
</template>

<style scoped>
.unotif {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  padding: var(--space-16);
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
}

.unotif__header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
}

.unotif__heading {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.unotif__title {
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
}

.unotif__actions,
.unotif__tabs,
.unotif__bulk-actions,
.unotif__toggles {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}

.unotif__push-panel {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  border: 1px solid var(--border);
  background: var(--surface);
}

.unotif__push-copy {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}

.unotif__push-title {
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
}

.unotif__push-detail {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
}

.unotif__tab {
  border: 1px solid var(--border);
  background: var(--surface);
  color: var(--text-2);
  border-radius: var(--radius-control-s);
  padding: var(--space-6) var(--space-10);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
  cursor: pointer;
  transition: var(--theme-transition);
}

.unotif__tab--active {
  border-color: var(--accent);
  background: var(--selected-surface);
  color: var(--text-1);
}

.unotif__toolbar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
  padding: var(--space-8) var(--space-10);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
}

.unotif__toggle {
  display: inline-flex;
  align-items: center;
  gap: var(--space-6);
  cursor: pointer;
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.unotif__selected-count {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
}

.unotif__prefs {
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  padding: var(--space-10);
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  background: var(--surface);
}

.unotif__pref-row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-12);
  align-items: center;
}

.unotif__groups {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}

.unotif__group {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.unotif__group-head {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  padding-bottom: var(--space-4);
  border-bottom: 1px solid var(--border);
}

.unotif__list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.unotif__item {
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  padding: var(--space-10) var(--space-12);
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
  transition: var(--theme-transition);
}

.unotif__item--unread {
  border-color: var(--accent);
  background: var(--surface);
}

.unotif__item--unavailable {
  opacity: 0.8;
}

.unotif__item-lead {
  display: flex;
  align-items: flex-start;
  gap: var(--space-10);
  flex: 1 1 240px;
  min-width: 0;
}

.unotif__checkbox {
  margin-top: var(--space-4);
  flex: 0 0 auto;
}

.unotif__item-body {
  min-width: 0;
}

.unotif__item-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}

.unotif__item-body p {
  margin: var(--space-4) 0;
}

.unotif__item-meta {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
}

.unotif__item-actions {
  display: flex;
  align-items: center;
  gap: var(--space-6);
}

.unotif__empty {
  color: var(--text-2);
  padding: var(--space-16) 0;
}
</style>
