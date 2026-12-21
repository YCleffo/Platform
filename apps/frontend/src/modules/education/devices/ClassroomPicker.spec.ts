import { flushPromises, mount } from '@vue/test-utils';
import { reactive } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import ClassroomPicker from './ClassroomPicker.vue';
import { deviceApi } from './api';

const workspace = reactive({ organizationId: 'school', revision: 1 });
vi.mock('../workspace', () => ({ useEducationWorkspace: () => workspace }));
vi.mock('./api', () => ({ deviceApi: { classrooms: vi.fn() } }));

function page(id: string, offset = 0, nextOffset: number | null = null) {
  return {
    items: [{ id, name: 'Room ' + id, createdAt: '2026-03-08T10:00:00Z' }],
    offset,
    nextOffset,
    limit: 50,
  };
}

function mountPicker() {
  return mount(ClassroomPicker, {
    global: { plugins: [i18n] },
    props: { id: 'classrooms', emptyLabel: 'All rooms', modelValue: { id: '7', name: 'Room 7' } },
  });
}

beforeEach(() => {
  vi.useFakeTimers();
  workspace.organizationId = 'school';
});
afterEach(() => {
  vi.useRealTimers();
  vi.resetAllMocks();
});

describe('device classroom selection', () => {
  it('commits the chosen room on mobile after releasing menu history', async () => {
    vi.useRealTimers();
    vi.stubGlobal('innerWidth', 393);
    const original = window.history.state;
    const back = vi.spyOn(window.history, 'back').mockImplementation(() => {});
    vi.mocked(deviceApi.classrooms).mockResolvedValueOnce(page('9'));
    const wrapper = mount(ClassroomPicker, {
      attachTo: document.body,
      global: { plugins: [i18n] },
      props: { id: 'classroom-mobile', emptyLabel: 'All rooms', modelValue: null },
    });
    try {
      await wrapper.get('button[aria-expanded]').trigger('click');
      await flushPromises();
      expect(window.history.state.appMenu).toBe('classroom-mobile-menu');
      const room = document.querySelector<HTMLButtonElement>(
        '#classroom-mobile-menu [data-menu-id="9"]',
      )!;
      room.click();
      await flushPromises();
      expect(back).toHaveBeenCalledOnce();
      expect(wrapper.emitted('update:modelValue')).toBeUndefined();
      window.history.replaceState(original, '');
      window.dispatchEvent(new PopStateEvent('popstate', { state: original }));
      await flushPromises();
      expect(wrapper.emitted('update:modelValue')).toEqual([[{ id: '9', name: 'Room 9' }]]);
      expect(wrapper.get('button[aria-expanded]').attributes('aria-expanded')).toBe('false');
    } finally {
      wrapper.unmount();
      back.mockRestore();
      window.history.replaceState(original, '');
      vi.unstubAllGlobals();
    }
  });

  it('only loads open pages and retains a selection outside the first page', async () => {
    const classrooms = vi
      .mocked(deviceApi.classrooms)
      .mockResolvedValueOnce(page('1', 0, 50))
      .mockResolvedValueOnce(page('2', 50))
      .mockResolvedValueOnce(page('20', 0, 50))
      .mockResolvedValueOnce(page('21', 50));
    const wrapper = mountPicker();
    try {
      await flushPromises();
      expect(classrooms).not.toHaveBeenCalled();
      expect(wrapper.text()).toContain('Room 7');
      const dropdown = wrapper.getComponent(AppDropdown);
      dropdown.vm.$emit('update:open', true);
      await flushPromises();
      expect(classrooms).toHaveBeenCalledExactlyOnceWith('school', expect.any(AbortSignal), 0, '');
      expect(dropdown.props()).toMatchObject({ searchable: 'remote', searchMaxLength: 80 });
      dropdown.vm.$emit('more');
      dropdown.vm.$emit('more');
      await flushPromises();
      expect(classrooms).toHaveBeenCalledTimes(2);
      expect(dropdown.props()).toMatchObject({
        options: ['', '1', '2'].map((value) => ({ value })),
      });
      expect(dropdown.props()).toMatchObject({ more: undefined });
      dropdown.vm.$emit('search', 'X');
      dropdown.vm.$emit('search', ' 2 ');
      await vi.advanceTimersByTimeAsync(250);
      expect(classrooms).toHaveBeenCalledTimes(3);
      expect(classrooms).toHaveBeenLastCalledWith('school', expect.any(AbortSignal), 0, '2');
      dropdown.vm.$emit('more');
      await flushPromises();
      expect(classrooms).toHaveBeenLastCalledWith('school', expect.any(AbortSignal), 50, '2');
      expect(dropdown.props()).toMatchObject({ options: ['20', '21'].map((value) => ({ value })) });
      dropdown.vm.$emit('update:modelValue', '21');
      const selection = { id: '21', name: 'Room 21' };
      expect(wrapper.emitted('update:modelValue')).toEqual([[selection]]);
      await wrapper.setProps({ modelValue: selection });
      dropdown.vm.$emit('update:open', false);
      await flushPromises();
      expect(wrapper.text()).toContain('Room 21');
      expect(classrooms).toHaveBeenCalledTimes(4);
    } finally {
      wrapper.unmount();
    }
  });

  it('retries the failed page and discards late results after a school switch', async () => {
    let finish!: (value: ReturnType<typeof page>) => void;
    const pending = new Promise<ReturnType<typeof page>>((resolve) => {
      finish = resolve;
    });
    const classrooms = vi
      .mocked(deviceApi.classrooms)
      .mockResolvedValueOnce(page('1', 0, 50))
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce(page('2', 50))
      .mockReturnValueOnce(pending)
      .mockResolvedValueOnce(page('new'));
    const wrapper = mountPicker();
    try {
      const dropdown = wrapper.getComponent(AppDropdown);
      dropdown.vm.$emit('update:open', true);
      await flushPromises();
      dropdown.vm.$emit('more');
      await flushPromises();
      expect(dropdown.props()).toMatchObject({
        more: { description: expect.stringMatching(/\S/) },
      });
      dropdown.vm.$emit('more');
      await flushPromises();
      expect(classrooms.mock.calls.map((args) => args[2])).toEqual([0, 50, 50]);
      expect(dropdown.props()).toMatchObject({
        options: ['', '1', '2'].map((value) => ({ value })),
      });
      dropdown.vm.$emit('search', 'old');
      await vi.advanceTimersByTimeAsync(250);
      const signal = classrooms.mock.calls.at(-1)?.[1];
      workspace.organizationId = 'other';
      await flushPromises();
      expect(signal?.aborted).toBe(true);
      expect(wrapper.emitted('update:modelValue')).toEqual([[null]]);
      await wrapper.setProps({ modelValue: null });
      finish(page('stale'));
      await flushPromises();
      const other = wrapper.getComponent(AppDropdown);
      expect(other.props()).toMatchObject({ open: false });
      expect(other.props()).toMatchObject({ options: [{ value: '', label: 'All rooms' }] });
      other.vm.$emit('update:open', true);
      await flushPromises();
      expect(classrooms).toHaveBeenLastCalledWith('other', expect.any(AbortSignal), 0, '');
      expect(other.props()).toMatchObject({ options: ['', 'new'].map((value) => ({ value })) });
    } finally {
      wrapper.unmount();
    }
  });
});
