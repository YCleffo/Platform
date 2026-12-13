import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, ref } from 'vue';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { createPinia } from 'pinia';
import en from '@/shared/i18n/messages/en';
import { coreConfiguration } from '@/shared/api/core/configuration';
import { useResourceBulkActions } from './useResourceBulkActions';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiError } from '@/shared/api/errors';
import { decodeBulkPolicy, enabledBulkKeys, runBulkAction } from './bulkActions';
import { coreOperations, coreResources } from './catalog';

vi.mock('@/shared/api/core/adminHttp', () => ({ coreAdminHttp: { request: vi.fn() } }));

const resource = coreResources.find(({ key }) => key === 'accounts')!;
const action = coreOperations.find(({ key }) => key === 'account.disable')!;
const ids = [1, 2, 3, 4].map((n) => `01900000-0000-7000-8000-${String(n).padStart(12, '0')}`);

beforeEach(() => {
  vi.resetAllMocks();
});

describe('Core bulk actions', () => {
  it('invalidates an open confirmation when a different row replaces the selection', async () => {
    const policy = vi.spyOn(coreConfiguration, 'publicSettings').mockResolvedValue({});
    const reload = vi.fn(async () => {});
    const wrapper = mount(
      defineComponent({
        setup: () =>
          useResourceBulkActions({
            config: () => resource,
            shown: ref(ids.map((id) => ({ id, status: 'active' }))),
            rowKey: (row) => String(row.id),
            operation: (key) => coreOperations.find((op) => op.key === key),
            epoch: ref(1),
            canRead: ref(true),
            blocked: () => false,
            reload,
          }),
        render: () => null,
      }),
      {
        global: {
          plugins: [createPinia(), createI18n({ legacy: false, locale: 'en', messages: { en } })],
        },
      },
    );
    try {
      const table = wrapper.vm;
      await table.setSelectionMode(true);
      table.selectedRowKeys = [ids[0]!];
      await table.chooseBulk(action.key);
      expect(table.bulkOpen).toBe(true);
      table.selectedRowKeys = [ids[1]!];
      await table.applyBulk();
      await nextTick();
      expect(table.bulkOpen).toBe(false);
      expect(coreAdminHttp.request).not.toHaveBeenCalled();
      await table.chooseBulk(action.key);
      await table.applyBulk();
      expect(coreAdminHttp.request).toHaveBeenCalledExactlyOnceWith(
        `/core/accounts/${ids[1]}/disable`,
        expect.any(Object),
      );
      expect(reload).toHaveBeenCalledOnce();
    } finally {
      wrapper.unmount();
      policy.mockRestore();
    }
  });
  it('accepts only actions declared for the table and supports disabling the whole menu', () => {
    expect(enabledBulkKeys(resource, decodeBulkPolicy(undefined))).toContain('account.disable');
    expect(enabledBulkKeys(resource, decodeBulkPolicy(undefined))).not.toContain('account.archive');
    expect(
      enabledBulkKeys(resource, decodeBulkPolicy({ accounts: ['role.assign', 'account.enable'] })),
    ).toEqual(['account.enable']);
    expect(enabledBulkKeys(resource, decodeBulkPolicy({ accounts: [] }))).toEqual([]);
    expect(() => decodeBulkPolicy({ accounts: true })).toThrow(TypeError);
  });

  it('reports per-record denials and stops after an uncertain write without replaying it', async () => {
    vi.mocked(coreAdminHttp.request)
      .mockRejectedValueOnce(new ApiError(403, 'forbidden', 'Denied'))
      .mockResolvedValueOnce({})
      .mockRejectedValueOnce(new Error('lost response'));
    const result = await runBulkAction(action, ids, new AbortController().signal, () => true);
    expect(result.map(({ status }) => status)).toEqual([
      'rejected',
      'applied',
      'unknown',
      'skipped',
    ]);
    expect(coreAdminHttp.request).toHaveBeenCalledTimes(3);
    expect(coreAdminHttp.request).toHaveBeenCalledWith(
      `/core/accounts/${ids[0]}/disable`,
      expect.objectContaining({
        method: 'POST',
        retryTransient: false,
      }),
    );
  });
});
