import { readonly, shallowRef } from 'vue';
import { validDate } from '@/shared/formatting/temporal';
import { resetSessionLocales } from '@/shared/i18n';
import { runSessionReset } from '@/shared/session/resetHooks';

export interface CoreAdminTokens {
  accessToken: string;
  refreshToken: string;
  accessExpiresAt: string;
  sessionExpiresAt: string;
  sessionId: string;
}

let tokens: CoreAdminTokens | null = null;
const epoch = shallowRef(0);
export const coreAdminSessionEpoch = readonly(epoch);
let unauthorizedHandler: (() => void) | null = null;
const SESSION_CHANNEL = 'platform.core.session';
const channel =
  typeof BroadcastChannel === 'undefined' ? null : new BroadcastChannel(SESSION_CHANNEL);

function clearLocalSession(): void {
  tokens = null;
  resetSessionLocales();
  runSessionReset();
  epoch.value += 1;
}

channel?.addEventListener('message', (event: MessageEvent<{ type?: string; sessionId?: string }>) => {
  if (
    event.data?.type !== 'session-cleared' ||
    tokens === null ||
    event.data.sessionId !== tokens.sessionId
  )
    return;
  clearLocalSession();
  unauthorizedHandler?.();
});

export const coreAdminSession = {
  accessToken(): string | null {
    return tokens?.accessToken ?? null;
  },
  accessTokenExpiresAt(): number | undefined {
    const expiry = tokens?.accessExpiresAt;
    if (
      !expiry ||
      !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/.test(expiry) ||
      !validDate(expiry.slice(0, 10))
    ) {
      return undefined;
    }
    const timestamp = Date.parse(expiry);
    return Number.isFinite(timestamp) ? timestamp : undefined;
  },
  refreshToken(): string | null {
    return tokens?.refreshToken ?? null;
  },
  sessionId(): string | undefined {
    return tokens?.sessionId;
  },
  epoch(): number {
    return epoch.value;
  },
  set(next: CoreAdminTokens): void {
    tokens = next;
    resetSessionLocales();
    epoch.value += 1;
  },
  rotate(next: CoreAdminTokens, expectedEpoch: number, expectedRefreshToken: string): boolean {
    if (
      epoch.value !== expectedEpoch ||
      tokens === null ||
      tokens.refreshToken !== expectedRefreshToken ||
      tokens.sessionId !== next.sessionId
    )
      return false;
    tokens = next;
    return true;
  },
  clear(): void {
    const sessionId = tokens?.sessionId;
    clearLocalSession();
    if (sessionId) channel?.postMessage({ type: 'session-cleared', sessionId });
  },
  setUnauthorizedHandler(handler: () => void): void {
    unauthorizedHandler = handler;
  },
  notifyUnauthorized(): void {
    coreAdminSession.clear();
    unauthorizedHandler?.();
  },
};
