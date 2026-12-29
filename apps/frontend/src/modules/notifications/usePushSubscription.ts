import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { pushBrowser } from './notificationI18n';
import {
  notificationsApi,
  type PushStatusInfo,
  type PushSubscriptionInfo,
} from '@/shared/api/notificationsApi';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';

interface PushOptions {
  organizationId: () => string;
  personId: () => string;
  parentStudentId: () => string | undefined;
}

export type PushChangeResult = 'success' | 'failed' | 'stale';

export type PushEffectiveState =
  | 'checking'
  | 'active'
  | 'permission_denied'
  | 'install_required'
  | 'not_configured'
  | 'delivery_unavailable'
  | 'unsupported'
  | 'unsubscribed';

function isIosDevice(): boolean {
  if (typeof navigator === 'undefined') return false;
  return (
    /iPad|iPhone|iPod/.test(navigator.userAgent) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
  );
}

function isStandaloneApp(): boolean {
  if (typeof window === 'undefined') return false;
  return (
    window.matchMedia?.('(display-mode: standalone)').matches === true ||
    (navigator as Navigator & { standalone?: boolean }).standalone === true
  );
}

function pushStorageKey(org: string, person: string): string {
  return `platform.webPush:${org}:${person}`;
}

function currentPermission(): NotificationPermission {
  return typeof Notification === 'undefined' ? 'default' : Notification.permission;
}

