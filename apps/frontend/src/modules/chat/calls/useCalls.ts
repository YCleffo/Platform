import { computed, onScopeDispose, ref, shallowRef } from 'vue';
import { defineStore } from 'pinia';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { useToast } from '@/shared/composables/useToast';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import type { RealtimeEventEnvelope } from '@/shared/realtime/realtimeClient';
import { chatT } from '../chatI18n';
import {
  callApi,
  type CallKind,
  type CallResponse,
  type CallScope,
  type CallTicket,
  type ChatCall,
} from './callApi';
import {
  loadMediaProvider,
  type CallSource,
  type MediaProvider,
  type MediaView,
} from './MediaProvider';

function failure(error: unknown) {
  if (error instanceof ApiError) {
    if (error.status === 403 || error.status === 404) return chatT('callForbidden');
    if (error.code === 'call_no_recipients') return chatT('callNoRecipients');
    if (error.code === 'call_too_large') return chatT('callTooLarge');
    if (error.code === 'call_claim_conflict' || error.code === 'call_in_progress')
      return chatT('callBusy');
    if (error.code === 'call_ended' || error.code === 'call_not_invited') return chatT('callEnded');
  }
  return chatT('callFailure');
}

function resultLabel(call: ChatCall) {
  if (call.endReason === 'declined') return chatT('callDeclined');
  if (call.endReason === 'timeout') return chatT('callTimeout');
  if (call.endReason === 'access_revoked') return chatT('callForbidden');
  if (call.endReason === 'disconnected') return chatT('callDisconnected');
  return chatT('callEnded');
}

