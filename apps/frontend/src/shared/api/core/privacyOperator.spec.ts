import { beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminHttp } from './adminHttp';
import { privacyOperator, allowedTransitions } from './privacyOperator';
import { ApiResponseError } from '../errors';
import type { OwnPrivacyRequest } from './privacy';
vi.mock('./adminHttp', () => ({
  coreAdminHttp: { get: vi.fn(), post: vi.fn(), document: vi.fn() },
}));
const id = '01900000-0000-7000-8000-000000000001';
const person = '01900000-0000-7000-8000-000000000002';
const row: OwnPrivacyRequest = {
  id,
  subjectPersonId: person,
  representationId: null,
  requestType: 'access',
  status: 'in_progress',
  submittedAt: '2026-11-04',
  completedAt: null,
  resolutionCode: null,
  deadlines: [],
};
beforeEach(() => vi.resetAllMocks());
describe('operator privacy boundary', () => {
  it('accepts a mixed page with pending names but rejects missing identity fields', async () => {
    const named = { id, givenName: 'First', familyName: 'Last', displayName: null };
    const pending = { id: person, givenName: '', familyName: '', displayName: null };
    const page = { items: [pending, named], pagination: { total: 2 } };
    vi.mocked(coreAdminHttp.get)
      .mockResolvedValueOnce(page)
      .mockResolvedValueOnce({ ...page, items: [{ ...pending, givenName: null }] });
    await expect(privacyOperator.persons()).resolves.toEqual(page);
    await expect(privacyOperator.persons()).rejects.toBeInstanceOf(ApiResponseError);
  });
  it('serializes browser dates at the second precision accepted by Core', async () => {
    vi.mocked(coreAdminHttp.post).mockResolvedValue({ id });
    await privacyOperator.intake({
      subjectPersonId: person,
      requestType: 'access',
      receivedAt: '2026-11-04T12:30:00.000+05:00',
      identityVerificationCode: 'document_checked',
      identityEvidenceReference: 'document://checked',
      sourceChannel: 'paper',
    });
    expect(vi.mocked(coreAdminHttp.post).mock.calls[0]![1]).toMatchObject({
      receivedAt: '2026-11-04T07:30:00Z',
    });
    await privacyOperator.block(id, {
      scopeType: 'subject',
      reasonCode: 'review',
      expiresAt: '2026-12-01T12:30:00.000+05:00',
    });
    expect(vi.mocked(coreAdminHttp.post).mock.calls[1]![1]).toMatchObject({
      expiresAt: '2026-12-01T07:30:00Z',
    });
  });
  it('passes server filters and offset rather than filtering only the loaded rows', async () => {
    vi.mocked(coreAdminHttp.get).mockResolvedValue({
      items: [row],
      pagination: { limit: 25, offset: 25, total: 26 },
    });
    const result = await privacyOperator.list(
      { status: 'in_progress', requestType: 'access', overdue: 'true' },
      25,
    );
    expect(result.items).toEqual([row]);
    expect(coreAdminHttp.get).toHaveBeenCalledWith(
      '/core/privacy/requests?limit=25&offset=25&status=in_progress&requestType=access&overdue=true',
      expect.any(AbortSignal),
    );
  });
  it('rejects foreign contacts or blocks rather than exposing them for mutation', async () => {
    vi.mocked(coreAdminHttp.get).mockResolvedValueOnce([
      {
        id,
        personId: id,
        contactType: 'email',
        value: 'foreign@example.test',
        label: null,
        isPrimary: false,
      },
    ]);
    await expect(privacyOperator.contacts(person)).rejects.toBeInstanceOf(ApiResponseError);
    vi.mocked(coreAdminHttp.get).mockResolvedValueOnce([
      {
        id,
        source_request_id: person,
        scope_type: 'subject',
        purpose_code: null,
        resource_type: null,
        resource_id: null,
        reason_code: 'review',
        started_at: '2026-11-04',
        expires_at: null,
      },
    ]);
    await expect(privacyOperator.blocks(id)).rejects.toBeInstanceOf(ApiResponseError);
  });
  it('sends a single multi-field correction with explicit null and boolean values', async () => {
    vi.mocked(coreAdminHttp.post).mockResolvedValue({ executionId: id });
    await privacyOperator.correct(id, 'core.person_contact', person, {
      label: null,
      isPrimary: false,
      value: 'new@example.test',
    });
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(1);
    expect(coreAdminHttp.post).toHaveBeenCalledWith(
      `/core/privacy/requests/${id}/corrections`,
      {
        contributorCode: 'core.person_contact',
        resourceId: person,
        changes: { label: null, isPrimary: false, value: 'new@example.test' },
      },
      expect.any(AbortSignal),
    );
  });
  it('preserves raw operator response bytes and rejects a different subject', async () => {
    const raw =
      JSON.stringify({
        schemaVersion: '1',
        subjectPersonId: person,
        generatedAt: '2026-11-04',
        sections: [],
      }) + '\n';
    vi.mocked(coreAdminHttp.document)
      .mockResolvedValueOnce(raw)
      .mockResolvedValueOnce(raw.replace(person, id));
    expect((await privacyOperator.response(row, new AbortController().signal)).raw).toBe(raw);
    expect(coreAdminHttp.document).toHaveBeenCalledWith(
      `/core/privacy/requests/${id}/data`,
      expect.any(AbortSignal),
    );
    await expect(
      privacyOperator.response(row, new AbortController().signal),
    ).rejects.toBeInstanceOf(ApiResponseError);
  });
  it('never offers manual terminal transitions that bypass execution evidence', () => {
    expect(allowedTransitions('in_review')).toEqual(['in_progress', 'cancelled']);
    for (const status of [
      'in_progress',
      'completed',
      'partially_completed',
      'cancelled',
      'unknown',
    ])
      expect(allowedTransitions(status)).toEqual([]);
  });
});
