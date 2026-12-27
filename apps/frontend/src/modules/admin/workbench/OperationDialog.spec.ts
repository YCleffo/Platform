import { flushPromises, shallowMount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { coreOperations } from './catalog';
import OperationDialog from './OperationDialog.vue';
import RecordDetailsDialog from './RecordDetailsDialog.vue';

vi.mock('@/shared/api/core/adminHttp', () => ({ coreAdminHttp: { get: vi.fn() } }));

describe('erasure preflight', () => {
  it.each([
    { blockers: ['device.student.session_closed', 'chat.room.sole_owner'] },
    { blockers: [] },
    { blockers: ['unsafe text or account identifier'] },
    { blockers: null },
  ])(
    'displays only translated reasons and leaves execution separate for %j',
    async ({ blockers }) => {
      const id = '433dd94d-f637-44f0-8100-8d493cca3f6e';
      const get = vi.mocked(coreAdminHttp.get).mockResolvedValueOnce({ blockers });
      const wrapper = shallowMount(OperationDialog, {
        global: { plugins: [i18n] },
        props: {
          modelValue: false,
          row: { id },
          operation: coreOperations.find((op) => op.key === 'erasure.preflight')!,
        },
      });
      try {
        await wrapper.setProps({ modelValue: true });
        wrapper.getComponent(AppFormDialog).vm.$emit('submit');
        await flushPromises();
        expect(get).toHaveBeenCalledExactlyOnceWith(
          '/core/privacy/erasure-cases/' + id + '/preflight',
          expect.any(AbortSignal),
        );
        expect(wrapper.emitted('done')).toBeUndefined();
        const result = wrapper.getComponent(RecordDetailsDialog);
        const t = i18n.global.t;
        if (!blockers || blockers[0]?.startsWith('unsafe')) {
          expect(result.props('modelValue')).toBe(false);
          expect(wrapper.getComponent(AppFormDialog).props('actionError')).toBeTruthy();
        } else {
          expect(result.props('data')).toEqual([
            t('workbench.preflightScope'),
            ...(blockers.length
              ? [
                  t('workbench.blockers.device_student_session_closed'),
                  t('workbench.blockers.chat_room_sole_owner'),
                ]
              : [t('workbench.noSharedBlockers')]),
          ]);
        }
      } finally {
        wrapper.unmount();
        get.mockReset();
      }
    },
  );
});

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
