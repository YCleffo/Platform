import { createPinia, setActivePinia } from 'pinia';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, NetworkError } from '@/shared/api/errors';
import type { RealtimeEventEnvelope } from '@/shared/realtime/realtimeClient';
import type { CallList, CallTicket, ChatCall } from './callApi';
import type { MediaProvider, MediaView } from './MediaProvider';
import { useCalls } from './useCalls';
import CallActions from './CallActions.vue';

const { api, realtime, load } = vi.hoisted(() => ({
  api: { list: vi.fn(), get: vi.fn(), start: vi.fn(), join: vi.fn(), respond: vi.fn() },
  realtime: vi.fn(),
  load: vi.fn(),
}));
vi.mock('./callApi', () => ({ callApi: api }));
vi.mock('./MediaProvider', () => ({ loadMediaProvider: load }));
vi.mock('@/shared/realtime/userChannel', () => ({ subscribeUserEvents: realtime }));

const scope = { organizationId: 'org', personId: 'me' };
const invite: ChatCall = {
  id: 'call',
  roomId: 'room',
  roomTitle: null,
  contextType: null,
  contextId: null,
  group: false,
  kind: 'video',
  state: 'ringing',
  revision: 2,
  initiatorId: 'peer',
  createdAt: '2026-12-26T08:30:00Z',
  ringUntil: '2026-12-26T08:30:45Z',
  expired: false,
  connectedAt: null,
  endedAt: null,
  endReason: null,
  myStatus: 'invited',
  muted: false,
  canEnd: false,
  participants: [
    { personId: 'me', name: 'Me', status: 'invited', mediaId: null },
    { personId: 'peer', name: 'Peer', status: 'joined', mediaId: 'remote' },
  ],
};
const joined: ChatCall = {
  ...invite,
  state: 'active',
  revision: 3,
  myStatus: 'joined',
  connectedAt: invite.createdAt,
  participants: [
    { ...invite.participants[0]!, status: 'joined', mediaId: 'local' },
    invite.participants[1]!,
  ],
};
const ended: ChatCall = {
  ...joined,
  state: 'ended',
  revision: 4,
  myStatus: 'left',
  endReason: 'hangup',
};
const ticket: CallTicket = {
  call: joined,
  media: { provider: 'test', endpoint: '/test', token: 'ephemeral' },
};
const connected: MediaView = {
  status: 'connected',
  devices: [],
  tracks: [],
  speakers: [],
  screenSupported: true,
  playbackBlocked: false,
};
function event(revision: number): RealtimeEventEnvelope {
  return {
    seq: revision,
    eventId: 'event-' + revision,
    organizationId: scope.organizationId,
    channel: 'user:' + scope.personId,
    aggregateType: 'chat_call',
    aggregateId: invite.id,
    actorAccountId: null,
    actorPersonId: null,
    targetPersonIds: [scope.personId],
    createdAt: invite.createdAt,
    eventType: 'chat.call.updated',
    payload: { callId: invite.id, roomId: invite.roomId, revision },
  };
}

