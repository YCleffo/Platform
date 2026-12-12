import { beforeEach, describe, expect, it, vi } from 'vitest';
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