function base64Url(bytes: ArrayBuffer): string {
  return btoa(String.fromCharCode(...new Uint8Array(bytes)))
    .replace(/\+/g, '-')
    .replace(/\//g, '_')
    .replace(/=+$/, '');
}

export function usePushSubscription(options: PushOptions) {
  const { t } = useI18n();
  const toast = useToast();

  const serverStatus = ref<PushStatusInfo | null>(null);
  const browserPermission = ref<NotificationPermission>(currentPermission());
  const subscriptionId = ref<string | null>(null);
  const devices = ref<PushSubscriptionInfo[]>([]);
  const changing = ref(false);
  let scopeRevision = 0;
  let lastDevicesAt = 0;

  const effectiveState = computed<{
    status: PushEffectiveState;
    badgeVariant: 'success' | 'danger' | 'warning' | 'neutral';
    label: string;
  }>(() => {
    if (!serverStatus.value) {
      return {
        status: 'checking',
        badgeVariant: 'neutral',
        label: t('workspace.notificationsPushChecking'),
      };
    }
    if (serverStatus.value.status === 'delivery_unavailable') {
      return {
        status: 'delivery_unavailable',
        badgeVariant: 'warning',
        label: t('workspace.notificationsPushUnavailable'),
      };
    }
    if (!serverStatus.value.configured) {
      return {
        status: 'not_configured',
        badgeVariant: 'warning',
        label: t('workspace.notificationsPushNotConfigured'),
      };
    }
    if (isIosDevice() && !isStandaloneApp()) {
      return {
        status: 'install_required',
        badgeVariant: 'neutral',
        label: t('workspace.notificationsPushInstallRequired'),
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
      serverStatus.value.active &&
      subscriptionId.value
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

  function refreshPermission(): void {
    browserPermission.value = currentPermission();
  }

  async function loadDevices(): Promise<void> {
    const org = options.organizationId();
    if (!org) return;
    try {
      const response = await notificationsApi.listPushSubscriptions(org);
      devices.value = response.items;
      lastDevicesAt = Date.now();
    } catch {
      devices.value = [];
    }
  }

  function acceptServerStatus(status: PushStatusInfo | null | undefined): void {
    serverStatus.value = status ?? null;
    refreshPermission();
    if (status?.active && Date.now() - lastDevicesAt > 15_000) void loadDevices();
  }

  async function enable(): Promise<PushChangeResult> {
    const publicKey = serverStatus.value?.vapidPublicKey;
    if (changing.value || !publicKey) return 'stale';
    if (!serverStatus.value?.configured) {
      toast.error(t('workspace.notificationsPushNotConfigured'));
      return 'failed';
    }
    if (
      typeof Notification === 'undefined' ||
      !('serviceWorker' in navigator) ||
      typeof PushManager === 'undefined'
    ) {
      toast.error(t('workspace.notificationsPushUnsupported'));
      return 'failed';
    }
    if (Notification.permission === 'denied') {
      refreshPermission();
      toast.error(t('workspace.notificationsPushDeniedHint'));
      return 'failed';
    }

    const scope = scopeRevision;
    const org = options.organizationId();
    const person = options.personId();
    const storageKey = pushStorageKey(org, person);
    changing.value = true;
    try {
      browserPermission.value = await Notification.requestPermission();
      if (browserPermission.value !== 'granted' || scope !== scopeRevision) return 'failed';
      const registration = await navigator.serviceWorker.register('/platform-web-push.js', {
        scope: '/',
      });
      const ready = registration.active ? registration : await navigator.serviceWorker.ready;
      let existing = await ready.pushManager.getSubscription();
      if (existing?.options.applicationServerKey) {
        const existingKey = base64Url(existing.options.applicationServerKey);
        if (existingKey !== publicKey) {
          // A rotated VAPID key requires a fresh subscription.
          await existing.unsubscribe();
          existing = null;
        }
      }
      const applicationServerKey = Uint8Array.from(
        atob(publicKey.replace(/-/g, '+').replace(/_/g, '/')),
        (character) => character.charCodeAt(0),
      );
      const subscription =
        existing ??
        (await ready.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey }));
      if (scope !== scopeRevision) return 'stale';
      const { endpoint, keys } = subscription.toJSON();
      if (!endpoint || !keys?.p256dh || !keys.auth) {
        throw new Error('Browser push subscription is incomplete');
      }
      const label = navigator.userAgent.includes('Mobile')
        ? pushBrowser.mobile
        : pushBrowser.desktop;
      const result = await notificationsApi.registerPushSubscription(org, {
        endpoint,
        p256dh: keys.p256dh,
        authSecret: keys.auth,
        deviceLabel: label,
      });
      localStorage.setItem(storageKey, result.id);
      localStorage.setItem('platform.webPushIntent', '1');
      if (scope !== scopeRevision) return 'stale';
      subscriptionId.value = result.id;
      serverStatus.value = {
        ...(serverStatus.value ?? { configured: true, status: 'active' }),
        active: true,
        status: 'active',
        subscriptionCount: Math.max(1, serverStatus.value?.subscriptionCount ?? 0),
      };
      await loadDevices();
      return 'success';
    } catch (error) {
      if (scope !== scopeRevision) return 'stale';
      toast.error(resolveErrorMessage(error));
      return 'failed';
    } finally {
      if (scope === scopeRevision) changing.value = false;
    }
  }

  async function disable(): Promise<PushChangeResult> {
    const id = subscriptionId.value;
    if (changing.value || !id) return 'stale';
    const scope = scopeRevision;
    const org = options.organizationId();
    const person = options.personId();
    const storageKey = pushStorageKey(org, person);
    changing.value = true;
    try {
      await notificationsApi.revokePushSubscription(org, id);
      localStorage.removeItem(storageKey);
      localStorage.removeItem('platform.webPushIntent');
      if (scope !== scopeRevision) return 'stale';
      subscriptionId.value = null;
      serverStatus.value = serverStatus.value
        ? {
            ...serverStatus.value,
            active: false,
            status: 'unsubscribed',
            subscriptionCount: Math.max(0, (serverStatus.value.subscriptionCount ?? 1) - 1),
          }
        : null;
      await loadDevices();
      return 'success';
    } catch (error) {
      if (scope !== scopeRevision) return 'stale';
      toast.error(resolveErrorMessage(error));
      return 'failed';
    } finally {
      if (scope === scopeRevision) changing.value = false;
    }
  }

  async function revokeDevice(id: string): Promise<PushChangeResult> {
    const org = options.organizationId();
    if (!org || changing.value) return 'stale';
    changing.value = true;
    try {
      await notificationsApi.revokePushSubscription(org, id);
      if (id === subscriptionId.value) {
        subscriptionId.value = null;
        localStorage.removeItem(pushStorageKey(org, options.personId()));
      }
      await loadDevices();
      return 'success';
    } catch (error) {
      toast.error(resolveErrorMessage(error));
      return 'failed';
    } finally {
      changing.value = false;
    }
  }

  function reset(): void {
    scopeRevision += 1;
    changing.value = false;
    lastDevicesAt = 0;
    serverStatus.value = null;
    devices.value = [];
    refreshPermission();
    const org = options.organizationId();
    const person = options.personId();
    let stored: string | null = null;
    if (org && person && !options.parentStudentId()) {
      try {
        stored = localStorage.getItem(pushStorageKey(org, person));
      } catch {
        stored = null;
      }
    }
    subscriptionId.value = stored;
  }

  function handleVisibility(): void {
    if (document.visibilityState === 'visible') refreshPermission();
  }

  onMounted(() => document.addEventListener('visibilitychange', handleVisibility));
  onBeforeUnmount(() => document.removeEventListener('visibilitychange', handleVisibility));

  function dispose(): void {
    scopeRevision += 1;
  }

  return {
    serverStatus,
    browserPermission,
    subscriptionId,
    devices,
    changing,
    effectiveState,
    acceptServerStatus,
    enable,
    disable,
    revokeDevice,
    loadDevices,
    refreshPermission,
    reset,
    dispose,
  };
}
