import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia, setActivePinia } from 'pinia';
import { effectScope, nextTick, ref, shallowRef } from 'vue';
import { realtimeClient, type RealtimeEventEnvelope } from '@/shared/realtime/realtimeClient';
import { educationApi } from '../api';
import { useEducationWorkspace } from '../workspace';
import type { Device, DeviceDetail } from './api';
import { useDeviceRealtime } from './useDeviceRealtime';

describe('device updates', () => {
  let scope: ReturnType<typeof effectScope>;
  let pinia: ReturnType<typeof createPinia>;

  beforeEach(() => {
    vi.useFakeTimers();
    pinia = createPinia();
    setActivePinia(pinia);
    scope = effectScope();
    vi.spyOn(educationApi, 'header').mockResolvedValue({
      displayName: null,
      avatarFileId: null,
      personId: 'owner',
      date: '2026-03-08',
      now: new Date().toISOString(),
      greeting: 'afternoon',
      locale: 'en-US',
      timezone: 'UTC',
    });
    vi.spyOn(realtimeClient, 'getConnectionStatus').mockReturnValue('connected');
  });

  afterEach(() => {
    scope.stop();
    disposePinia(pinia);
    vi.restoreAllMocks();
    vi.useRealTimers();
  });

  function mountDevices() {
    const off = vi.fn();
    const subscribe = vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(off);
    const status = vi.spyOn(realtimeClient, 'onStatusChange').mockReturnValue(vi.fn());
    const workspace = useEducationWorkspace();
    workspace.context = {
      personId: 'owner',
      displayName: null,
      locale: 'en-US',
      timezone: 'UTC',
      organizations: ['school', 'other'].map((id) => ({ id, name: id, teacher: true })),
    };
    workspace.organizationId = 'school';
    const options = {
      detailId: ref(''),
      detail: shallowRef<DeviceDetail | null>(null),
      devices: shallowRef<Device[]>([]),
      statusFilter: ref(''),
      detailLoading: ref(false),
      loading: ref(false),
      blocked: ref(false),
      loadDetail: vi.fn(async (): Promise<void> => {}),
      refresh: vi.fn(async (): Promise<void> => {}),
    };
    scope.run(() => useDeviceRealtime(options));
    const receive = subscribe.mock.lastCall![1];
    let seq = 0;
    function event(
      deviceId = 'pc',
      eventType = 'classroom.device.updated',
      organizationId = 'school',
    ): RealtimeEventEnvelope {
      return {
        seq: ++seq,
        eventId: String(seq),
        organizationId,
        channel: 'user:owner',
        eventType,
        aggregateType: 'device',
        aggregateId: deviceId,
        actorAccountId: null,
        actorPersonId: null,
        targetPersonIds: ['owner'],
        createdAt: new Date().toISOString(),
        payload: { deviceId },
      };
    }
    const emit = (...args: Parameters<typeof event>) => receive(event(...args));
    return { options, workspace, emit, event, off, subscribe, status: status.mock.lastCall![0] };
  }

  it('coalesces updates, queues one more read during a request and protects open forms', async () => {
    const { options, emit } = mountDevices();
    let done!: () => void;
    options.refresh.mockImplementationOnce(
      () =>
        new Promise<void>((resolve) => {
          done = resolve;
        }),
    );
    emit('pc', 'classroom.device.updated', 'other');
    emit('pc', 'chat.room.updated');
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).not.toHaveBeenCalled();
    options.blocked.value = true;
    emit();
    emit('pc', 'classroom.session.updated');
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).not.toHaveBeenCalled();
    options.blocked.value = false;
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).toHaveBeenCalledOnce();
    emit();
    emit('second');
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).toHaveBeenCalledOnce();
    done();
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).toHaveBeenCalledTimes(2);
  });

  it('updates only the selected machine, then refreshes its list when the detail closes', async () => {
    const { options, emit } = mountDevices();
    options.detailId.value = 'pc';
    emit('other');
    await vi.advanceTimersByTimeAsync(500);
    expect(options.loadDetail).not.toHaveBeenCalled();
    expect(options.refresh).not.toHaveBeenCalled();
    options.detailLoading.value = true;
    emit('pc', 'classroom.session.updated');
    await vi.advanceTimersByTimeAsync(500);
    expect(options.loadDetail).not.toHaveBeenCalled();
    options.detailLoading.value = false;
    await vi.advanceTimersByTimeAsync(500);
    expect(options.loadDetail).toHaveBeenCalledOnce();
    options.detailId.value = '';
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).toHaveBeenCalledOnce();
  });

  it('checks availability at the heartbeat deadline and falls back only while disconnected', async () => {
    const { options, status } = mountDevices();
    status('connected', 'school');
    await vi.advanceTimersByTimeAsync(100_000);
    expect(options.refresh).not.toHaveBeenCalled();
    options.devices.value = [
      {
        id: 'pc',
        name: 'Lab',
        number: '1',
        classroomId: null,
        classroomName: null,
        status: 'AVAILABLE',
        enrollmentState: 'confirmed',
        lastSeenAt: new Date().toISOString(),
        createdAt: new Date().toISOString(),
      },
    ];
    await nextTick();
    await vi.advanceTimersByTimeAsync(89_000);
    expect(options.refresh).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(2_000);
    expect(options.refresh).toHaveBeenCalledOnce();
    options.devices.value = [];
    vi.mocked(realtimeClient.getConnectionStatus).mockReturnValue('disconnected');
    status('disconnected', 'school');
    await vi.advanceTimersByTimeAsync(30_000);
    expect(options.refresh).toHaveBeenCalledTimes(2);
    vi.mocked(realtimeClient.getConnectionStatus).mockReturnValue('connected');
    status('connected', 'school');
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).toHaveBeenCalledTimes(3);
  });

  it('discards queued work from a former organization and stops everything on unmount', async () => {
    const { options, workspace, emit, off, subscribe, event } = mountDevices();
    emit();
    workspace.organizationId = 'other';
    expect(off).toHaveBeenCalledOnce();
    emit();
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).not.toHaveBeenCalled();
    subscribe.mock.lastCall![1](event('other-device', 'classroom.device.updated', 'other'));
    await vi.advanceTimersByTimeAsync(500);
    expect(options.refresh).toHaveBeenCalledOnce();
    subscribe.mock.lastCall![1](event('other-device', 'classroom.device.updated', 'other'));
    scope.stop();
    expect(off).toHaveBeenCalledTimes(2);
    vi.mocked(realtimeClient.getConnectionStatus).mockReturnValue('disconnected');
    await vi.advanceTimersByTimeAsync(100_000);
    expect(options.refresh).toHaveBeenCalledOnce();
  });
});
