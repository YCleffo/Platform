import { describe, expect, it, vi, beforeEach } from 'vitest';
import { platformAdminApi, isPlatformSuspiciousSession } from './platformAdmin';
import { coreAdminHttp } from './adminHttp';
import { ApiResponseError } from '../errors';

vi.mock('./adminHttp', () => ({
  coreAdminHttp: {
    get: vi.fn(),
    post: vi.fn(),
  },
}));

describe('platformAdminApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('lists suspicious sessions and revokes them', async () => {
    const session = {
      id: 'sess-1',
      accountId: 'acc-1',
      accountEmail: 'user@global.test',
      ipAddress: '198.51.100.42',
      userAgent: 'FixtureBrowser/1.0',
      location: 'Fixture location',
      riskScore: 'high',
      suspiciousReason: 'Fixture reason',
      lastActiveAt: '2026-11-23T00:00:00Z',
      createdAt: '2026-11-23T00:00:00Z',
    };
    vi.mocked(coreAdminHttp.get).mockResolvedValueOnce({ items: [session] });
    await expect(platformAdminApi.listSuspiciousSessions()).resolves.toEqual([session]);
    expect(isPlatformSuspiciousSession(session)).toBe(true);

    await platformAdminApi.revokeSession('sess-1');
    expect(coreAdminHttp.post).toHaveBeenCalledWith('/core/security/sessions/sess-1/revoke');
  });

  it('rejects an invalid suspicious sessions payload instead of showing fallback rows', async () => {
    vi.mocked(coreAdminHttp.get).mockResolvedValueOnce({ items: [{ id: 'malformed' }] });
    await expect(platformAdminApi.listSuspiciousSessions()).rejects.toThrow(ApiResponseError);
  });
});