export const useCalls = defineStore('chat-calls', () => {
  const toast = useToast();
  const scope = shallowRef<CallScope | null>(null);
  const items = shallowRef<ChatCall[]>([]);
  const enabled = ref(false);
  const allowed = shallowRef<Record<CallKind, boolean>>({ audio: false, video: false });
  const canUse = (kind: CallKind) => allowed.value[kind] === true;
  const busy = ref(false);
  const mediaBusy = ref(false);
  const minimized = ref(false);
  const activeId = ref('');
  const provider = shallowRef<MediaProvider>();
  const media = shallowRef<MediaView>();
  const current = computed(() => items.value.find((call) => call.id === activeId.value));
  const incoming = computed(() =>
    items.value.find((call) => call.myStatus === 'invited' && !call.expired),
  );
  const visible = computed(() => current.value ?? incoming.value);

  let stop: (() => void) | undefined;
  let controller = new AbortController();
  let epoch = -1;
  let listVersion = 0;
  const revisions = new Map<string, number>();
  const reads = new Map<string, AbortController>();

  function closeMedia() {
    const session = provider.value;
    provider.value = undefined;
    media.value = undefined;
    mediaBusy.value = false;
    activeId.value = '';
    if (session) void session.disconnect().catch(() => undefined);
  }

  function remove(id: string) {
    if (id === activeId.value) closeMedia();
    items.value = items.value.filter((call) => call.id !== id);
  }

  function apply(call: ChatCall): boolean {
    if (!canUse(call.kind)) return false;
    if ((revisions.get(call.id) ?? 0) > call.revision) return false;
    revisions.set(call.id, call.revision);
    if (call.state === 'ended' || (call.state === 'ringing' && call.expired)) {
      if (activeId.value === call.id) toast.show(resultLabel(call), 'info');
      remove(call.id);
      return false;
    }
    const previous = items.value.find((item) => item.id === call.id);
    if (activeId.value === call.id && call.myStatus !== 'joined') closeMedia();
    items.value = previous
      ? items.value.map((item) => (item.id === call.id ? call : item))
      : [call, ...items.value];
    return true;
  }

  async function refresh() {
    const selected = scope.value;
    if (!selected) return;
    const version = ++listVersion;
    const signal = controller.signal;
    const observed = new Map(revisions);
    try {
      const result = await callApi.list(selected, signal);
      if (signal.aborted || version !== listVersion) return;
      enabled.value = result.enabled;
      for (const call of result.items) apply(call);
      const ids = new Set(result.items.map((item) => item.id));
      for (const call of items.value) {
        if (!ids.has(call.id) && observed.get(call.id) === revisions.get(call.id)) remove(call.id);
      }
    } catch (error) {
      if (signal.aborted || version !== listVersion) return;
      if (error instanceof ApiError && (error.status === 403 || error.status === 404)) {
        enabled.value = false;
        closeMedia();
        items.value = [];
      }
    }
  }

  async function sync(id: string, revision: number) {
    const selected = scope.value;
    if (!selected || (revisions.get(id) ?? 0) >= revision) return;
    reads.get(id)?.abort();
    const read = new AbortController();
    reads.set(id, read);
    try {
      const call = await callApi.get(selected, id, read.signal);
      if (!read.signal.aborted) apply(call);
    } catch (error) {
      if (read.signal.aborted) return;
      if (error instanceof ApiError && (error.status === 403 || error.status === 404)) {
        remove(id);
      } else {
        void refresh();
      }
    } finally {
      if (reads.get(id) === read) reads.delete(id);
    }
  }

  function signal(event: RealtimeEventEnvelope) {
    const { callId, roomId, revision } = event.payload;
    if (
      event.eventType === 'chat.call.updated' &&
      typeof callId === 'string' &&
      typeof revision === 'number'
    ) {
      void sync(callId, revision);
    } else if (
      event.eventType === 'chat.member.removed' ||
      event.eventType === 'chat.member.updated'
    ) {
      if (items.value.some((call) => call.roomId === roomId)) void refresh();
    }
  }

  function setScope(
    requested: CallScope | null,
    sessionEpoch: number,
    access: Record<CallKind, boolean> = { audio: false, video: false },
  ) {
    const next = access.audio || access.video ? requested : null;
    const previous = scope.value;
    if (
      epoch === sessionEpoch &&
      allowed.value.audio === access.audio &&
      allowed.value.video === access.video &&
      next?.organizationId === previous?.organizationId &&
      next?.personId === previous?.personId &&
      next?.context?.id === previous?.context?.id &&
      next?.context?.type === previous?.context?.type
    )
      return;

    if (previous && current.value && epoch === sessionEpoch) {
      void callApi.respond(previous, current.value, 'leave').catch(() => undefined);
    }
    stop?.();
    stop = undefined;
    controller.abort();
    controller = new AbortController();
    for (const read of reads.values()) read.abort();
    reads.clear();
    revisions.clear();
    closeMedia();
    items.value = [];
    busy.value = false;
    enabled.value = false;
    allowed.value = access;
    epoch = sessionEpoch;
    scope.value = next;
    if (next) {
      stop = subscribeUserEvents(next, signal, refresh);
      void refresh();
    }
  }

  async function connect(
    request: (scope: CallScope, key: string, signal: AbortSignal) => Promise<CallTicket>,
  ) {
    const selected = scope.value;
    if (!selected || busy.value || current.value) return;
    busy.value = true;
    const signal = controller.signal;
    let ticket: CallTicket | undefined;
    try {
      const key = crypto.randomUUID();
      try {
        ticket = await request(selected, key, signal);
      } catch (error) {
        // The server may have committed the claim before a response was lost.
        if (signal.aborted || !(error instanceof NetworkError)) throw error;
        ticket = await request(selected, key, signal);
      }
      if (signal.aborted) return;
      const id = ticket.call.id;
      apply(ticket.call);
      const current = items.value.find((item) => item.id === id);
      const identity = (call: ChatCall) =>
        call.participants.find((person) => person.personId === selected.personId)?.mediaId;
      if (!current || current.myStatus !== 'joined' || identity(current) !== identity(ticket.call))
        return;
      activeId.value = id;
      minimized.value = false;
      const session = await loadMediaProvider(ticket.media.provider);
      if (signal.aborted || activeId.value !== id) {
        await session.disconnect();
        return;
      }
      provider.value = session;
      await session.connect(ticket.media, ticket.call.kind, (view) => {
        if (provider.value !== session) return;
        media.value = view;
        if (view.status === 'disconnected' && !busy.value) {
          toast.show(chatT('callDisconnected'), 'error');
          void respond('leave');
        }
      });
      if (provider.value === session && media.value?.status === 'disconnected') {
        throw new Error('Media disconnected');
      }
    } catch (error) {
      if (signal.aborted) return;
      if (ticket && activeId.value === ticket.call.id) {
        closeMedia();
        void callApi
          .respond(selected, ticket.call, 'leave', signal)
          .then(apply)
          .catch(() => refresh());
      } else if (!ticket) {
        void refresh();
      }
      toast.show(failure(error), 'error');
    } finally {
      if (!signal.aborted) busy.value = false;
    }
  }

  function start(roomId: string, kind: CallKind) {
    if (!enabled.value || !canUse(kind)) return;
    return connect((selected, key, signal) => callApi.start(selected, roomId, kind, key, signal));
  }

  function join(call: ChatCall) {
    if (!enabled.value || !canUse(call.kind)) return;
    return connect((selected, key, signal) => callApi.join(selected, call, key, signal));
  }

  async function respond(action: CallResponse, call = visible.value) {
    const selected = scope.value;
    if (!selected || !call || (busy.value && action === 'decline')) return;
    const signal = controller.signal;
    busy.value = true;
    if (call.id === activeId.value) closeMedia();
    remove(call.id);
    try {
      const updated = await callApi.respond(selected, call, action, signal);
      if (!signal.aborted) apply(updated);
    } catch (error) {
      if (!signal.aborted) {
        toast.show(failure(error), 'error');
        void refresh();
      }
    } finally {
      if (!signal.aborted) busy.value = false;
    }
  }

  function expire(id: string) {
    const call = items.value.find((item) => item.id === id);
    if (!call || call.myStatus !== 'invited') return;
    if (call.state === 'active') apply({ ...call, expired: true });
    else remove(id);
  }

  async function control(operation: (session: MediaProvider) => Promise<void>) {
    const session = provider.value;
    if (mediaBusy.value || !session) return;
    mediaBusy.value = true;
    try {
      await operation(session);
    } catch {
      if (provider.value === session) toast.show(chatT('callDeviceFailure'), 'error');
    } finally {
      if (provider.value === session) mediaBusy.value = false;
    }
  }

  function toggle(source: CallSource) {
    if (source === 'camera' && !canUse('video')) return;
    const active = media.value?.tracks.some(
      (track) => track.local && !track.muted && track.source === source,
    );
    return control((session) => session.setEnabled(source, !active));
  }

  function switchDevice(kind: MediaDeviceKind, id: string) {
    if (kind === 'videoinput' && !canUse('video')) return;
    return control((session) => session.switchDevice(kind, id));
  }

  function enablePlayback() {
    return control((session) => session.startAudio());
  }

  onScopeDispose(() => setScope(null, epoch));
  return {
    scope,
    items,
    enabled,
    canUse,
    busy,
    mediaBusy,
    current,
    incoming,
    visible,
    provider,
    media,
    minimized,
    setScope,
    refresh,
    start,
    join,
    respond,
    expire,
    toggle,
    switchDevice,
    enablePlayback,
  };
});
