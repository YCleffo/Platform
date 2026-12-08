<script setup lang="ts">
import { computed, onBeforeUnmount, watch } from 'vue';
import { useRouter, type RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import type { NotificationItem } from '@/shared/api/notificationsApi';
import { formatZonedTime } from '@/shared/formatting/calendar';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { useEducationI18n } from '@/modules/education/i18n';
import { chatT } from '@/modules/chat/chatI18n';
import { notificationTarget } from './notificationTarget';
import { notificationCategoryLabelKey } from './notificationCategories';
import { useNotificationInbox } from './useNotificationInbox';
import { usePushSubscription } from './usePushSubscription';
import { useNotificationPreferences } from './useNotificationPreferences';
import NotificationsHeader from './NotificationsHeader.vue';
import PushStatusPanel from './PushStatusPanel.vue';
import NotificationToolbar from './NotificationToolbar.vue';
import NotificationPreferencesPanel from './NotificationPreferencesPanel.vue';
import NotificationGroupList from './NotificationGroupList.vue';
import { NOTIFICATION_CATEGORIES } from './notificationCategories';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';

const props = withDefaults(
  defineProps<{
    organizationId: string;
    personId: string;
    education?: boolean;
    student?: boolean;
    timezone?: string;
    parentStudentId?: string;
    showHeader?: boolean;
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

const push = usePushSubscription({
  organizationId: () => props.organizationId,
  personId: () => props.personId,
  parentStudentId: () => props.parentStudentId,
});

const inbox = useNotificationInbox({
  organizationId: () => props.organizationId,
  personId: () => props.personId,
  parentStudentId: () => props.parentStudentId,
  getSubscriptionId: () => push.subscriptionId.value,
  onPushStatus: push.acceptServerStatus,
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
  toggleSelect,
  toggleSelectAll,
  refresh,
  markRead,
  markAllRead,
  handleBulkRead,
  handleBulkArchive,
} = inbox;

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

function itemTitle(item: NotificationItem): string {
  const labels: Record<string, string> = {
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
  const label = labels[item.kind];
  if (label) return t(label, { title: item.title });
  if (item.parentStudentId) {
    const key = 'education.parentNotice_' + item.kind;
    return educationT(key);
  }
  if (item.kind === 'achievement_unlocked') return educationT('education.achievements');
  if (item.kind.startsWith('auth.')) return t('workspace.notificationSecurityGeneric');
  return item.title;
}

function itemMeta(item: NotificationItem): string {
  return `${chatT(notificationCategoryLabelKey(item.category))} · ${formatZonedTime(item.createdAt, locale.value, timezone.value)}`;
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

function bulkRead(): void {
  void handleBulkRead();
}

function markUnread(): void {
  void handleBulkRead(false);
}

function restoreArchived(): void {
  void handleBulkArchive(false, false);
}

function bulkArchive(): void {
  void handleBulkArchive(false);
}

function archiveRead(): void {
  void handleBulkArchive(true);
}

function previousPage(): void {
  offset.value -= pageSize;
}

function nextPage(): void {
  offset.value += pageSize;
}

watch(
  [
    () => props.organizationId,
    () => props.personId,
    () => props.parentStudentId,
    coreAdminSessionEpoch,
  ],
  () => {
    push.reset();
    inbox.reset();
    prefs.reset();
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  push.dispose();
  inbox.dispose();
  prefs.dispose();
});
</script>

<template>
  <section
    class="unotif"
    data-testid="notifications-center"
  >
    <NotificationsHeader
      v-if="showHeader"
      :unread-count="unreadCount"
      :heading-level="headingLevel"
      :back-to="backTo"
      :back-label="backLabel"
      @mark-all-read="markAllRead"
      @toggle-preferences="togglePrefs"
    />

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

    <AppTabs
      v-model="categoryFilter"
      :items="categoryTabs"
      :label="t('common.notifications')"
      size="s"
    />

    <NotificationToolbar
      v-model:grouped-view="groupedView"
      v-model:unread-only="unreadOnly"
      v-model:include-archived="includeArchived"
      :items-count="items.length"
      :all-selected="allSelected"
      :selected-count="selectedIds.length"
      :has-selected-read="hasSelectedRead"
      :has-selected-archived="hasSelectedArchived"
      :bulk-busy="bulkBusy"
      @toggle-select-all="toggleSelectAll"
      @bulk-read="bulkRead"
      @mark-unread="markUnread"
      @restore="restoreArchived"
      @bulk-archive="bulkArchive"
      @archive-read="archiveRead"
    />

    <NotificationPreferencesPanel
      v-if="showPreferences"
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

    <AppSkeleton
      v-if="loading && items.length === 0"
      variant="list"
      :rows="4"
    />
    <AppErrorState
      v-if="loadError"
      :message="loadError"
    >
      <AppButton
        leading-icon="restart"
        size="s"
        variant="secondary"
        @click="refresh"
      >
        {{ t('common.retry') }}
      </AppButton>
    </AppErrorState>
    <AppEmptyState
      v-if="!loading && !loadError && items.length === 0"
      :title="parentStudentId ? educationT('education.noNotifications') : chatT('notifEmpty')"
    />

    <NotificationGroupList
      :groups="displayedGroups"
      :grouped-view="groupedView"
      :selected-ids="selectedIds"
      :title-for="itemTitle"
      :meta-for="itemMeta"
      :target-available-for="targetAvailable"
      @select="toggleSelect"
      @open="openResource"
      @mark-read="markRead"
    />

    <AppPagination
      :offset="offset"
      :limit="pageSize"
      :has-more="hasMore"
      :loading="loading"
      :label="t('common.notifications')"
      @prev="previousPage"
      @next="nextPage"
      @update:offset="offset = $event"
    />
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
</style>