describe('Calls shared session', () => {
  let calls: ReturnType<typeof useCalls>;
  let provider: MediaProvider;
  let onChange: (view: MediaView) => void;
  let onEvent: (message: RealtimeEventEnvelope) => void;
  let reconnect: () => void;
  let stop: ReturnType<typeof vi.fn>;
  beforeEach(async () => {
    vi.resetAllMocks();
    setActivePinia(createPinia());
    calls = useCalls();
    stop = vi.fn();
    realtime.mockImplementation((_, handle, refresh) => {
      onEvent = handle;
      reconnect = refresh;
      return stop;
    });
    provider = {
      connect: vi.fn(async (_grant, _kind, update) => {
        onChange = update;
        update(connected);
      }),
      disconnect: vi.fn().mockResolvedValue(undefined),
      startAudio: vi.fn(),
      stats: vi.fn(),
      switchDevice: vi.fn(),
      setEnabled: vi.fn(),
    };
    load.mockResolvedValue(provider);
    api.list.mockResolvedValue({ enabled: true, items: [invite] });
    api.join.mockResolvedValue(ticket);
    api.respond.mockResolvedValue(ended);
    calls.setScope(scope, 1, { audio: true, video: true });
    await flushPromises();
  });
  afterEach(() => calls.$dispose());

  it('filters invitations and gates controls and direct actions by the active scope', async () => {
    calls.setScope(scope, 1, { audio: true, video: false });
    await flushPromises();
    expect(calls.incoming).toBeUndefined();
    await calls.start('room', 'video');
    await calls.join(invite);
    expect(api.start).not.toHaveBeenCalled();
    expect(api.join).not.toHaveBeenCalled();
    const wrapper = mount(CallActions, {
      props: { ...scope, room: { id: 'room', memberCount: 2 } },
    });
    try {
      expect(wrapper.find('[data-testid="call-video"]').exists()).toBe(false);
      api.start.mockResolvedValueOnce({ ...ticket, call: { ...joined, kind: 'audio' } });
      await wrapper.get('[data-testid="call-audio"]').trigger('click');
      await flushPromises();
      expect(provider.connect).toHaveBeenCalledOnce();
      await calls.toggle('camera');
      await calls.switchDevice('videoinput', 'device');
      expect(provider.setEnabled).not.toHaveBeenCalled();
      expect(provider.switchDevice).not.toHaveBeenCalled();
      await calls.toggle('screen_share');
      expect(provider.setEnabled).toHaveBeenCalledWith('screen_share', true);
      api.list.mockClear();
      calls.setScope(scope, 1, { audio: false, video: false });
      await flushPromises();
      expect(provider.disconnect).toHaveBeenCalledOnce();
      expect(api.list).not.toHaveBeenCalled();
      expect(wrapper.find('button').exists()).toBe(false);
      expect(calls.scope).toBeNull();
    } finally {
      wrapper.unmount();
    }
  });

  it('allows a video call independently of disabled audio-only calls', async () => {
    calls.setScope(scope, 1, { audio: false, video: true });
    await flushPromises();
    expect(calls.incoming?.id).toBe(invite.id);
    await calls.start('room', 'audio');
    expect(api.start).not.toHaveBeenCalled();
    await calls.join(invite);
    expect(provider.connect).toHaveBeenCalledOnce();
  });

  it('accepts once and reuses the same attempt if the HTTP response is lost', async () => {
    api.join.mockRejectedValueOnce(new NetworkError());
    await Promise.all([calls.join(invite), calls.join(invite)]);
    expect(api.join).toHaveBeenCalledTimes(2);
    expect(api.join.mock.calls[0]![2]).toBe(api.join.mock.calls[1]![2]);
    expect(provider.connect).toHaveBeenCalledOnce();
    expect(calls.current?.id).toBe(invite.id);
    expect(calls.incoming).toBeUndefined();
    await calls.toggle('microphone');
    expect(provider.setEnabled).toHaveBeenCalledWith('microphone', true);
    await calls.switchDevice('audiooutput', 'output');
    expect(provider.switchDevice).toHaveBeenCalledWith('audiooutput', 'output');
    await calls.respond('leave');
    expect(provider.disconnect).toHaveBeenCalledOnce();
    expect(calls.media).toBeUndefined();
  });

  it('keeps the accepted media on a newer signal and ignores replay and stale list responses', async () => {
    let finish!: (value: CallTicket) => void;
    api.join.mockImplementationOnce(
      () =>
        new Promise<CallTicket>((resolve) => {
          finish = resolve;
        }),
    );
    const answer = calls.join(invite);
    api.get.mockResolvedValue({ ...joined, revision: 4, group: true });
    onEvent(event(4));
    await flushPromises();
    finish(ticket);
    await answer;
    expect(calls.current?.revision).toBe(4);
    expect(provider.connect).toHaveBeenCalledOnce();
    onEvent(event(3));
    expect(api.get).toHaveBeenCalledOnce();
    await calls.refresh();
    expect(calls.current?.revision).toBe(4);
    api.get.mockResolvedValue({ ...ended, revision: 5 });
    onEvent(event(5));
    await flushPromises();
    expect(calls.visible).toBeUndefined();
    expect(provider.disconnect).toHaveBeenCalledOnce();
    onChange(connected);
    expect(calls.media).toBeUndefined();
  });

  it('does not re-open media or apply an invite from a previous organization or session', async () => {
    let finish!: (value: CallTicket) => void;
    api.join.mockImplementationOnce(
      () =>
        new Promise<CallTicket>((resolve) => {
          finish = resolve;
        }),
    );
    const answer = calls.join(invite);
    const signal = api.join.mock.calls[0]![3] as AbortSignal;
    let stale!: (value: CallList) => void;
    api.list.mockImplementationOnce(
      () =>
        new Promise<CallList>((resolve) => {
          stale = resolve;
        }),
    );
    const previous = calls.refresh();
    api.list.mockResolvedValue({ enabled: false, items: [] });
    calls.setScope({ ...scope, organizationId: 'next' }, 2, { audio: true, video: true });
    expect(stop).toHaveBeenCalledOnce();
    expect(signal.aborted).toBe(true);
    finish(ticket);
    stale({ enabled: true, items: [invite] });
    await Promise.all([previous, answer]);
    expect(calls.enabled).toBe(false);
    expect(calls.items).toHaveLength(0);
    expect(load).not.toHaveBeenCalled();
  });

  it('handles reconnection and release after a revoked session', async () => {
    await calls.join(invite);
    onChange({ ...connected, status: 'reconnecting' });
    expect(calls.current?.id).toBe(invite.id);
    onChange(connected);
    api.list.mockRejectedValueOnce(new ApiError(403, 'access_denied', 'denied'));
    reconnect();
    await flushPromises();
    expect(calls.enabled).toBe(false);
    expect(calls.visible).toBeUndefined();
    expect(provider.disconnect).toHaveBeenCalledOnce();
  });

  it('closes an expired ringing call and keeps an active group available for a deliberate join', async () => {
    calls.expire(invite.id);
    expect(calls.visible).toBeUndefined();
    api.get.mockResolvedValue({ ...invite, revision: 3, group: true, state: 'active' });
    onEvent(event(3));
    await flushPromises();
    calls.expire(invite.id);
    expect(calls.visible).toBeUndefined();
    expect(calls.items[0]?.expired).toBe(true);
    expect(load).not.toHaveBeenCalled();
  });
});
