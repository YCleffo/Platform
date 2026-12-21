import { mount } from '@vue/test-utils';
import { defineComponent, effectScope, h, nextTick, reactive } from 'vue';
import { createMemoryHistory, createRouter, RouterView, useRoute } from 'vue-router';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { ApiResponseError, RequestAbortedError } from '@/shared/api/errors';
import { deviceApi } from './devices/api';
import { useClassrooms } from './devices/useClassrooms';
import { useDeviceList } from './devices/useDeviceList';
import { useEducationMutation, useEducationResource } from './resources';

const state = vi.hoisted(() => ({ workspace: undefined as unknown }));
vi.mock('./workspace', () => ({ useEducationWorkspace: () => state.workspace }));
vi.mock('./i18n', () => ({ useEducationI18n: () => ({ t: (key: string) => key }) }));
function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((accept) => {
    resolve = accept;
  });
  return { promise, resolve };
}

describe('Education asynchronous scope', () => {
  beforeEach(() => {
    state.workspace = reactive({
      organizationId: 'first',
      revision: 0,
      reset: vi.fn(),
      error: null,
    });
  });
  it('loads lesson tabs sharing one view and never requests the id of a different page', async () => {
    const calls: string[] = [];
    const lesson = defineComponent({
      props: { mode: { type: String, default: 'detail' } },
      setup(props) {
        const route = useRoute();
        useEducationResource(
          async () => calls.push(`${route.params.id}:${props.mode}`),
          [() => route.params.id, () => props.mode],
        );
        return () => h('div');
      },
    });
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/lessons/:id', component: lesson },
        { path: '/lessons/:id/materials', component: lesson, props: { mode: 'materials' } },
        { path: '/lessons/:id/participants', component: lesson, props: { mode: 'participants' } },
        { path: '/groups/:id', component: { render: () => h('div') } },
      ],
    });
    await router.push('/lessons/one');
    const wrapper = mount(RouterView, { global: { plugins: [router] } });
    try {
      await router.push('/lessons/one/materials');
      await router.push('/lessons/one/participants');
      await router.push('/lessons/one');
      await router.push('/groups/two');
      expect(calls).toEqual(['one:detail', 'one:materials', 'one:participants', 'one:detail']);
    } finally {
      wrapper.unmount();
    }
  });
  it('discards a late response from the previous organization even if transport ignores abort', async () => {
    const first = deferred<string>();
    const second = deferred<string>();
    const signals: AbortSignal[] = [];
    const scope = effectScope();
    const resource = scope.run(() =>
      useEducationResource((org, signal) => {
        signals.push(signal);
        return org === 'first' ? first.promise : second.promise;
      }),
    )!;
    const workspace = state.workspace as { organizationId: string; revision: number };
    workspace.organizationId = 'second';
    workspace.revision++;
    await nextTick();
    second.resolve('second data');
    await second.promise;
    await nextTick();
    first.resolve('private first data');
    await first.promise;
    await nextTick();
    expect(signals[0]!.aborted).toBe(true);
    expect(resource.data.value).toBe('second data');
    scope.stop();
    expect(signals[1]!.aborted).toBe(true);
  });
  it('keeps the last successful data visible during refresh and clears it synchronously on logout', async () => {
    const pending = deferred<string>();
    let calls = 0;
    const scope = effectScope();
    const resource = scope.run(() =>
      useEducationResource(async () => (++calls === 1 ? 'visible' : pending.promise)),
    )!;
    await nextTick();
    await nextTick();
    expect(resource.data.value).toBe('visible');
    const refreshing = resource.refresh();
    expect(resource.loading.value).toBe(true);
    expect(resource.data.value).toBe('visible');
    coreAdminSession.clear();
    expect(resource.data.value).toBeNull();
    pending.resolve('late secret');
    await refreshing;
    expect(resource.data.value).toBeNull();
    scope.stop();
  });
  it('retries a still-current screen read after a write aborts the shared request', async () => {
    const scope = effectScope();
    const load = vi
      .fn()
      .mockRejectedValueOnce(new RequestAbortedError())
      .mockResolvedValueOnce('server read after write');
    const resource = scope.run(() => useEducationResource(load))!;
    await vi.waitFor(() => expect(resource.data.value).toBe('server read after write'));
    expect(load).toHaveBeenCalledTimes(2);
    expect(resource.error.value).toBeNull();
    scope.stop();
  });
  it('requests the first device page once when debounced search or filters change', async () => {
    vi.useFakeTimers();
    const list = vi.spyOn(deviceApi, 'devices').mockImplementation(async (_org, offset = 0) => ({
      items: [],
      limit: 50,
      offset,
      nextOffset: null,
    }));
    const scope = effectScope();
    try {
      const devices = scope.run(useDeviceList)!;
      devices.offset.value = 50;
      await nextTick();
      list.mockClear();

      devices.searchQuery.value = 'Computer';
      devices.searchQuery.value = 'Computer 17';
      await vi.advanceTimersByTimeAsync(299);
      expect(list).not.toHaveBeenCalled();
      await vi.advanceTimersByTimeAsync(1);
      expect(list).toHaveBeenCalledExactlyOnceWith(
        'first',
        0,
        undefined,
        undefined,
        'Computer 17',
        expect.any(AbortSignal),
      );

      devices.offset.value = 50;
      await nextTick();
      list.mockClear();
      devices.selectedStatus.value = 'ONLINE';
      await nextTick();
      expect(list).toHaveBeenCalledExactlyOnceWith(
        'first',
        0,
        undefined,
        'ONLINE',
        'Computer 17',
        expect.any(AbortSignal),
      );

      list.mockClear();
      devices.searchQuery.value = 'Computer 20';
      devices.resetFilters();
      await vi.runAllTimersAsync();
      expect(list).toHaveBeenCalledExactlyOnceWith(
        'first',
        0,
        undefined,
        undefined,
        undefined,
        expect.any(AbortSignal),
      );
    } finally {
      scope.stop();
      list.mockRestore();
      vi.useRealTimers();
    }
  });
  it('does not accept mutation results after the organization changes', async () => {
    const pending = deferred<string>();
    const accept = vi.fn();
    const scope = effectScope();
    const mutation = scope.run(useEducationMutation)!;
    const running = mutation.run(() => pending.promise, accept);
    (state.workspace as { revision: number }).revision++;
    pending.resolve('saved elsewhere');
    await running;
    expect(accept).not.toHaveBeenCalled();
    scope.stop();
  });
  it('requests only the first classroom page when a filter changes on a later page', async () => {
    const list = vi
      .spyOn(deviceApi, 'classrooms')
      .mockImplementation(async (_org, _signal, offset = 0) => ({
        items: [],
        limit: 50,
        offset,
        nextOffset: null,
      }));
    const scope = effectScope();
    try {
      const classrooms = scope.run(useClassrooms)!;
      await nextTick();
      expect(list).not.toHaveBeenCalled();
      classrooms.open.value = true;
      await nextTick();
      expect(list).toHaveBeenCalledExactlyOnceWith('first', expect.any(AbortSignal), 0, '', false);
      classrooms.offset.value = 50;
      await nextTick();
      list.mockClear();

      classrooms.search.value = 'Physics';
      classrooms.showArchived.value = true;
      await nextTick();

      expect(list).toHaveBeenCalledExactlyOnceWith(
        'first',
        expect.any(AbortSignal),
        0,
        'Physics',
        true,
      );
    } finally {
      scope.stop();
      list.mockRestore();
    }
  });
  it('blocks duplicate submission when the write response cannot confirm its outcome', async () => {
    const scope = effectScope();
    const mutation = scope.run(useEducationMutation)!;
    const action = vi.fn().mockRejectedValue(new ApiResponseError('/education/groups'));
    await mutation.run(action, vi.fn());
    await mutation.run(action, vi.fn());
    expect(action).toHaveBeenCalledTimes(1);
    expect(mutation.uncertain.value).toBe(true);
    scope.stop();
  });
});
