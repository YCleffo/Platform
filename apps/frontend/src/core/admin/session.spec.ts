import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('@/shared/i18n', () => ({ resetSessionLocales: vi.fn() }));
vi.mock('@/shared/realtime/realtimeClient', () => ({ realtimeClient: { disconnect: vi.fn() } }));
vi.mock('@/shared/session/resetHooks', () => ({ runSessionReset: vi.fn() }));

afterEach(() => vi.unstubAllGlobals());

describe('Core session signals across tabs', () => {
  it('clears only the indicated session and does not broadcast any credential', async () => {
    let receive!: (event: MessageEvent) => void;
    const postMessage = vi.fn();
    vi.stubGlobal('BroadcastChannel', class {
      addEventListener(_type: string, listener: typeof receive): void {
        receive = listener;
      }

      postMessage = postMessage;
    });

    const { coreAdminSession } = await import('./session');
    const onUnauthorized = vi.fn();
    coreAdminSession.setUnauthorizedHandler(onUnauthorized);
    const tokens = {
      accessToken: 'access',
      refreshToken: 'refresh',
      accessExpiresAt: '2026-12-10T12:15:00Z',
      sessionExpiresAt: '2026-12-11T12:00:00Z',
      sessionId: 'current-session',
    };
    coreAdminSession.set(tokens);
    const epoch = coreAdminSession.epoch();
    receive(new MessageEvent('message', { data: { type: 'session-cleared', sessionId: 'old-session' } }));
    expect(coreAdminSession.sessionId()).toBe(tokens.sessionId);
    expect(coreAdminSession.epoch()).toBe(epoch);
    expect(onUnauthorized).not.toHaveBeenCalled();

    receive(new MessageEvent('message', {
      data: { type: 'session-cleared', sessionId: tokens.sessionId },
    }));
    expect(coreAdminSession.sessionId()).toBeUndefined();
    expect(onUnauthorized).toHaveBeenCalledOnce();
    expect(postMessage).not.toHaveBeenCalled();

    coreAdminSession.set(tokens);
    coreAdminSession.clear();
    expect(postMessage).toHaveBeenCalledExactlyOnceWith({
      type: 'session-cleared',
      sessionId: tokens.sessionId,
    });
  });
});
