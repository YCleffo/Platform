import { nextTick, ref } from 'vue';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import EntityPicker from './EntityPicker.vue';

const allowed = ref(false);
vi.mock('@/core/admin/adminAuthStore', () => ({
  useAdminAuthStore: () => ({
    can: (permission: string) => allowed.value && permission === 'core.accounts.read',
  }),
}));
vi.mock('@/shared/api/core/adminHttp', () => ({ coreAdminHttp: { get: vi.fn() } }));

const get = vi.mocked(coreAdminHttp.get);
function mountActor() {
  return shallowMount(EntityPicker, {
    global: { plugins: [i18n] },
    props: {
      modelValue: '',
      field: { name: 'actorAccountId', kind: 'entity', source: 'accounts', optional: true },
    },
  });
}

afterEach(() => {
  allowed.value = false;
  get.mockReset();
  vi.useRealTimers();
});

describe('account lookup', () => {
  it('avoids the directory without read permission and cancels a request when access is lost', async () => {
    get.mockReturnValue(new Promise(() => {}));
    const wrapper = mountActor();
    try {
      expect(get).not.toHaveBeenCalled();
      expect(wrapper.findComponent({ name: 'AppInput' }).exists()).toBe(true);
      allowed.value = true;
      await nextTick();
      expect(get).toHaveBeenCalledTimes(1);
      const signal = get.mock.calls[0]?.[1];
      allowed.value = false;
      await nextTick();
      expect(signal?.aborted).toBe(true);
      expect(wrapper.findComponent({ name: 'AppDropdown' }).exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('ignores stale pages and retries only the failed page in the current query', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    allowed.value = true;
    let resolveFirst!: (data: unknown) => void;
    get
      .mockReturnValueOnce(
        new Promise((resolve) => {
          resolveFirst = resolve;
        }),
      )
      .mockResolvedValueOnce({ items: [{ id: 'a', label: 'A' }], pagination: { total: 2 } })
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce({ items: [{ id: 'b', label: 'B' }], pagination: { total: 2 } });
    const wrapper = mountActor();
    try {
      const picker = wrapper.getComponent({ name: 'AppDropdown' });
      picker.vm.$emit('search', 'old');
      picker.vm.$emit('search', 'new & current');
      await vi.advanceTimersByTimeAsync(250);
      await flushPromises();
      expect(get).toHaveBeenCalledTimes(2);
      expect(get.mock.calls[0]?.[1]?.aborted).toBe(true);
      expect(get.mock.calls[1]?.[0]).toBe('/core/accounts?limit=100&offset=0&q=new+%26+current');
      resolveFirst({ items: [{ id: 'stale' }], total: 1 });
      await flushPromises();
      picker.vm.$emit('more');
      await flushPromises();
      expect(picker.props('options')).toMatchObject([{ value: 'a' }]);
      expect(picker.props('more')).toMatchObject({ label: i18n.global.t('common.retry') });
      picker.vm.$emit('more');
      await flushPromises();
      expect(get.mock.calls[3]?.[0]).toBe('/core/accounts?limit=100&offset=1&q=new+%26+current');
      expect(picker.props('options')).toMatchObject([{ value: 'a' }, { value: 'b' }]);
      expect(picker.props('more')).toBeUndefined();
    } finally {
      wrapper.unmount();
    }
  });
});
