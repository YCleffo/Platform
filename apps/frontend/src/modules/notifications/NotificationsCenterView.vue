<script setup lang="ts">
import { computed, onBeforeUnmount, useId, watch } from 'vue';
import { useRouter, type RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import type { NotificationItem } from '@/shared/api/notificationsApi';
import { formatZonedTime } from '@/shared/formatting/calendar';
import { formatDateTime } from '@/shared/formatting/date';
import { educationCopy, useEducationI18n } from '@/modules/education/i18n';
import { chatT } from '@/modules/chat/chatI18n';
import { notificationTarget } from './notificationTarget';
import { notificationCategoryLabelKey } from './notificationCategories';
import { useNotificationInbox } from './useNotificationInbox';
import { usePushSubscription } from './usePushSubscription';
import { useNotificationPreferences } from './useNotificationPreferences';
import NotificationsHeader from './NotificationsHeader.vue';
import PushStatusPanel from './PushStatusPanel.vue';
import NotificationPreferencesPanel from './NotificationPreferencesPanel.vue';
import BillingRecipientPreferences from './BillingRecipientPreferences.vue';
import NotificationItemRow from './NotificationItemRow.vue';
import NotificationItemContent from './NotificationItemContent.vue';
import NotificationItemActions from './NotificationItemActions.vue';
import { NOTIFICATION_CATEGORIES } from './notificationCategories';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import type { DropdownOption } from '@/shared/ui/menus/types';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';

const props = withDefaults(
  defineProps<{
    organizationId: string;
    personId: string;
    education?: boolean;
    student?: boolean;
    timezone?: string;
    parentStudentId?: string;
    showHeader?: boolean;
    preview?: boolean;
    headingLevel?: 1 | 2;
    backTo?: RouteLocationRaw;
    backLabel?: string;
  }>(),
  { showHeader: true },
);
const emit = defineEmits<{ accessDenied: [] }>();

const router = useRouter();
const { t, locale } = useI18n();
const { t: educationT } = useEducationI18n();
const timezone = computed(() => props.timezone ?? 'UTC');
const searchId = useId();

const push = usePushSubscription({
  organizationId: () => props.organizationId,
  personId: () => props.personId,
  parentStudentId: () => props.parentStudentId,
});

const inbox = useNotificationInbox({
  preview: props.preview,
  searchKinds,
  organizationId: () => props.organizationId,
  personId: () => props.personId,
  parentStudentId: () => props.parentStudentId,
  getSubscriptionId: () => (props.preview ? null : push.subscriptionId.value),
  onPushStatus: (status) => {
    if (!props.preview) push.acceptServerStatus(status);
  },
  onAccessDenied: () => emit('accessDenied'),
});

const prefs = useNotificationPreferences({
  organizationId: () => props.organizationId,
  personId: () => props.personId,
});

const {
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
  hasSelectedRead,
  hasSelectedArchived,
  clearFilters,
  refresh,
  markRead,
  markAllRead,
  markingAllRead,
  handleBulkRead,
  handleBulkArchive,
} = inbox;
defineExpose({ unreadCount, markingAllRead, markAllRead });

const {
  subscriptionId: pushSubscriptionId,
  changing: changingPush,
  devices: pushDevices,
  effectiveState,
  enable: enableSubscription,
  disable: disableSubscription,
  revokeDevice,
} = push;

const {
  preferences,
  deliveryDraft,
  showPreferences,
  savingPreferences,
  loadingPreferences,
  preferencesError,
  loadPreferences,
  togglePrefs,
  savePref,
  updateDelivery,
  saveDelivery,
} = prefs;
const categoryTabs = computed(() =>
  NOTIFICATION_CATEGORIES.map(([value, label]) => ({ value, label: chatT(label) })),
);
const columns = computed<AppDataTableColumn<NotificationItem>[]>(() => [
  {
    key: 'title',
    label: t('workspace.notificationsTitleColumn'),
    value: itemTitle,
    mobile: 'primary',
  },
  { key: 'category', label: t('workspace.notificationsCategoryColumn'), width: '19%' },
  { key: 'createdAt', label: t('workspace.notificationsReceivedColumn'), width: '22%' },
]);
const emptyMessage = computed(() =>
  props.parentStudentId ? educationT('education.noNotifications') : chatT('notifEmpty'),
);

const kindLabels: Readonly<Record<string, string>> = {
  core_account_security_changed: 'workspace.notificationCoreSecurity',
  storage_file_conflict: 'workspace.notificationStorageConflict',
  classroom_session_needs_attention: 'workspace.notificationClassroomAttention',
  homework_published: 'workspace.notificationHomeworkPublished',
  homework_submitted: 'workspace.notificationHomeworkSubmitted',
  homework_reviewed: 'workspace.notificationHomeworkReviewed',
  homework_returned: 'workspace.notificationHomeworkReturned',
  homework_deadline_changed: 'workspace.notificationHomeworkDeadlineChanged',
  schedule_created: 'workspace.notificationScheduleCreated',
  schedule_changed: 'workspace.notificationScheduleChanged',
  activity_assigned: 'workspace.notificationActivityAssigned',
  activity_evaluated: 'workspace.notificationActivityEvaluated',
  activity_regraded: 'workspace.notificationActivityRegraded',
  media_processing_completed: 'workspace.notificationMediaCompleted',
  media_processing_failed: 'workspace.notificationMediaFailed',
  device_revoked: 'workspace.notificationDeviceRevoked',
  'auth.password.changed': 'workspace.notificationSecurityPasswordChanged',
  'auth.password.reset': 'workspace.notificationSecurityPasswordReset',
  'auth.totp.enabled': 'workspace.notificationSecurityTotpEnabled',
  'auth.totp.disabled': 'workspace.notificationSecurityTotpDisabled',
  'auth.passkey.registered': 'workspace.notificationSecurityPasskeyRegistered',
  'auth.passkey.revoked': 'workspace.notificationSecurityPasskeyRevoked',
  'auth.external_identity.linked': 'workspace.notificationSecurityExternalLinked',
  'auth.external_identity.unlinked': 'workspace.notificationSecurityExternalUnlinked',
  'auth.mfa.recovery_requested': 'workspace.notificationSecurityRecoveryRequested',
  'auth.mfa.recovery_completed': 'workspace.notificationSecurityRecoveryCompleted',
  'auth.recovery_codes.regenerated': 'workspace.notificationSecurityRecoveryCodes',
};
const parentLabelPrefix = 'parentNotice_';
const parentKindLabels = Object.keys(educationCopy)
  .filter((key) => key.startsWith(parentLabelPrefix))
  .map((key) => [key.slice(parentLabelPrefix.length), `education.${key}`] as const);

function searchKinds(query: string): string[] {
  const needle = query.toLocaleLowerCase(locale.value);
  const labels = props.parentStudentId
    ? parentKindLabels
    : [...Object.entries(kindLabels), ['achievement_unlocked', 'education.achievements'] as const];
  return labels
    .filter(([, key]) => t(key, { title: '' }).toLocaleLowerCase(locale.value).includes(needle))
    .map(([kind]) => kind);
}

function itemTitle(item: NotificationItem): string {
  const label = kindLabels[item.kind];
  if (label) return t(label, { title: item.title });
  if (item.parentStudentId) {
    const key = 'education.' + parentLabelPrefix + item.kind;
    return educationT(key);
  }
  if (item.kind === 'achievement_unlocked') return educationT('education.achievements');
  if (item.kind.startsWith('auth.')) return t('workspace.notificationSecurityGeneric');
  return item.title;
}

function categoryLabel(item: NotificationItem): string {
  return chatT(notificationCategoryLabelKey(item.category));
}

function rowGroup(item: NotificationItem) {
  return { key: item.groupKey || item.category, label: categoryLabel(item) };
}

function fileNameFor(item: NotificationItem): string | undefined {
  return item.resourceAvailable && !item.parentStudentId && item.category === 'media'
    ? item.fileName
    : undefined;
}

function selectionLabel(item: NotificationItem): string {
  const fileName = fileNameFor(item);
  return fileName ? `${itemTitle(item)} · ${fileName}` : itemTitle(item);
}

function selectRows(keys: (string | number)[]): void {
  selectedIds.value = keys.filter((key): key is string => typeof key === 'string');
}

function resourceTarget(item: NotificationItem): string | null {
  const roomsPath = props.parentStudentId
    ? '/parent/messages'
    : props.student
      ? '/student/messages'
      : props.education
        ? '/messages'
        : '/chat';
  return notificationTarget(item, router, roomsPath);
}
function targetAvailable(item: NotificationItem): boolean {
  return Boolean(resourceTarget(item));
}

async function openResource(item: NotificationItem): Promise<void> {
  const path = resourceTarget(item);
  if (item.resourceAvailable === false || !path) return;
  const scope = inbox.scopeToken();
  if (!item.readAt && !item.archivedAt) await markRead(item);
  if (inbox.isScopeCurrent(scope)) await router.push(path);
}

async function enablePush(): Promise<void> {
  const result = await enableSubscription();
  if (result !== 'stale') await refresh();
}

async function disablePush(): Promise<void> {
  const result = await disableSubscription();
  if (result !== 'stale') await refresh();
}

async function revokePushDevice(id: string): Promise<void> {
  const result = await revokeDevice(id);
  if (result !== 'stale') await refresh();
}

const bulkOptions = computed<DropdownOption[]>(() => [
  { value: 'read', label: t('workspace.notificationsBulkRead') },
  ...(hasSelectedRead.value
    ? [{ value: 'unread', label: t('workspace.notificationsMarkUnread') }]
    : []),
  ...(includeArchived.value && hasSelectedArchived.value
    ? [{ value: 'restore', label: t('workspace.notificationsRestore') }]
    : []),
  { value: 'archive', label: t('workspace.notificationsBulkArchive') },
]);

function runBulkAction(action: string): void {
  switch (action) {
    case 'read':
    case 'unread':
      void handleBulkRead(action === 'read');
      break;
    case 'archive':
    case 'restore':
      void handleBulkArchive(false, action === 'archive');
      break;
  }
}

watch(
  [
    () => props.organizationId,
    () => props.personId,
    () => props.parentStudentId,
    coreAdminSessionEpoch,
  ],
  () => {
    if (!props.preview) push.reset();
    inbox.reset();
    prefs.reset();
  },
  { immediate: true },
);

watch(locale, () => {
  if (search.value) void refresh();
});

onBeforeUnmount(() => {
  push.dispose();
  inbox.dispose();
  prefs.dispose();
});
</script>

<template>
  <AppPage
    width="full"
    compact
    :compact-states="preview"
    :contained-body="!preview"
    data-testid="notifications-center"
    :loading="preview && loading && items.length === 0"
    loading-variant="list"
    :error="preview ? loadError || null : null"
    :empty="preview && !items.length ? emptyMessage : null"
    @retry="refresh"
  >
    <template
      v-if="showHeader && !preview"
      #header
    >
      <NotificationsHeader
        :unread-count="unreadCount"
        :marking-all-read="markingAllRead"
        :heading-level="headingLevel"
        :back-to="backTo"
        :back-label="backLabel"
        @mark-all-read="markAllRead"
        @toggle-preferences="togglePrefs"
      />
    </template>

    <template
      v-if="!preview"
      #navigation
    >
      <slot name="context" />
      <AppTabs
        v-model="categoryFilter"
        :items="categoryTabs"
        :label="t('common.notifications')"
        size="s"
        scrollable
      />
    </template>

    <template
      v-if="!preview && showPreferences"
      #toolbar
    >
      <NotificationPreferencesPanel
        :preferences="preferences"
        :delivery-draft="deliveryDraft"
        :loading="loadingPreferences"
        :saving="savingPreferences"
        :error-message="preferencesError"
        @retry="loadPreferences"
        @save-delivery="saveDelivery"
        @update-delivery="updateDelivery"
        @update-preference="savePref"
      />
      <BillingRecipientPreferences
        v-if="organizationId && !parentStudentId"
        :key="`${coreAdminSessionEpoch}:${organizationId}:${personId}`"
        :organization-id="organizationId"
        @revoked="inbox.reset"
      />
    </template>

    <ul v-if="preview">
      <NotificationItemRow
        v-for="item in items"
        :key="item.id"
        :item="item"
        :title="itemTitle(item)"
        :time="formatZonedTime(item.createdAt, locale, timezone)"
        :file-name="fileNameFor(item)"
        :target-available="targetAvailable(item)"
        @open="openResource(item)"
        @mark-read="markRead(item)"
      />
    </ul>

    <AppDataTable
      v-else
      :label="t('workspace.notificationsHistory')"
      :columns="columns"
      :rows="items"
      row-key="id"
      :row-group="groupedView ? rowGroup : undefined"
      :row-attrs="() => ({ 'data-testid': 'notif-item' })"
      :row-selection-label="selectionLabel"
      :selected="selectedIds"
      :loading="loading && items.length === 0"
      :error="loadError || null"
      :empty="emptyMessage"
      :search-active="Boolean(search || categoryFilter || unreadOnly || includeArchived)"
      :search-empty="t('workbench.noMatches')"
      :pagination="{ offset, limit: pageSize, total, hasMore, loading, selectPageSize: true }"
      :refreshable="{ loading }"
      :advanced-active="groupedView || unreadOnly || includeArchived"
      :selectable="selecting"
      :toolbar-selection="{
        active: selecting,
        count: selectedIds.length,
        options: bulkOptions,
        disabled: bulkBusy || (!selecting && (loading || Boolean(loadError) || !items.length)),
      }"
      mobile-layout="accordion"
      animated-selection
      animate-page-changes
      keep-toolbar-on-empty
      route-panel
      @retry="refresh"
      @clear-search="clearFilters"
      @update:offset="offset = $event"
      @update:page-size="setPageSize"
      @update:selection="setSelectionMode"
      @exit-selection="setSelectionMode(false)"
      @update:selected="selectRows"
      @bulk-action="runBulkAction"
    >
      <template #search>
        <AppSearchField
          :id="searchId"
          v-model="query"
          :label="t('workspace.notificationsSearch')"
          :placeholder="t('workspace.notificationsSearch')"
          :maxlength="160"
          header-search="local"
          @submit="applySearch"
          @clear="applySearch"
        />
      </template>
      <template #advanced>
        <div class="notification-history-filters">
          <AppCheckbox
            id="notif-grouped-toggle"
            v-model="groupedView"
            :label="t('workspace.notificationsGroupToggle')"
            data-testid="notif-grouped-toggle"
          />
          <AppCheckbox
            id="notif-unread-toggle"
            v-model="unreadOnly"
            :label="t('workspace.notificationsUnreadOnly')"
            data-testid="notif-unread-toggle"
          />
          <AppCheckbox
            id="notif-include-archived"
            v-model="includeArchived"
            :label="t('workspace.notificationsIncludeArchived')"
            data-testid="notif-include-archived"
          />
        </div>
      </template>
      <template #toolbar-actions="{ compact }">
        <AppButton
          icon="archive"
          :label="t('workspace.notificationsArchiveRead')"
          :show-label="compact"
          variant="secondary"
          :loading="bulkBusy"
          data-testid="notif-archive-read"
          @click="handleBulkArchive(true)"
        />
      </template>
      <template #cell-title="{ row }">
        <NotificationItemContent
          :item="row"
          :title="itemTitle(row)"
          :file-name="fileNameFor(row)"
        />
      </template>
      <template #cell-category="{ row }">{{ categoryLabel(row) }}</template>
      <template #cell-createdAt="{ row }">
        <time :datetime="row.createdAt">{{ formatDateTime(row.createdAt, locale, timezone) }}</time>
      </template>
      <template #actions="{ row }">
        <NotificationItemActions
          :item="row"
          :file-name="fileNameFor(row)"
          :target-available="targetAvailable(row)"
          @open="openResource(row)"
          @mark-read="markRead(row)"
        />
      </template>
    </AppDataTable>

    <template
      v-if="!preview"
      #footer
    >
      <PushStatusPanel
        :state="effectiveState"
        :changing="changingPush"
        :has-subscription="Boolean(pushSubscriptionId)"
        :devices="pushDevices"
        :current-id="pushSubscriptionId"
        @enable="enablePush"
        @disable="disablePush"
        @revoke="revokePushDevice"
      />
    </template>
  </AppPage>
</template>

<style scoped>
.notification-history-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}
</style>
