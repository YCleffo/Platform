import { coreAdminSession } from '@/core/admin/session';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import { ApiError } from '@/shared/api/errors';
import { isNullableString, isRecord, isUuid } from '@/shared/api/guards';
import { onSessionReset } from '@/shared/session/resetHooks';

export interface RealtimeTicketResponse {
  ticket: string;
  wsPath: string;
  expiresAt: string;
  latestSeq: number;
  heartbeatMs: number;
  accountId?: string;
  sessionId?: string;
}

export interface RealtimeEventEnvelope {
  seq: number;
  eventId: string;
  organizationId: string;
  channel: string;
  eventType: string;
  aggregateType: string;
  aggregateId: string;
  actorAccountId: string | null;
  actorPersonId: string | null;
  payload: Record<string, unknown>;
  targetPersonIds: string[] | null;
  createdAt: string;
  ephemeral?: boolean;
}

export interface PresenceEntry {
  personId: string;
  status: 'online' | 'offline';
  lastSeenAt: string | null;
}

const PRESENCE_BATCH_SIZE = 100;

type BroadcastPayload = { scopeKey: string } & (
  | { kind: 'event'; event: RealtimeEventEnvelope }
  | { kind: 'state'; status: ConnectionStatus }
  | { kind: 'subscriptions'; tabId: string; channels: string[] }
  | { kind: 'subscription'; channel: string; status: SubscriptionStatus; tabId?: string }
  | { kind: 'leave'; tabId: string }
);

type ConnectionStatus = 'disconnected' | 'connecting' | 'connected';
type SubscriptionStatus = 'subscribed' | 'revoked';

type EventHandler = (event: RealtimeEventEnvelope) => void;
type SubscriptionHandler = (status: SubscriptionStatus) => void;
type StatusHandler = (status: ConnectionStatus, organizationId: string) => void;

export const REALTIME_BROADCAST_CHANNEL = 'platform_realtime_sync_v1';

export class PlatformRealtimeClient {
  private ws: WebSocket | null = null;
  private accountId = '';
  private sessionId = '';
  private organizationId = '';
  private status: ConnectionStatus = 'disconnected';
  private reconnectTimer: ReturnType<typeof setTimeout> | null = null;
  private heartbeatTimer: ReturnType<typeof setInterval> | null = null;
  private backoffMs = 500;
  private manualClose = false;
  private scopeVersion = 0;
  private scopeAbort = new AbortController();
  private pendingConnection: Promise<void> | null = null;

  private readonly channelSubscribers = new Map<
    string,
    Map<EventHandler, SubscriptionHandler | undefined>
  >();
  private readonly acknowledged = new Set<string>();
  private readonly statusSubscribers = new Set<StatusHandler>();
  private readonly lastSeqByChannel = new Map<string, number>();
  private readonly seenEventIds = new Set<string>();
  private broadcast: BroadcastChannel | null = null;
  private coordination: AbortController | null = null;
  private coordinatorTimer: ReturnType<typeof setInterval> | null = null;
  private isLeader = false;
  private tabId = '';
  private leaderSeenAt = 0;
  private readonly peers = new Map<string, { channels: string[]; updatedAt: number }>();
  private readonly wireChannels = new Set<string>();
  private readonly replaying = new Map<string, RealtimeEventEnvelope[]>();
  private networkHooksInstalled = false;

