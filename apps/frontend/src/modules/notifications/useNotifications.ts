import { defineStore } from 'pinia';
import { ref, shallowRef, watch } from 'vue';
import {
  notificationsApi,
  type NotificationDeliverySettings,
  type NotificationPreference,
} from '@/shared/api/notificationsApi';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useToast } from '@/shared/composables/useToast';
import { i18n } from '@/shared/i18n';
import { playNotificationSound } from './notificationSound';

interface InboxScope {
  organizationId: string;
  personId: string;
  studentId?: string;
}

export const useNotifications = defineStore('notifications', () => {
  const scope = shallowRef<InboxScope | null>(null);
  const unreadCount = ref(0);
  const revision = ref(0);
  const panelOpen = ref(false);
  const deliverySettings = shallowRef<NotificationDeliverySettings | null>(null);
  const soundPreferences = ref<Record<string, boolean>>({});
  let summaryRequest: AbortController | null = null;
  let stop: (() => void) | undefined;
  let tabs: BroadcastChannel | null = null;
  let settingsRequest: AbortController | null = null;
  let preferencesRequest: AbortController | null = null;

  function quietNow(settings: NotificationDeliverySettings): boolean {
    const { quietStart, quietEnd, timezone } = settings;
    if (!quietStart || !quietEnd) return false;
    const time = new Intl.DateTimeFormat('en-GB', {
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
      timeZone: timezone,
    }).format();
    return quietStart < quietEnd
      ? time >= quietStart && time < quietEnd
      : time >= quietStart || time < quietEnd;
  }

  async function loadDeliverySettings(): Promise<void> {
    const current = scope.value;
    if (!current) return;
    settingsRequest?.abort();
    const request = new AbortController();
    settingsRequest = request;
    try {
      const settings = await notificationsApi.deliverySettings(
        current.organizationId,
        request.signal,
      );
      if (!request.signal.aborted) deliverySettings.value = settings;
    } catch {
      // Foreground alerts stay suppressed until delivery settings are available.
    }
  }

  function acceptDeliverySettings(org: string, settings: NotificationDeliverySettings): void {
    if (scope.value?.organizationId !== org) return;
    settingsRequest?.abort();
    deliverySettings.value = settings;
  }

  watch(unreadCount, (count) => {
    const badges = navigator as Navigator & {
      setAppBadge?: (value?: number) => Promise<void>;
      clearAppBadge?: () => Promise<void>;
    };
    try {
      if (count > 0) void badges.setAppBadge?.(count)?.catch(() => undefined);
      else void badges.clearAppBadge?.()?.catch(() => undefined);
    } catch {
      // The Badging API is optional and may be unavailable in this browser.
    }
  });

  async function loadSoundPreferences(): Promise<void> {
    const current = scope.value;
    if (!current) return;
    preferencesRequest?.abort();
    const request = new AbortController();
    preferencesRequest = request;
    try {
      const response = await notificationsApi.getPreferences(current.organizationId);
      if (request.signal.aborted) return;
      const next: Record<string, boolean> = {};
      for (const item of response.items as NotificationPreference[])
        next[item.category] = item.sound;
      soundPreferences.value = next;
    } catch {
      soundPreferences.value = {};
    }
  }

  function matches(org: string, person: string, student?: string): boolean {
    return (
      scope.value?.organizationId === org &&
      scope.value.personId === person &&
      scope.value.studentId === student
    );
  }

  function acceptCount(
    org: string,
    person: string,
    student: string | undefined,
    count: number,
  ): void {
    if (matches(org, person, student)) {
      summaryRequest?.abort();
      unreadCount.value = count;
    }
  }

  async function refresh(): Promise<void> {
    const current = scope.value;
    if (!current) return;
    summaryRequest?.abort();
    const request = new AbortController();
    summaryRequest = request;
    try {
      const result = await notificationsApi.summary(
        current.organizationId,
        current.studentId,
        request.signal,
      );
      if (!request.signal.aborted) unreadCount.value = result.unreadCount;
    } catch {
      // Keep the last count for this scope during transient failures.
    }
  }

  function invalidate(): void {
    revision.value++;
    void refresh();
  }

  function changed(org: string, person: string, student: string | undefined, count: number): void {
    acceptCount(org, person, student, count);
    tabs?.postMessage({ org, person, student });
  }

  function setScope(next: InboxScope | null, sessionId: string | undefined): void {
    stop?.();
    stop = undefined;
    summaryRequest?.abort();
    settingsRequest?.abort();
    preferencesRequest?.abort();
    deliverySettings.value = null;
    soundPreferences.value = {};
    scope.value = next;
    unreadCount.value = 0;
    panelOpen.value = false;
    if (!next || !sessionId) return;

    const toast = useToast();
    const startedAt = Date.now();
    const { organizationId, personId, studentId } = next;
    const unsubscribe = realtimeClient.subscribe('user:' + personId, (event) => {
      if (
        event.organizationId !== organizationId ||
        (!event.eventType.startsWith('notification.') &&
          event.eventType !== 'notifications.updated')
      )
        return;
      if (event.eventType === 'notification.settings.updated') {
        invalidate();
        void loadDeliverySettings();
        void loadSoundPreferences();
        return;
      }
      if (Boolean(event.payload.family) !== Boolean(studentId)) return;
      invalidate();
      const settings = deliverySettings.value;
      const critical = event.payload.category === 'security' || event.payload.priority === 'urgent';
      if (
        settings?.displayToasts &&
        (!quietNow(settings) || critical) &&
        event.eventType === 'notification.created' &&
        Date.parse(event.createdAt) >= startedAt &&
        Date.now() - Date.parse(event.createdAt) < 30_000 &&
        document.hasFocus() &&
        event.payload.present !== false
      ) {
        const priority = event.payload.priority;
        toast.show(
          String(i18n.global.t('workspace.notificationsReceived')),
          priority === 'urgent' ? 'error' : priority === 'high' ? 'warning' : 'info',
        );
        if (settings.vibrate && navigator.userActivation?.hasBeenActive) navigator.vibrate?.(100);
        const category = typeof event.payload.category === 'string' ? event.payload.category : '';
        if (category !== '' && soundPreferences.value[category] === true) playNotificationSound();
      }
    });
    const unsubscribeStatus = realtimeClient.onStatusChange((status) => {
      if (status === 'connected') {
        invalidate();
        void loadDeliverySettings();
        void loadSoundPreferences();
      }
    });
    const recover = () => {
      if (
        !document.hidden &&
        navigator.onLine &&
        realtimeClient.getConnectionStatus() !== 'connected'
      )
        invalidate();
    };
    const timer = setInterval(recover, 30_000);
    window.addEventListener('online', recover);
    document.addEventListener('visibilitychange', recover);
    if (typeof BroadcastChannel !== 'undefined') {
      tabs = new BroadcastChannel('platform-notification-mutations:' + sessionId);
      tabs.onmessage = ({ data }) => {
        if (data?.org === organizationId && data.person === personId && data.student === studentId)
          invalidate();
      };
    }
    void refresh();
    void loadDeliverySettings();
    void loadSoundPreferences();
    stop = () => {
      unsubscribe();
      unsubscribeStatus();
      clearInterval(timer);
      window.removeEventListener('online', recover);
      document.removeEventListener('visibilitychange', recover);
      tabs?.close();
      tabs = null;
    };
  }

  return {
    scope,
    unreadCount,
    revision,
    panelOpen,
    setScope,
    matches,
    acceptCount,
    changed,
    acceptDeliverySettings,
  };
});
