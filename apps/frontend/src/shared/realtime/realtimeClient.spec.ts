import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import {
  PlatformRealtimeClient,
  REALTIME_BROADCAST_CHANNEL,
  realtimeClient,
  type RealtimeEventEnvelope,
  type RealtimeTicketResponse,
} from './realtimeClient';
import { subscribeUserEvents } from './userChannel';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { coreAdminAuth } from '@/shared/api/core/adminAuth';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { runSessionReset } from '@/shared/session/resetHooks';

class FakeBroadcastChannel {
  static instances: FakeBroadcastChannel[] = [];
  readonly name: string;
  onmessage: ((ev: MessageEvent) => void) | null = null;
  closed = false;
  posted: unknown[] = [];

  constructor(name: string) {
    this.name = name;
    FakeBroadcastChannel.instances.push(this);
  }

  postMessage(data: unknown): void {
    this.posted.push(data);
    for (const peer of FakeBroadcastChannel.instances) {
      if (peer !== this && !peer.closed && peer.name === this.name && peer.onmessage) {
        peer.onmessage({ data } as MessageEvent);
      }
    }
  }

  close(): void {
    this.closed = true;
  }
}

class FakeWebSocket {
  static OPEN = 1;
  static CONNECTING = 0;
  static CLOSED = 3;
  static instances: FakeWebSocket[] = [];

  readonly url: string;
  readyState = FakeWebSocket.CONNECTING;
  sent: string[] = [];
  onopen: (() => void) | null = null;
  onmessage: ((ev: { data: string }) => void) | null = null;
  onclose: ((ev: { code: number; reason?: string }) => void) | null = null;
  onerror: (() => void) | null = null;

  constructor(url: string) {
    this.url = url;
    FakeWebSocket.instances.push(this);
  }

  send(data: string): void {
    this.sent.push(data);
  }

  close(code = 1000, reason = ''): void {
    this.readyState = FakeWebSocket.CLOSED;
    this.onclose?.({ code, reason });
  }

  triggerOpen(): void {
    this.readyState = FakeWebSocket.OPEN;
    this.onopen?.();
  }

  triggerMessage(payload: unknown): void {
    this.onmessage?.({ data: JSON.stringify(payload) });
  }
}

function makeEvent(overrides: Partial<RealtimeEventEnvelope> = {}): RealtimeEventEnvelope {
  return {
    seq: 10,
    eventId: 'evt-10',
    organizationId: 'org-1',
    channel: 'room:r1',
    eventType: 'chat.message.created',
    aggregateType: 'chat_message',
    aggregateId: 'msg-1',
    actorAccountId: 'acc-1',
    actorPersonId: 'per-1',
    payload: { text: 'hello' },
    targetPersonIds: null,
    createdAt: '2026-11-25T10:00:00Z',
    ...overrides,
  };
}

