import { flushPromises, shallowMount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { coreOperations } from './catalog';
import OperationDialog from './OperationDialog.vue';

vi.mock('@/shared/api/core/adminHttp', () => ({ coreAdminHttp: { get: vi.fn() } }));

describe('organization membership result pages', () => {
  it('requests the selected page and cancels outstanding reads when the dialog closes', async () => {
    const id = '433dd94d-f637-44f0-8100-8d493cca3f6e';
    const path = '/core/organizations/' + id + '/members';
    const get = vi.mocked(coreAdminHttp.get);
    get
      .mockResolvedValueOnce({
        items: [{ id: 'first' }],
        pagination: { limit: 50, offset: 0, total: 1001 },
      })
      .mockResolvedValueOnce({
        items: [{ id: 'last' }],
        pagination: { limit: 50, offset: 1000, total: 1001 },
      })
      .mockReturnValueOnce(new Promise(() => {}));
    const wrapper = shallowMount(OperationDialog, {
      global: {
        plugins: [i18n],
        stubs: {
          RecordDetailsDialog: {
            name: 'RecordDetailsDialog',
            template: '<section><slot name="notice" /></section>',
          },
        },
      },
      props: {
        modelValue: true,
        row: { id },
        operation: coreOperations.find((op) => op.key === 'organization.members')!,
      },
    });
    try {
      wrapper.getComponent(AppFormDialog).vm.$emit('submit');
      await flushPromises();
      expect(get.mock.calls[0]?.[0]).toBe(path + '?limit=50&offset=0');
      const pager = wrapper.getComponent(AppPagination);
      expect(pager.props('total')).toBe(1001);
      pager.vm.$emit('update:offset', 1000);
      await flushPromises();
      expect(get.mock.calls[1]?.[0]).toBe(path + '?limit=50&offset=1000');
      expect(pager.props('offset')).toBe(1000);
      pager.vm.$emit('update:offset', 950);
      await flushPromises();
      wrapper.getComponent({ name: 'RecordDetailsDialog' }).vm.$emit('update:modelValue', false);
      expect(get.mock.calls[2]?.[1]?.aborted).toBe(true);
    } finally {
      wrapper.unmount();
      get.mockReset();
    }
  });
});
