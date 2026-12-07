import { notificationsApi } from '@/shared/api/notificationsApi';

const KEY_PREFIX = 'platform.webPush:';

interface StoredRegistration {
  key: string;
  organizationId: string;
  subscriptionId: string;
}

function storedRegistrations(): StoredRegistration[] {
  const entries: StoredRegistration[] = [];
  try {
    for (let index = 0; index < localStorage.length; index += 1) {
      const key = localStorage.key(index);
      if (!key?.startsWith(KEY_PREFIX)) continue;
      const parts = key.split(':');
      if (parts.length !== 3) continue;
      const organizationId = parts[1] ?? '';
      const subscriptionId = localStorage.getItem(key) ?? '';
      if (organizationId && subscriptionId) {
        entries.push({ key, organizationId, subscriptionId });
      }
    }
  } catch {
    return [];
  }
  return entries;
}

async function unsubscribeBrowser(): Promise<void> {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return;
  try {
    const registration = await navigator.serviceWorker.getRegistration();
    const subscription = await registration?.pushManager.getSubscription();
    await subscription?.unsubscribe();
  } catch {
    // Revocation on the server is authoritative when the browser is unreachable.
  }
}

/**
 * Revokes Push registrations owned by the current browser session.
 *
 * Must run before the authentication session is cleared so the revoke request
 * is authorized. Browser permission and the Service Worker stay intact so the
 * same user can re-enable Push without a new permission prompt.
 */
export async function revokePushRegistrationsForLogout(): Promise<void> {
  const entries = storedRegistrations();
  if (entries.length === 0) {
    try {
      localStorage.removeItem('platform.webPushIntent');
    } catch {
      // localStorage can be unavailable in restricted browser modes.
    }
    return;
  }
  let failed = false;
  await Promise.allSettled(
    entries.map(async ({ key, organizationId, subscriptionId }) => {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 2500);
      try {
        await notificationsApi.revokePushSubscription(
          organizationId,
          subscriptionId,
          controller.signal,
        );
      } catch {
        failed = true;
      } finally {
        clearTimeout(timer);
        try {
          localStorage.removeItem(key);
        } catch {
          // Ignore storage cleanup failures.
        }
      }
    }),
  );
  if (failed) {
    // The endpoint would otherwise keep receiving generic push for the signed-out account.
    await unsubscribeBrowser();
  }
  try {
    localStorage.removeItem('platform.webPushIntent');
  } catch {
    // Ignore storage cleanup failures.
  }
}