  private readonly handleBrowserOnline = (): void => {
    if (!this.organizationId || this.manualClose) return;
    if (this.coordination && !this.isLeader) return;
    this.backoffMs = 500;
    if (this.reconnectTimer) {
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
    if (this.ws?.readyState === WebSocket.OPEN || this.ws?.readyState === WebSocket.CONNECTING) {
      return;
    }
    void this.openSocket();
  };

  private readonly handleBrowserVisible = (): void => {
    if (typeof document === 'undefined' || document.visibilityState !== 'visible') return;
    this.handleBrowserOnline();
  };

  private readonly handleBrowserOffline = (): void => {
    if (!this.ws) return;
    try {
      this.ws.close(4000, 'network_offline');
    } catch {
      // The next heartbeat or close handler will clean up a broken socket.
    }
  };

  getConnectionStatus(): 'disconnected' | 'connecting' | 'connected' {
    return this.status;
  }

  getScopeKey(): string {
    if (!this.accountId || !this.sessionId || !this.organizationId) {
      return '';
    }
    return `${this.accountId}:${this.sessionId}:${this.organizationId}`;
  }

  /**
   * Binds the authenticated account + session identity used to scope BroadcastChannel sync.
   * Switching or clearing accounts resets all session-scoped caches and subscriptions.
   */
  setAuthContext(accountId: string, sessionId: string): void {
    const nextAccount = accountId.trim();
    const nextSession = sessionId.trim();

    if (!nextAccount || !nextSession) {
      this.disconnect(true);
      return;
    }

    const switchingIdentity =
      (this.accountId !== '' && this.accountId !== nextAccount) ||
      (this.sessionId !== '' && this.sessionId !== nextSession);

    if (switchingIdentity) {
      this.disconnect(true);
    }

    this.accountId = nextAccount;
    this.sessionId = nextSession;

    if (this.organizationId !== '' && !this.broadcast) this.recreateBroadcastChannel();
  }

  onStatusChange(handler: StatusHandler): () => void {
    this.statusSubscribers.add(handler);
    handler(this.status, this.organizationId);
    return () => {
      this.statusSubscribers.delete(handler);
    };
  }

  private installNetworkHooks(): void {
    if (this.networkHooksInstalled || typeof window === 'undefined') return;
    this.networkHooksInstalled = true;
    window.addEventListener('online', this.handleBrowserOnline);
    window.addEventListener('offline', this.handleBrowserOffline);
    document.addEventListener('visibilitychange', this.handleBrowserVisible);
  }

  private removeNetworkHooks(): void {
    if (!this.networkHooksInstalled || typeof window === 'undefined') return;
    this.networkHooksInstalled = false;
    window.removeEventListener('online', this.handleBrowserOnline);
    window.removeEventListener('offline', this.handleBrowserOffline);
    document.removeEventListener('visibilitychange', this.handleBrowserVisible);
  }

  async connect(organizationId: string): Promise<void> {
    if (!organizationId || !coreAdminSession.accessToken()) {
      return;
    }
    this.installNetworkHooks();
    if (
      this.organizationId === organizationId &&
      (this.ws?.readyState === WebSocket.OPEN || this.ws?.readyState === WebSocket.CONNECTING)
    ) {
      return;
    }
    if (this.organizationId !== organizationId) {
      this.disconnect(false);
      this.organizationId = organizationId;
      this.recreateBroadcastChannel();
    }

    this.manualClose = false;
    if (this.coordinateTabs()) return;
    await this.openSocket();
  }

  disconnect(resetSession = true): void {
    this.manualClose = true;
    this.scopeVersion += 1;
    this.scopeAbort.abort();
    this.scopeAbort = new AbortController();
    this.pendingConnection = null;
    this.stopCoordination();
    this.organizationId = '';
    if (this.reconnectTimer) {
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
    if (this.heartbeatTimer) {
      clearInterval(this.heartbeatTimer);
      this.heartbeatTimer = null;
    }
    const socket = this.ws;
    this.ws = null;
    if (socket) {
      try {
        socket.close(1000, 'client_disconnect');
      } catch {
        // Ignore close errors
      }
    }

    this.lastSeqByChannel.clear();
    this.seenEventIds.clear();
    this.wireChannels.clear();
    this.acknowledged.clear();
    this.replaying.clear();
    this.backoffMs = 500;
    this.closeBroadcastChannel();

    if (resetSession) {
      this.accountId = '';
      this.sessionId = '';
      this.channelSubscribers.clear();
      this.removeNetworkHooks();
    }

    this.setStatus('disconnected');
  }

  subscribe(
    channel: string,
    handler: EventHandler,
    onSubscription?: SubscriptionHandler,
  ): () => void {
    let subscribers = this.channelSubscribers.get(channel);
    const isNew = !subscribers;
    if (!subscribers) {
      subscribers = new Map();
      this.channelSubscribers.set(channel, subscribers);
    }
    subscribers.set(handler, onSubscription);

    if (this.acknowledged.has(channel)) onSubscription?.('subscribed');
    if (isNew) this.updateSubscriptions();

    return () => {
      const current = this.channelSubscribers.get(channel);
      if (!current || current !== subscribers) return;
      current.delete(handler);
      if (current.size === 0) {
        this.channelSubscribers.delete(channel);
        if (!this.isLeader) this.acknowledged.delete(channel);
        this.updateSubscriptions();
      }
    };
  }

  private subscriptionChanged(channel: string, status: SubscriptionStatus): void {
    if (this.isLeader) {
      this.post({ kind: 'subscription', scopeKey: this.getScopeKey(), channel, status });
    } else if (!this.channelSubscribers.has(channel)) return;
    if (status === 'subscribed') {
      if (this.acknowledged.has(channel)) return;
      this.acknowledged.add(channel);
    } else {
      this.acknowledged.delete(channel);
      this.wireChannels.delete(channel);
      this.lastSeqByChannel.delete(channel);
      this.replaying.delete(channel);
      for (const peer of this.peers.values()) {
        peer.channels = peer.channels.filter((name) => name !== channel);
      }
    }
    const listeners = this.channelSubscribers.get(channel);
    if (status === 'revoked') this.channelSubscribers.delete(channel);
    for (const listener of listeners?.values() ?? []) {
      try {
        listener?.(status);
      } catch {
        // Listener errors stay isolated
      }
    }
  }

  sendTyping(roomId: string, typing: boolean): void {
    if (this.ws?.readyState === WebSocket.OPEN) {
      this.ws.send(JSON.stringify({ type: 'typing', roomId, typing }));
    } else if (this.organizationId) {
      void coreAdminHttp
        .request('/realtime/typing', {
          method: 'POST',
          headers: organizationHeaders(this.organizationId),
          body: { roomId, typing },
        })
        .catch(() => undefined);
    }
  }

  private async replayChannel(channel: string, cursor: number): Promise<void> {
    if (!this.organizationId || this.replaying.has(channel)) return;
    const scope = this.scopeVersion;
    const organizationId = this.organizationId;
    const signal = this.scopeAbort.signal;
    const buffered: RealtimeEventEnvelope[] = [];
    const socket = this.ws;
    this.replaying.set(channel, buffered);
    try {
      for (;;) {
        const { items } = await coreAdminHttp.request<{ items: RealtimeEventEnvelope[] }>(
          '/realtime/events?channel=' +
            encodeURIComponent(channel) +
            '&sinceSeq=' +
            cursor +
            '&limit=200',
          { method: 'GET', headers: organizationHeaders(organizationId), signal },
        );
        if (
          scope !== this.scopeVersion ||
          socket !== this.ws ||
          this.replaying.get(channel) !== buffered
        )
          return;
        for (const event of items) {
          if (this.replaying.get(channel) !== buffered) return;
          this.dispatchEvent(event, true);
        }
        if (items.length < 200) break;
        const next = items.at(-1)?.seq;
        if (next === undefined || next <= cursor) break;
        cursor = next;
      }
      for (const event of buffered.sort((a, b) => a.seq - b.seq)) {
        if (this.replaying.get(channel) !== buffered) return;
        this.dispatchEvent(event, true);
      }
    } catch {
      // Reconnect from the last delivered cursor if replay was interrupted.
      if (
        scope === this.scopeVersion &&
        socket === this.ws &&
        this.replaying.get(channel) === buffered
      )
        socket?.close(4000, 'replay_interrupted');
    } finally {
      if (this.replaying.get(channel) === buffered) this.replaying.delete(channel);
    }
  }

  async fetchPresences(
    organizationId: string,
    personIds: readonly string[],
    signal?: AbortSignal,
  ): Promise<PresenceEntry[]> {
    if (!organizationId || this.organizationId !== organizationId || !personIds.length) return [];
    const ids = [...new Set(personIds.filter(isUuid).map((id) => id.toLowerCase()))];
    const requestSignal = signal
      ? AbortSignal.any([signal, this.scopeAbort.signal])
      : this.scopeAbort.signal;
    const entries: PresenceEntry[] = [];
    for (let offset = 0; offset < ids.length; offset += PRESENCE_BATCH_SIZE) {
      if (requestSignal.aborted) return [];
      const batch = ids.slice(offset, offset + PRESENCE_BATCH_SIZE);
      const res = await coreAdminHttp.request<unknown>(
        `/realtime/presence?personIds=${encodeURIComponent(batch.join(','))}`,
        {
          method: 'GET',
          headers: organizationHeaders(organizationId),
          signal: requestSignal,
        },
      );
      if (requestSignal.aborted) return [];
      if (!isRecord(res) || !Array.isArray(res.items)) continue;
      const expected = new Set(batch);
      for (const item of res.items) {
        if (
          !isRecord(item) ||
          !isUuid(item.personId) ||
          (item.status !== 'online' && item.status !== 'offline') ||
          !isNullableString(item.lastSeenAt) ||
          !expected.delete(item.personId)
        )
          continue;
        entries.push({ personId: item.personId, status: item.status, lastSeenAt: item.lastSeenAt });
      }
    }
    return entries;
  }

  private post(message: BroadcastPayload): void {
    this.broadcast?.postMessage(message);
  }

  private coordinateTabs(): boolean {
    const scopeKey = this.getScopeKey();
    if (
      !scopeKey ||
      !this.broadcast ||
      typeof navigator === 'undefined' ||
      !navigator.locks?.request ||
      typeof crypto.randomUUID !== 'function'
    )
      return false;
    if (this.coordination) return true;
    const coordinator = new AbortController();
    this.coordination = coordinator;
    this.tabId = crypto.randomUUID();
    this.leaderSeenAt = Date.now();
    this.updateSubscriptions();
    this.coordinatorTimer = setInterval(() => {
      if (this.isLeader) {
        for (const [id, peer] of this.peers) {
          if (Date.now() - peer.updatedAt > 45_000) this.peers.delete(id);
        }
        this.updateSubscriptions();
        this.post({ kind: 'state', scopeKey, status: this.status });
      } else {
        if (Date.now() - this.leaderSeenAt > 20_000) this.setStatus('disconnected');
        this.updateSubscriptions();
      }
    }, 4000);
    void navigator.locks
      .request('platform-realtime:' + scopeKey, { signal: coordinator.signal }, async () => {
        if (coordinator.signal.aborted || this.getScopeKey() !== scopeKey) return;
        this.isLeader = true;
        await this.openSocket();
        if (coordinator.signal.aborted) return;
        await new Promise<void>((resolve) =>
          coordinator.signal.addEventListener('abort', () => resolve(), { once: true }),
        );
      })
      .catch(() => {
        if (coordinator.signal.aborted || this.coordination !== coordinator) return;
        this.stopCoordination();
        void this.openSocket();
      });
    return true;
  }

  private stopCoordination(): void {
    const scopeKey = this.getScopeKey();
    if (this.coordination && scopeKey) this.post({ kind: 'leave', scopeKey, tabId: this.tabId });
    this.coordination?.abort();
    this.coordination = null;
    if (this.coordinatorTimer) clearInterval(this.coordinatorTimer);
    this.coordinatorTimer = null;
    this.isLeader = false;
    this.peers.clear();
  }

  private updateSubscriptions(): void {
    if (this.coordination && !this.isLeader) {
      this.post({
        kind: 'subscriptions',
        scopeKey: this.getScopeKey(),
        tabId: this.tabId,
        channels: [...this.channelSubscribers.keys()],
      });
      return;
    }
    if (this.ws?.readyState !== WebSocket.OPEN) return;
    const desired = new Set(this.channelSubscribers.keys());
    for (const { channels } of this.peers.values())
      for (const channel of channels) desired.add(channel);
    for (const channel of desired) {
      if (this.wireChannels.has(channel)) continue;
      this.wireChannels.add(channel);
      this.sendSubscribe(channel);
    }
    for (const channel of this.wireChannels) {
      if (desired.has(channel)) continue;
      this.wireChannels.delete(channel);
      this.acknowledged.delete(channel);
      this.replaying.delete(channel);
      this.lastSeqByChannel.delete(channel);
      this.ws.send(JSON.stringify({ type: 'unsubscribe', channel }));
    }
  }

  private closeBroadcastChannel(): void {
    if (this.broadcast) {
      try {
        this.broadcast.onmessage = null;
        this.broadcast.close();
      } catch {
        // Ignore close errors
      }
      this.broadcast = null;
    }
  }

  private recreateBroadcastChannel(): void {
    this.closeBroadcastChannel();
    if (typeof BroadcastChannel === 'undefined' || this.getScopeKey() === '') {
      return;
    }
    this.broadcast = new BroadcastChannel(REALTIME_BROADCAST_CHANNEL);
    this.broadcast.onmessage = (ev: MessageEvent) => {
      const activeScope = this.getScopeKey();
      if (!activeScope) {
        return;
      }
      const msg = ev.data as BroadcastPayload | undefined;
      if (!msg || msg.scopeKey !== activeScope) return;
      switch (msg.kind) {
        case 'event':
          if (msg.event?.organizationId === this.organizationId)
            this.dispatchEvent(msg.event, false);
          break;
        case 'state':
          if (!this.coordination || this.isLeader) return;
          this.leaderSeenAt = Date.now();
          this.setStatus(msg.status);
          break;
        case 'subscription':
          if (!this.coordination || this.isLeader || (msg.tabId && msg.tabId !== this.tabId))
            return;
          if (
            typeof msg.channel === 'string' &&
            (msg.status === 'subscribed' || msg.status === 'revoked')
          )
            this.subscriptionChanged(msg.channel, msg.status);
          break;
        case 'subscriptions': {
          if (!this.coordination || !Array.isArray(msg.channels) || typeof msg.tabId !== 'string')
            return;
          const previous = this.peers.get(msg.tabId)?.channels ?? [];
          const channels = msg.channels
            .filter((channel) => typeof channel === 'string')
            .slice(0, 200);
          this.peers.set(msg.tabId, { channels, updatedAt: Date.now() });
          if (this.isLeader) {
            for (const channel of channels) {
              if (!previous.includes(channel) && this.acknowledged.has(channel)) {
                this.post({
                  kind: 'subscription',
                  scopeKey: activeScope,
                  channel,
                  status: 'subscribed',
                  tabId: msg.tabId,
                });
              }
            }
            this.updateSubscriptions();
          }
          break;
        }
        case 'leave':
          this.peers.delete(msg.tabId);
          if (this.isLeader) this.updateSubscriptions();
          break;
      }
    };
  }

  private openSocket(): Promise<void> {
    if (this.pendingConnection) return this.pendingConnection;
    const orgId = this.organizationId;
    if (
      !orgId ||
      this.manualClose ||
      this.ws?.readyState === WebSocket.OPEN ||
      this.ws?.readyState === WebSocket.CONNECTING
    ) {
      return Promise.resolve();
    }
    if (this.reconnectTimer) {
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
    const scope = this.scopeVersion;
    const pending = Promise.resolve().then(() => this.establishSocket(orgId, scope));
    this.pendingConnection = pending;
    return pending.finally(() => {
      if (this.pendingConnection === pending) this.pendingConnection = null;
    });
  }

  private async establishSocket(orgId: string, scope: number): Promise<void> {
    const current = () => scope === this.scopeVersion && !this.manualClose;
    if (!current()) return;

    this.setStatus('connecting');
    if (!current()) return;
    if (!coreAdminSession.accessToken()) {
      this.disconnect();
      return;
    }
    try {
      const ticketRes = await coreAdminHttp.request<RealtimeTicketResponse>('/realtime/ticket', {
        method: 'POST',
        headers: organizationHeaders(orgId),
        body: { organizationId: orgId },
        signal: this.scopeAbort.signal,
      });
      if (!current()) return;

      if (ticketRes.accountId && ticketRes.sessionId) {
        const switching =
          (this.accountId !== '' && this.accountId !== ticketRes.accountId) ||
          (this.sessionId !== '' && this.sessionId !== ticketRes.sessionId);
        const changed =
          this.accountId !== ticketRes.accountId || this.sessionId !== ticketRes.sessionId;
        if (switching) {
          this.lastSeqByChannel.clear();
          this.seenEventIds.clear();
        }
        this.accountId = ticketRes.accountId;
        this.sessionId = ticketRes.sessionId;
        if (changed || !this.broadcast) {
          this.recreateBroadcastChannel();
        }
      }

      const proto = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
      const url = `${proto}//${window.location.host}${ticketRes.wsPath}?ticket=${encodeURIComponent(ticketRes.ticket)}`;
      const ws = new WebSocket(url);
      this.ws = ws;
      let lastReceivedAt = Date.now();

      ws.onopen = () => {
        if (this.ws !== ws || !current()) return;
        this.backoffMs = 500;
        this.setStatus('connected');
        this.updateSubscriptions();
        if (this.heartbeatTimer) clearInterval(this.heartbeatTimer);
        const heartbeatMs = ticketRes.heartbeatMs || 20000;
        this.heartbeatTimer = setInterval(() => {
          if (this.ws !== ws || ws.readyState !== WebSocket.OPEN) return;
          if (Date.now() - lastReceivedAt > heartbeatMs * 3) ws.close(4000, 'heartbeat_timeout');
          else ws.send(JSON.stringify({ type: 'ping' }));
        }, heartbeatMs);
      };

      ws.onmessage = (msg) => {
        if (this.ws !== ws || !current()) return;
        lastReceivedAt = Date.now();
        try {
          const parsed = JSON.parse(String(msg.data)) as {
            type?: string;
            event?: RealtimeEventEnvelope;
            channel?: string;
            code?: string;
            reason?: string;
            sinceSeq?: number;
            latestSeq?: number;
          };
          if (parsed.type === 'event' && parsed.event) {
            const waiting = this.replaying.get(parsed.event.channel);
            if (waiting && !parsed.event.ephemeral) {
              if (waiting.length >= 2000) ws.close(4000, 'replay_buffer_limit');
              else waiting.push(parsed.event);
            } else this.dispatchEvent(parsed.event, true);
          } else if (
            parsed.type === 'replay_required' &&
            parsed.channel &&
            this.wireChannels.has(parsed.channel) &&
            Number.isSafeInteger(parsed.sinceSeq)
          ) {
            void this.replayChannel(parsed.channel, parsed.sinceSeq!);
          } else if (
            parsed.type === 'subscribed' &&
            parsed.channel &&
            this.wireChannels.has(parsed.channel) &&
            Number.isSafeInteger(parsed.latestSeq)
          ) {
            if (!this.lastSeqByChannel.has(parsed.channel))
              this.lastSeqByChannel.set(parsed.channel, parsed.latestSeq!);
            this.subscriptionChanged(parsed.channel, 'subscribed');
          } else if (
            parsed.channel &&
            this.wireChannels.has(parsed.channel) &&
            ((parsed.type === 'unsubscribed' &&
              (parsed.reason === 'member_removed' || parsed.reason === 'access_revoked')) ||
              (parsed.type === 'error' &&
                (parsed.code === 'channel_forbidden' || parsed.code === 'too_many_channels')))
          ) {
            this.subscriptionChanged(parsed.channel, 'revoked');
          }
        } catch {
          // Ignore malformed frame
        }
      };

      ws.onclose = (ev) => {
        if (this.ws !== ws || !current()) return;
        if (this.heartbeatTimer) {
          clearInterval(this.heartbeatTimer);
          this.heartbeatTimer = null;
        }
        this.ws = null;
        if (ev.code === 4001) {
          for (const channel of this.wireChannels) this.subscriptionChanged(channel, 'revoked');
        }
        this.wireChannels.clear();
        this.replaying.clear();
        if (ev.code === 4001) {
          this.manualClose = true;
        }
        this.setStatus('disconnected');
        if (current()) {
          this.scheduleReconnect();
        }
      };

      ws.onerror = () => {
        // Error triggers onclose which handles backoff
      };
    } catch (error) {
      if (!current()) return;
      // The HTTP client has already attempted session renewal before returning a 401.
      if (error instanceof ApiError && error.status === 401) {
        this.disconnect(false);
        return;
      }
      this.setStatus('disconnected');
      this.scheduleReconnect();
    }
  }

  private scheduleReconnect(): void {
    if (this.reconnectTimer || this.manualClose) return;
    const wait = this.backoffMs * (0.8 + Math.random() * 0.4);
    this.backoffMs = Math.min(15000, Math.round(this.backoffMs * 1.8));
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null;
      void this.openSocket();
    }, wait);
  }

  private sendSubscribe(channel: string): void {
    if (this.ws?.readyState !== WebSocket.OPEN) return;
    const sinceSeq = this.lastSeqByChannel.get(channel);
    this.ws.send(
      JSON.stringify({
        type: 'subscribe',
        channel,
        ...(sinceSeq !== undefined ? { sinceSeq } : {}),
      }),
    );
  }

  private dispatchEvent(event: RealtimeEventEnvelope, mirrorToTabs: boolean): void {
    if (this.organizationId && event.organizationId !== this.organizationId) {
      return;
    }
    if (!event.ephemeral && event.eventId) {
      if (this.seenEventIds.has(event.eventId)) {
        return;
      }
      this.seenEventIds.add(event.eventId);
      if (this.seenEventIds.size > 4000) {
        const first = this.seenEventIds.values().next().value;
        if (first) this.seenEventIds.delete(first);
      }
    }
    if (event.seq > 0) {
      const prev = this.lastSeqByChannel.get(event.channel) ?? 0;
      if (event.seq > prev) {
        this.lastSeqByChannel.set(event.channel, event.seq);
      }
    }

    const scopeKey = this.getScopeKey();
    if (mirrorToTabs && this.broadcast && scopeKey !== '' && (!event.ephemeral || this.isLeader)) {
      const payload: BroadcastPayload = { kind: 'event', scopeKey, event };
      this.broadcast.postMessage(payload);
    }

    const subs = this.channelSubscribers.get(event.channel);
    if (subs) {
      for (const fn of subs.keys()) {
        try {
          fn(event);
        } catch {
          // Listener errors stay isolated
        }
      }
    }
  }

  private setStatus(next: ConnectionStatus): void {
    if (next === this.status) return;
    if (next !== 'connected') this.acknowledged.clear();
    this.status = next;
    if (this.isLeader) this.post({ kind: 'state', scopeKey: this.getScopeKey(), status: next });
    for (const fn of this.statusSubscribers) {
      fn(next, this.organizationId);
    }
  }
}

export const realtimeClient = new PlatformRealtimeClient();
onSessionReset(() => realtimeClient.disconnect());
