import { defineStore } from 'pinia';
import { ref, shallowRef, watch } from 'vue';
import {
  notificationsApi,
  type NotificationDeliverySettings,
  type NotificationPreference,
} from '@/shared/api/notificationsApi';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import { useToast } from '@/shared/composables/useToast';
import { i18n } from '@/shared/i18n';
import { playNotificationSound } from './notificationSound';

interface InboxScope {
  organizationId: string;
  personId: string;
  studentId?: string;
}

interface NotificationSettings {
  delivery: NotificationDeliverySettings;
  preferences: NotificationPreference[];
}

function notificationSetting<T>(fetch: (org: string, signal: AbortSignal) => Promise<T>) {
  const value = shallowRef<T | null>(null);
  let pending: { controller: AbortController; result: Promise<T> } | null = null;

  function read(org: string): Promise<T> {
    if (value.value !== null) return Promise.resolve(value.value);
    if (pending) return pending.result;
    const controller = new AbortController();
    const result = fetch(org, controller.signal)
      .then((loaded) => {
        controller.signal.throwIfAborted();
        value.value = loaded;
        return loaded;
      })
      .finally(() => {
        if (pending?.controller === controller) pending = null;
      });
    pending = { controller, result };
    return result;
  }

  function set(next: T | null): void {
    pending?.controller.abort();
    pending = null;
    value.value = next;
  }

  return { value, read, set, fetch };
}

export const useNotifications = defineStore('notifications', () => {
  const scope = shallowRef<InboxScope | null>(null);
  const unreadCount = ref(0);
  const revision = ref(0);
  const panelAnchor = shallowRef<HTMLElement | null>(null);
  const deliverySettings = notificationSetting((org, signal) =>
    notificationsApi.deliverySettings(org, signal),
  );
  const preferences = notificationSetting(
    async (org, signal) => (await notificationsApi.getPreferences(org, signal)).items,
  );
  let summaryRequest: AbortController | null = null;
  let activeSessionId: string | undefined;
  let stop: (() => void) | undefined;
  let tabs: BroadcastChannel | null = null;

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

  function ownsSettings(org: string, person: string): boolean {
    return scope.value?.organizationId === org && scope.value.personId === person;
  }

  function ringCall(org: string, person: string): void {
    const delivery = deliverySettings.value.value;
    if (!ownsSettings(org, person) || !delivery || quietNow(delivery)) return;
    if (preferences.value.value?.some((item) => item.category === 'message' && item.sound)) {
      playNotificationSound();
    }
    if (delivery.vibrate && navigator.userActivation?.hasBeenActive) navigator.vibrate?.(150);
  }

  function readSettings(
    org: string,
    person: string,
    signal: AbortSignal,
  ): Promise<NotificationSettings> {
    const active = ownsSettings(org, person);
    return Promise.all([
      active ? deliverySettings.read(org) : deliverySettings.fetch(org, signal),
      active ? preferences.read(org) : preferences.fetch(org, signal),
    ]).then(([delivery, preferences]) => ({ delivery, preferences }));
  }

  function clearSettings(): void {
    deliverySettings.set(null);
    preferences.set(null);
  }

  function refreshSettings(invalidate = false): void {
    const current = scope.value;
    if (!current) return;
    if (invalidate) {
      // Keep in-flight reads shared with the editor. A settings change explicitly supersedes them.
      if (deliverySettings.value.value !== null) deliverySettings.set(null);
      if (preferences.value.value !== null) preferences.set(null);
    }
    void deliverySettings.read(current.organizationId).catch(() => undefined);
    void preferences.read(current.organizationId).catch(() => undefined);
  }

  function acceptSettings(org: string, person: string, patch: Partial<NotificationSettings>): void {
    if (!ownsSettings(org, person)) return;
    if (patch.delivery) deliverySettings.set(patch.delivery);
    if (patch.preferences) preferences.set(patch.preferences);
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
      summaryRequest = null;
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
    } finally {
      if (summaryRequest === request) summaryRequest = null;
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
    if (
      activeSessionId === sessionId &&
      (next ? matches(next.organizationId, next.personId, next.studentId) : scope.value === null)
    )
      return;
    stop?.();
    stop = undefined;
    summaryRequest?.abort();
    summaryRequest = null;
    clearSettings();
    activeSessionId = sessionId;
    scope.value = next;
    unreadCount.value = 0;
    panelAnchor.value = null;
    if (!next || !sessionId) return;

    const toast = useToast();
    const startedAt = Date.now();
    const { organizationId, personId, studentId } = next;
    const mediaToasts = new Map<string, { id: number; count: number }>();
    let mediaRefresh: ReturnType<typeof setTimeout> | undefined;
    const unsubscribe = subscribeUserEvents(
      { organizationId, personId },
      (event) => {
        if (
          !event.eventType.startsWith('notification.') &&
          event.eventType !== 'notifications.updated'
        )
          return;
        if (event.eventType === 'notification.settings.updated') {
          invalidate();
          clearSettings();
          refreshSettings();
          return;
        }
        if (Boolean(event.payload.family) !== Boolean(studentId)) return;
        const category = typeof event.payload.category === 'string' ? event.payload.category : '';
        const media =
          category === 'media' && !studentId && event.eventType === 'notification.created';
        if (media) {
          // A worker can finish many thumbnails together. Reconcile the unread count once per burst.
          mediaRefresh ??= setTimeout(() => {
            mediaRefresh = undefined;
            invalidate();
          }, 200);
        } else invalidate();
        const delivery = deliverySettings.value.value;
        const critical = category === 'security' || event.payload.priority === 'urgent';
        if (
          delivery?.displayToasts &&
          (!quietNow(delivery) || critical) &&
          event.eventType === 'notification.created' &&
          Date.parse(event.createdAt) >= startedAt &&
          Date.now() - Date.parse(event.createdAt) < 30_000 &&
          document.hasFocus() &&
          event.payload.present !== false
        ) {
          const priority = event.payload.priority;
          const failed = media && event.payload.kind === 'media_processing_failed';
          const kind =
            failed || priority === 'urgent' ? 'error' : priority === 'high' ? 'warning' : 'info';
          if (media) {
            const key = failed ? 'workspace.mediaProcessingFailures' : 'workspace.mediaUpdates';
            const group = key + ':' + kind;
            const previous = mediaToasts.get(group);
            const message = (count: number) => i18n.global.t(key, { count: i18n.global.n(count) });
            if (
              previous &&
              toast.update(previous.id, { message: message(previous.count + 1), kind })
            ) {
              previous.count++;
              return;
            }
            const first = failed ? i18n.global.t('workspace.notificationMediaFailed') : message(1);
            mediaToasts.set(group, { id: toast.show(first, kind), count: 1 });
          } else {
            toast.show(i18n.global.t('workspace.notificationsReceived'), kind);
          }
          if (delivery.vibrate && navigator.userActivation?.hasBeenActive) navigator.vibrate?.(100);
          if (
            preferences.value.value?.some(
              (preference) => preference.category === category && preference.sound,
            )
          )
            playNotificationSound();
        }
      },
      () => {
        invalidate();
        refreshSettings(true);
      },
    );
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
    refreshSettings();
    stop = () => {
      clearTimeout(mediaRefresh);
      for (const item of mediaToasts.values()) toast.dismiss(item.id);
      unsubscribe();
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
    panelAnchor,
    setScope,
    matches,
    acceptCount,
    changed,
    readSettings,
    acceptSettings,
    ringCall,
  };
});