describe('PlatformRealtimeClient security & lifecycle', () => {
  const originalBc = globalThis.BroadcastChannel;
  const originalWs = globalThis.WebSocket;

  beforeEach(() => {
    FakeBroadcastChannel.instances = [];
    FakeWebSocket.instances = [];
    vi.stubGlobal('BroadcastChannel', FakeBroadcastChannel);
    vi.stubGlobal('WebSocket', FakeWebSocket);
    vi.spyOn(coreAdminSession, 'accessToken').mockReturnValue('active-core-access');
    vi.spyOn(coreAdminHttp, 'request').mockResolvedValue({
      ticket: 'signed-ticket',
      wsPath: '/ws',
      expiresAt: '2026-11-25T12:00:00Z',
      latestSeq: 5,
      heartbeatMs: 20000,
      accountId: 'acc-1',
      sessionId: 'sess-1',
    });
  });

  afterEach(() => {
    vi.restoreAllMocks();
    vi.stubGlobal('BroadcastChannel', originalBc);
    vi.stubGlobal('WebSocket', originalWs);
  });

  it('deduplicates and batches presence lookups by 100 UUIDs in the connected organization', async () => {
    const client = new PlatformRealtimeClient();
    await client.connect('org-1');
    const request = vi.mocked(coreAdminHttp.request).mockClear();
    const ids = Array.from(
      { length: 101 },
      (_, index) => '01900000-0000-7000-abcd-' + String(index).padStart(12, '0'),
    );
    const present = { personId: ids[0], status: 'online', lastSeenAt: null };
    const offline = { personId: ids[100], status: 'offline', lastSeenAt: null };
    request
      .mockResolvedValueOnce({
        items: [present, present, offline, { ...present, personId: ids[3], status: 'unknown' }],
      })
      .mockResolvedValueOnce({ items: [offline] });
    expect(await client.fetchPresences('org-2', ids)).toEqual([]);
    expect(await client.fetchPresences('org-1', ['invalid', ids.join(',')])).toEqual([]);
    expect(request).not.toHaveBeenCalled();
    expect(await client.fetchPresences('org-1', [...ids, ids[0]!.toUpperCase()])).toEqual([
      present,
      offline,
    ]);
    expect(request).toHaveBeenCalledTimes(2);
    expect(request).toHaveBeenNthCalledWith(
      1,
      '/realtime/presence?personIds=' + encodeURIComponent(ids.slice(0, 100).join(',')),
      expect.objectContaining({ headers: { 'X-Platform-Organization': 'org-1' }, method: 'GET' }),
    );
    expect(request).toHaveBeenNthCalledWith(
      2,
      '/realtime/presence?personIds=' + ids[100],
      expect.any(Object),
    );
    client.disconnect();
  });

  it('accepts people who hide their status and never keeps their last visit', async () => {
    const client = new PlatformRealtimeClient();
    await client.connect('org-1');
    const [first, second] = [
      '01900000-0000-7000-abcd-000000000001',
      '01900000-0000-7000-abcd-000000000002',
    ];
    vi.mocked(coreAdminHttp.request).mockResolvedValueOnce({
      items: [
        { personId: first, status: 'hidden' },
        { personId: second, status: 'hidden', lastSeenAt: '2026-11-25T10:00:00Z' },
      ],
    });
    expect(await client.fetchPresences('org-1', [first!, second!])).toEqual([
      { personId: first, status: 'hidden', lastSeenAt: null },
      { personId: second, status: 'hidden', lastSeenAt: null },
    ]);
    client.disconnect();
  });

  it('cancels presence reads on room changes and clears stale results on session changes', async () => {
    const client = new PlatformRealtimeClient();
    await client.connect('org-1');
    const personId = '01900000-0000-7000-abcd-000000000001';
    const request = vi
      .mocked(coreAdminHttp.request)
      .mockClear()
      .mockResolvedValue({
        items: [{ personId, status: 'online', lastSeenAt: null }],
      });
    const room = new AbortController();
    const first = client.fetchPresences('org-1', [personId], room.signal);
    room.abort();
    expect(await first).toEqual([]);
    expect(request.mock.calls[0]?.[1]?.signal?.aborted).toBe(true);
    const second = client.fetchPresences('org-1', [personId]);
    client.disconnect();
    expect(await second).toEqual([]);
    expect(request.mock.calls[1]?.[1]?.signal?.aborted).toBe(true);
  });

  it('shares one ticket request among concurrent consumers in the same organization', async () => {
    const client = new PlatformRealtimeClient();
    await Promise.all([client.connect('org-1'), client.connect('org-1'), client.connect('org-1')]);

    expect(coreAdminHttp.request).toHaveBeenCalledTimes(1);
    expect(FakeWebSocket.instances).toHaveLength(1);
    client.disconnect();
  });

  it('refreshes an expired Core token once for a Realtime ticket and concurrent Core requests', async () => {
    vi.mocked(coreAdminSession.accessToken).mockRestore();
    vi.mocked(coreAdminHttp.request).mockRestore();
    const staleSession = {
      sessionId: 'sess-1',
      accessToken: 'expired-access',
      refreshToken: 'valid-refresh',
      accessExpiresAt: '2000-01-01T00:00:00Z',
      sessionExpiresAt: '2099-01-01T00:00:00Z',
    };
    const renewedSession = {
      ...staleSession,
      accessToken: 'renewed-access',
      refreshToken: 'renewed-refresh',
      accessExpiresAt: '2099-01-01T00:00:00Z',
    };
    coreAdminSession.set(staleSession);
    let renew!: (value: typeof renewedSession) => void;
    const refresh = vi.spyOn(coreAdminAuth, 'refresh').mockReturnValue(
      new Promise((resolve) => {
        renew = resolve;
      }),
    );
    const calls: Array<{ path: string; authorization: string | null }> = [];
    const fetchMock = vi.fn(async (url: string, options: RequestInit) => {
      const path = new URL(url).pathname;
      calls.push({ path, authorization: new Headers(options.headers).get('Authorization') });
      const data =
        path === '/api/realtime/ticket'
          ? {
              ticket: 'signed-ticket',
              wsPath: '/ws',
              latestSeq: 0,
              accountId: 'acc-1',
              sessionId: 'sess-1',
            }
          : { ok: true };
      return new Response(JSON.stringify({ status: 'success', data }));
    });
    vi.stubGlobal('fetch', fetchMock);
    const client = new PlatformRealtimeClient();
    try {
      const connecting = client.connect('org-1');
      const context = coreAdminHttp.get('/workspace/context');
      const storage = coreAdminHttp.get('/storage/files');
      await Promise.resolve();
      expect(refresh).toHaveBeenCalledExactlyOnceWith('valid-refresh');
      expect(fetchMock).not.toHaveBeenCalled();
      renew(renewedSession);

      await Promise.all([connecting, context, storage]);
      expect(FakeWebSocket.instances).toHaveLength(1);
      expect(calls.sort((a, b) => a.path.localeCompare(b.path))).toEqual([
        { path: '/api/realtime/ticket', authorization: 'Bearer renewed-access' },
        { path: '/api/storage/files', authorization: 'Bearer renewed-access' },
        { path: '/api/workspace/context', authorization: 'Bearer renewed-access' },
      ]);
      await coreAdminHttp.get('/workspace/context');
      expect(refresh).toHaveBeenCalledTimes(1);
      expect(coreAdminSession.sessionId()).toBe('sess-1');
    } finally {
      client.disconnect();
      coreAdminSession.clear();
      vi.unstubAllGlobals();
    }
  });

  it('does not request a ticket without a Core access token', async () => {
    const client = new PlatformRealtimeClient();
    vi.mocked(coreAdminSession.accessToken).mockReturnValue(null);

    await client.connect('org-1');

    expect(coreAdminHttp.request).not.toHaveBeenCalled();
    expect(client.getConnectionStatus()).toBe('disconnected');
    expect(FakeWebSocket.instances).toHaveLength(0);
  });

  it('cancels a queued ticket when the Core session disappears', async () => {
    const client = new PlatformRealtimeClient();
    const connecting = client.connect('org-1');
    vi.mocked(coreAdminSession.accessToken).mockReturnValue(null);

    await connecting;
    window.dispatchEvent(new Event('online'));
    await Promise.resolve();

    expect(coreAdminHttp.request).not.toHaveBeenCalled();
    expect(client.getConnectionStatus()).toBe('disconnected');
    expect(FakeWebSocket.instances).toHaveLength(0);
  });

  it.each([401, 403])(
    'stops background reconnection after the shared HTTP client returns a final %i',
    async (status) => {
      vi.useFakeTimers();
      const client = new PlatformRealtimeClient();
      vi.mocked(coreAdminHttp.request).mockRejectedValueOnce(
        new ApiError(
          status,
          status === 401 ? 'auth.required' : 'access_denied',
          'Authentication or access required.',
        ),
      );
      try {
        await client.connect('org-1');
        window.dispatchEvent(new Event('online'));
        await vi.advanceTimersByTimeAsync(20_000);

        expect(coreAdminHttp.request).toHaveBeenCalledTimes(1);
        expect(client.getConnectionStatus()).toBe('disconnected');
        expect(FakeWebSocket.instances).toHaveLength(0);

        await client.connect('org-2');
        expect(coreAdminHttp.request).toHaveBeenCalledTimes(2);
        expect(FakeWebSocket.instances).toHaveLength(1);
      } finally {
        client.disconnect();
        vi.useRealTimers();
      }
    },
  );

  it('continues to reconnect after a temporary ticket network failure', async () => {
    vi.useFakeTimers();
    const client = new PlatformRealtimeClient();
    vi.mocked(coreAdminHttp.request).mockRejectedValueOnce(new NetworkError());
    try {
      await client.connect('org-1');
      await vi.advanceTimersByTimeAsync(1000);

      expect(coreAdminHttp.request).toHaveBeenCalledTimes(2);
      expect(FakeWebSocket.instances).toHaveLength(1);
    } finally {
      client.disconnect();
      vi.useRealTimers();
    }
  });

  it('closes the global connection synchronously when the Core session resets', async () => {
    try {
      await realtimeClient.connect('org-1');
      expect(FakeWebSocket.instances).toHaveLength(1);
      const socket = FakeWebSocket.instances[0]!;
      socket.triggerOpen();

      runSessionReset();

      expect(socket.readyState).toBe(FakeWebSocket.CLOSED);
    } finally {
      realtimeClient.disconnect();
    }
  });

  it('ignores an old ticket and socket callbacks after leaving and returning to an organization', async () => {
    const client = new PlatformRealtimeClient();
    const received: RealtimeEventEnvelope[] = [];
    client.subscribe('room:r1', (event) => received.push(event));
    let resolveOldTicket!: (result: RealtimeTicketResponse) => void;
    vi.mocked(coreAdminHttp.request).mockImplementationOnce(
      () => new Promise<RealtimeTicketResponse>((resolve) => (resolveOldTicket = resolve)),
    );

    const oldConnect = client.connect('org-1');
    await Promise.resolve();
    await client.connect('org-2');
    const oldSocket = FakeWebSocket.instances[0]!;
    await client.connect('org-1');
    const activeSocket = FakeWebSocket.instances[1]!;
    activeSocket.triggerOpen();
    resolveOldTicket({
      ticket: 'stale-ticket',
      wsPath: '/ws',
      expiresAt: '',
      latestSeq: 0,
      heartbeatMs: 20000,
      accountId: 'old-account',
      sessionId: 'old-session',
    });
    await oldConnect;

    oldSocket.onclose?.({ code: 4001 });
    oldSocket.triggerMessage({ type: 'event', event: makeEvent() });
    expect(FakeWebSocket.instances).toHaveLength(2);
    expect(client.getConnectionStatus()).toBe('connected');
    expect(client.getScopeKey()).toBe('acc-1:sess-1:org-1');
    expect(received).toEqual([]);
    client.disconnect();
  });

  it('scopes BroadcastChannel messages by accountId:sessionId:organizationId and rejects mismatched scopes', async () => {
    const clientA = new PlatformRealtimeClient();
    const receivedA: RealtimeEventEnvelope[] = [];
    clientA.setAuthContext('acc-1', 'sess-1');
    clientA.subscribe('room:r1', (ev) => receivedA.push(ev));
    await clientA.connect('org-1');

    const wsA = FakeWebSocket.instances[0]!;
    wsA.triggerOpen();
    expect(clientA.getScopeKey()).toBe('acc-1:sess-1:org-1');

    // Another tab of the EXACT SAME session & org receives the mirrored event
    const sameSessionPeer = FakeBroadcastChannel.instances.find((c) => !c.closed);
    expect(sameSessionPeer?.name).toBe(REALTIME_BROADCAST_CHANNEL);

    const attackerChannel = new FakeBroadcastChannel(REALTIME_BROADCAST_CHANNEL);
    // 1. Missing scopeKey -> ignored
    attackerChannel.postMessage({
      kind: 'event',
      event: makeEvent({ eventId: 'evt-no-scope', seq: 11 }),
    });
    // 2. Different sessionId -> ignored
    attackerChannel.postMessage({
      kind: 'event',
      scopeKey: 'acc-1:sess-OTHER:org-1',
      event: makeEvent({ eventId: 'evt-other-sess', seq: 12 }),
    });
    // 3. Different accountId -> ignored
    attackerChannel.postMessage({
      kind: 'event',
      scopeKey: 'acc-OTHER:sess-1:org-1',
      event: makeEvent({ eventId: 'evt-other-acc', seq: 13 }),
    });
    // 4. Different organizationId -> ignored
    attackerChannel.postMessage({
      kind: 'event',
      scopeKey: 'acc-1:sess-1:org-2',
      event: makeEvent({ eventId: 'evt-other-org', seq: 14, organizationId: 'org-2' }),
    });
    expect(receivedA).toHaveLength(0);

    // 5. Exact matching scopeKey & org -> accepted
    attackerChannel.postMessage({
      kind: 'event',
      scopeKey: 'acc-1:sess-1:org-1',
      event: makeEvent({ eventId: 'evt-valid', seq: 15 }),
    });
    expect(receivedA).toHaveLength(1);
    expect(receivedA[0]?.eventId).toBe('evt-valid');

    // Verify outbound WS events include exact scopeKey in BroadcastChannel postMessage
    wsA.triggerMessage({ type: 'event', event: makeEvent({ eventId: 'evt-ws', seq: 16 }) });
    expect(sameSessionPeer?.posted).toHaveLength(1);
    expect((sameSessionPeer?.posted[0] as { scopeKey?: string }).scopeKey).toBe(
      'acc-1:sess-1:org-1',
    );

    clientA.disconnect();
  });

  it('shares subscription acknowledgements with late tabs and stops a revoked replay', async () => {
    const leader = new PlatformRealtimeClient();
    const follower = new PlatformRealtimeClient();
    const channel = 'game:game-1';
    const status = vi.fn();
    const receive = vi.fn();
    let finishReplay!: (value: { items: RealtimeEventEnvelope[] }) => void;
    const locks = vi
      .fn()
      .mockImplementationOnce((_name, _options, callback) => callback())
      .mockReturnValue(new Promise(() => {}));
    const oldLocks = Object.getOwnPropertyDescriptor(navigator, 'locks');
    Object.defineProperty(navigator, 'locks', { configurable: true, value: { request: locks } });
    vi.useFakeTimers();
    try {
      leader.setAuthContext('acc-1', 'sess-1');
      leader.subscribe(channel, receive);
      await leader.connect('org-1');
      await vi.advanceTimersByTimeAsync(0);
      const ws = FakeWebSocket.instances[0]!;
      ws.triggerOpen();
      ws.triggerMessage({ type: 'subscribed', channel, latestSeq: 5 });
      follower.setAuthContext('acc-1', 'sess-1');
      await follower.connect('org-1');
      follower.subscribe(channel, vi.fn(), status);
      expect(status).toHaveBeenCalledWith('subscribed');
      expect(FakeWebSocket.instances).toHaveLength(1);
      vi.mocked(coreAdminHttp.request).mockImplementationOnce(
        () => new Promise((resolve) => (finishReplay = resolve)),
      );
      ws.triggerMessage({ type: 'replay_required', channel, sinceSeq: 5 });
      ws.triggerMessage({ type: 'unsubscribed', channel, reason: 'access_revoked' });
      finishReplay({ items: [makeEvent({ channel })] });
      await vi.advanceTimersByTimeAsync(5_000);
      expect(receive).not.toHaveBeenCalled();
      expect(status.mock.calls).toEqual([['subscribed'], ['revoked']]);
      expect(ws.sent.map((frame) => JSON.parse(frame))).toEqual([{ type: 'subscribe', channel }]);
    } finally {
      follower.disconnect();
      leader.disconnect();
      if (oldLocks) Object.defineProperty(navigator, 'locks', oldLocks);
      else Reflect.deleteProperty(navigator, 'locks');
      vi.useRealTimers();
    }
  });

  it('notifies only the rejected channel and ignores late acknowledgements', async () => {
    const client = new PlatformRealtimeClient();
    const status = vi.fn();
    const otherStatus = vi.fn();
    client.subscribe('game:one', vi.fn(), status);
    client.subscribe('game:two', vi.fn(), otherStatus);
    await client.connect('org-1');
    const ws = FakeWebSocket.instances[0]!;
    ws.triggerOpen();
    ws.triggerMessage({ type: 'error', channel: 'game:one', code: 'channel_forbidden' });
    ws.triggerMessage({ type: 'subscribed', channel: 'game:one', latestSeq: 9 });
    ws.triggerMessage({ type: 'subscribed', channel: 'game:two', latestSeq: 9 });
    expect(status.mock.calls).toEqual([['revoked']]);
    expect(otherStatus.mock.calls).toEqual([['subscribed']]);
    ws.close(4001, 'session_revoked');
    expect(otherStatus.mock.calls).toEqual([['subscribed'], ['revoked']]);
    client.disconnect();
  });

  it('clears caches, subscribers, backoff, and closes BroadcastChannel on logout and account/org switch', async () => {
    const client = new PlatformRealtimeClient();
    const handler = vi.fn();

    client.setAuthContext('acc-1', 'sess-1');
    client.subscribe('room:r1', handler);
    await client.connect('org-1');
    const ws1 = FakeWebSocket.instances[0]!;
    ws1.triggerOpen();
    ws1.triggerMessage({ type: 'event', event: makeEvent({ eventId: 'evt-1', seq: 42 }) });
    expect(handler).toHaveBeenCalledTimes(1);

    const bc1 = FakeBroadcastChannel.instances.find((c) => !c.closed)!;
    expect(bc1).toBeDefined();
    expect(bc1.closed).toBe(false);

    // Switch organization: closes old BC, creates new BC, resets lastSeq & seenEventIds
    await client.connect('org-2');
    expect(bc1.closed).toBe(true);
    expect(client.getScopeKey()).toBe('acc-1:sess-1:org-2');
    const ws2 = FakeWebSocket.instances[1]!;
    ws2.triggerOpen();
    // Subscribe sent on ws2 MUST NOT carry org-1's sinceSeq=42
    const subPayload = JSON.parse(ws2.sent.find((s) => s.includes('"subscribe"')) ?? '{}') as {
      sinceSeq?: number;
    };
    expect(subPayload.sinceSeq).toBeUndefined();

    // Switch account -> full reset including clearing channelSubscribers
    const bc2 = FakeBroadcastChannel.instances.find((c) => !c.closed)!;
    client.setAuthContext('acc-2', 'sess-2');
    expect(client.getScopeKey()).toBe('');
    expect(bc2.closed).toBe(true);

    // Logout / disconnect() -> clears everything
    client.subscribe('room:r2', handler);
    await client.connect('org-3');
    const ws3 = FakeWebSocket.instances[2]!;
    ws3.triggerOpen();
    client.disconnect();
    expect(client.getConnectionStatus()).toBe('disconnected');
    expect(client.getScopeKey()).toBe('');
  });

  it('shares one person channel until the last consumer leaves and reconciles only after reconnect', async () => {
    vi.useFakeTimers();
    const scope = { organizationId: 'org-1', personId: 'person-1' };
    const firstHandler = vi.fn();
    const secondHandler = vi.fn();
    const reconcileFirst = vi.fn();
    const reconcileSecond = vi.fn();
    realtimeClient.setAuthContext('acc-1', 'sess-1');
    const stopFirst = subscribeUserEvents(scope, firstHandler, reconcileFirst);
    const stopSecond = subscribeUserEvents(scope, secondHandler, reconcileSecond);
    const channel = 'user:person-1';
    const frames = (ws: FakeWebSocket) =>
      ws.sent.map((frame) => JSON.parse(frame)).filter((frame) => frame.channel === channel);
    try {
      await realtimeClient.connect('org-1');
      const first = FakeWebSocket.instances[0]!;
      first.triggerOpen();
      expect(frames(first)).toEqual([expect.objectContaining({ type: 'subscribe', channel })]);
      expect(reconcileFirst).not.toHaveBeenCalled();
      expect(reconcileSecond).not.toHaveBeenCalled();
      first.triggerMessage({ type: 'event', event: makeEvent({ channel }) });
      expect(firstHandler).toHaveBeenCalledOnce();
      expect(secondHandler).toHaveBeenCalledOnce();
      stopFirst();
      expect(frames(first)).toHaveLength(1);
      first.close(1013, 'authorization_unavailable');
      await vi.advanceTimersByTimeAsync(1_000);
      const next = FakeWebSocket.instances[1]!;
      next.triggerOpen();
      expect(frames(next)).toEqual([{ type: 'subscribe', channel, sinceSeq: 10 }]);
      expect(reconcileFirst).not.toHaveBeenCalled();
      expect(reconcileSecond).toHaveBeenCalledOnce();
      next.triggerMessage({
        type: 'event',
        event: makeEvent({ channel, seq: 11, eventId: 'evt-11' }),
      });
      expect(firstHandler).toHaveBeenCalledOnce();
      expect(secondHandler).toHaveBeenCalledTimes(2);
      stopSecond();
      expect(frames(next)).toContainEqual({ type: 'unsubscribe', channel });
    } finally {
      stopFirst();
      stopSecond();
      realtimeClient.disconnect();
      vi.useRealTimers();
    }
  });

  it('renews the ticket and resumes subscriptions after a temporary authorization outage', async () => {
    vi.useFakeTimers();
    const client = new PlatformRealtimeClient();
    const listener = vi.fn();
    try {
      client.setAuthContext('acc-1', 'sess-1');
      client.subscribe('room:r1', listener);
      await client.connect('org-1');
      const first = FakeWebSocket.instances[0]!;
      first.triggerOpen();
      first.triggerMessage({ type: 'event', event: makeEvent() });
      first.close(1013, 'authorization_unavailable');

      expect(client.getConnectionStatus()).toBe('disconnected');
      expect(client.getScopeKey()).toBe('acc-1:sess-1:org-1');
      await vi.advanceTimersByTimeAsync(1_000);
      expect(coreAdminHttp.request).toHaveBeenCalledTimes(2);
      expect(FakeWebSocket.instances).toHaveLength(2);
      const next = FakeWebSocket.instances[1]!;
      next.triggerOpen();
      expect(next.sent.map((frame) => JSON.parse(frame))).toContainEqual({
        type: 'subscribe',
        channel: 'room:r1',
        sinceSeq: 10,
      });
      next.triggerMessage({ type: 'event', event: makeEvent() });
      next.triggerMessage({ type: 'event', event: makeEvent({ seq: 11, eventId: 'evt-11' }) });
      expect(listener).toHaveBeenCalledTimes(2);
      expect(client.getConnectionStatus()).toBe('connected');
    } finally {
      client.disconnect();
      vi.useRealTimers();
    }
  });

  describe('replay after reconnect', () => {
    const room = 'room:r1';
    const quiet = 'room:quiet';

    async function reconnect(previous: FakeWebSocket): Promise<FakeWebSocket> {
      const connections = FakeWebSocket.instances.length;
      previous.close(1006, 'network');
      await vi.advanceTimersByTimeAsync(1_000);
      const next = FakeWebSocket.instances[connections]!;
      next.triggerOpen();
      return next;
    }
    const cursors = (ws: FakeWebSocket) =>
      Object.fromEntries(
        ws.sent
          .map((frame) => JSON.parse(frame) as { type: string; channel: string; sinceSeq?: number })
          .filter((frame) => frame.type === 'subscribe')
          .map((frame) => [frame.channel, frame.sinceSeq]),
      );
    const send = (ws: FakeWebSocket, overrides: Partial<RealtimeEventEnvelope>) =>
      ws.triggerMessage({ type: 'event', event: makeEvent(overrides) });

    beforeEach(() => {
      vi.useFakeTimers();
    });
    afterEach(() => {
      vi.useRealTimers();
    });

    it('delivers a late commit below the cursor once and never moves the cursor back', async () => {
      const client = new PlatformRealtimeClient();
      const received: string[] = [];
      client.setAuthContext('acc-1', 'sess-1');
      client.subscribe(room, (event) => received.push(event.eventId));
      await client.connect('org-1');
      const first = FakeWebSocket.instances[0]!;
      first.triggerOpen();
      send(first, { seq: 10, eventId: 'evt-10' });
      send(first, { seq: 12, eventId: 'evt-12' });

      const second = await reconnect(first);
      expect(cursors(second)).toEqual({ [room]: 12 });
      send(second, { seq: 10, eventId: 'evt-10' });
      send(second, { seq: 11, eventId: 'evt-11' });
      send(second, { seq: 12, eventId: 'evt-12' });
      send(second, { seq: 11, eventId: 'evt-11' });
      expect(received).toEqual(['evt-10', 'evt-12', 'evt-11']);

      const third = await reconnect(second);
      expect(cursors(third)).toEqual({ [room]: 12 });
      client.disconnect();
    });

    it('holds both websocket and tab deliveries behind unfinished replay, including on interruption', async () => {
      const client = new PlatformRealtimeClient();
      const received: number[] = [];
      client.setAuthContext('acc-1', 'sess-1');
      client.subscribe(room, (event) => received.push(event.seq));
      await client.connect('org-1');
      const tab = new FakeBroadcastChannel(REALTIME_BROADCAST_CHANNEL);
      const first = FakeWebSocket.instances[0]!;
      first.triggerOpen();
      send(first, { seq: 10 });
      const second = await reconnect(first);
      const request = vi.mocked(coreAdminHttp.request);
      const live = (ws: FakeWebSocket) => {
        send(ws, { seq: 12, eventId: 'evt-12' });
        tab.postMessage({
          kind: 'event',
          scopeKey: client.getScopeKey(),
          event: makeEvent({ seq: 13, eventId: 'evt-13' }),
        });
      };
      request.mockRejectedValueOnce(new NetworkError());
      second.triggerMessage({ type: 'replay_required', channel: room, sinceSeq: 10 });
      live(second);
      expect(received).toEqual([10]);
      await vi.advanceTimersByTimeAsync(1_000);
      const third = FakeWebSocket.instances[2]!;
      third.triggerOpen();
      expect(cursors(third)).toEqual({ [room]: 10 });
      request.mockResolvedValueOnce({ items: [makeEvent({ seq: 11, eventId: 'evt-11' })] });
      third.triggerMessage({ type: 'replay_required', channel: room, sinceSeq: 10 });
      live(third);
      await vi.advanceTimersByTimeAsync(0);
      expect(received).toEqual([10, 11, 12, 13]);
      expect(cursors(await reconnect(third))).toEqual({ [room]: 13 });
      tab.close();
      client.disconnect();
    });

    it('reads the rest of the window over HTTP from a position below the cursor', async () => {
      const client = new PlatformRealtimeClient();
      const received: string[] = [];
      client.setAuthContext('acc-1', 'sess-1');
      client.subscribe(room, (event) => received.push(event.eventId));
      await client.connect('org-1');
      const first = FakeWebSocket.instances[0]!;
      first.triggerOpen();
      send(first, { seq: 500, eventId: 'evt-500' });
      const second = await reconnect(first);
      const page = Array.from({ length: 200 }, (_, index) =>
        makeEvent({ seq: 101 + index, eventId: `evt-${101 + index}` }),
      );
      const request = vi.mocked(coreAdminHttp.request).mockClear();
      request
        .mockResolvedValueOnce({ items: page })
        .mockResolvedValueOnce({ items: [makeEvent({ seq: 500, eventId: 'evt-500' })] });
      second.triggerMessage({ type: 'replay_required', channel: room, sinceSeq: 100 });
      await vi.advanceTimersByTimeAsync(0);
      expect(request.mock.calls.map(([path]) => String(path).match(/sinceSeq=(\d+)/)![1])).toEqual([
        '100',
        '300',
      ]);
      expect(received).toEqual(['evt-500', ...page.map((event) => event.eventId)]);
      expect(cursors(await reconnect(second))).toEqual({ [room]: 500 });
      client.disconnect();
    });

    it('keeps the original resume point when paging past older delayed commits', async () => {
      const client = new PlatformRealtimeClient();
      client.setAuthContext('acc-1', 'sess-1');
      client.subscribe(room, () => undefined);
      await client.connect('org-1');
      const first = FakeWebSocket.instances[0]!;
      first.triggerOpen();
      send(first, { seq: 9000, eventId: 'seen' });
      const second = await reconnect(first);
      const request = vi.mocked(coreAdminHttp.request).mockClear();
      const page = Array.from({ length: 200 }, (_, index) =>
        makeEvent({ seq: index + 101, eventId: `late-${index}` }),
      );
      request.mockResolvedValueOnce({ items: page }).mockResolvedValueOnce({ items: [] });
      second.triggerMessage({
        type: 'replay_required',
        channel: room,
        sinceSeq: 100,
        resumeSeq: 9000,
      });
      await vi.advanceTimersByTimeAsync(0);
      expect(
        request.mock.calls.map(([path]) => {
          const params = new URL(String(path), 'https://test.invalid').searchParams;
          return [params.get('sinceSeq'), params.get('resumeSeq')];
        }),
      ).toEqual([
        ['100', '9000'],
        ['300', '9000'],
      ]);
      client.disconnect();
    });

    it('still recognizes the whole window of a quiet channel after a busy one', async () => {
      const client = new PlatformRealtimeClient();
      const received: number[] = [];
      client.setAuthContext('acc-1', 'sess-1');
      client.subscribe(quiet, (event) => received.push(event.seq));
      client.subscribe(room, () => undefined);
      await client.connect('org-1');
      const first = FakeWebSocket.instances[0]!;
      first.triggerOpen();
      const window = Array.from({ length: 500 }, (_, index) => ({
        channel: quiet,
        seq: index + 1,
        eventId: `quiet-${index + 1}`,
      }));
      window.forEach((event) => send(first, event));
      for (let seq = 1001; seq <= 6000; seq++) send(first, { seq, eventId: `busy-${seq}` });

      const second = await reconnect(first);
      expect(cursors(second)).toEqual({ [quiet]: 500, [room]: 6000 });
      window.forEach((event) => send(second, event));
      send(second, { channel: quiet, seq: 499, eventId: 'quiet-late' });
      expect(received).toEqual([...window.map((event) => event.seq), 499]);
      client.disconnect();
    });

    it('starts over after a channel is left', async () => {
      const client = new PlatformRealtimeClient();
      const listener = vi.fn();
      client.setAuthContext('acc-1', 'sess-1');
      const leave = client.subscribe(room, listener);
      await client.connect('org-1');
      const ws = FakeWebSocket.instances[0]!;
      ws.triggerOpen();
      send(ws, { seq: 10 });
      leave();
      ws.sent.length = 0;
      client.subscribe(room, listener);
      expect(cursors(ws)).toEqual({ [room]: undefined });
      client.disconnect();
    });
  });

  it('stops reconnecting when server closes WebSocket with code 4001 (revoked session)', async () => {
    vi.useFakeTimers();
    const client = new PlatformRealtimeClient();
    client.setAuthContext('acc-1', 'sess-1');
    await client.connect('org-1');

    const ws = FakeWebSocket.instances[0]!;
    ws.triggerOpen();
    ws.close(4001, 'session_revoked');

    await vi.advanceTimersByTimeAsync(20_000);
    expect(FakeWebSocket.instances).toHaveLength(1);
    expect(client.getConnectionStatus()).toBe('disconnected');
    vi.useRealTimers();
  });
});
