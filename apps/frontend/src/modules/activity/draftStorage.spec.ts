import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  clearAttemptDraft,
  readStoredAttemptId,
  storeActiveAttemptId,
  clearAllActivityDrafts,
  loadLocalDraft,
  saveLocalDraft,
} from './draftStorage';

const organization = '01950000-0000-7000-8000-000000000001';
const person = '01950000-0000-7000-8000-000000000002';
const attempt = '01950000-0000-7000-8000-000000000003';
const draftKey = `uact_draft:${organization}:${person}:${attempt}`;

describe('activity draft storage without IndexedDB', () => {
  beforeEach(() => {
    vi.stubGlobal('indexedDB', undefined);
    sessionStorage.clear();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    sessionStorage.clear();
  });

  it('keeps the active attempt when opening a finished attempt for the same exercise', async () => {
    storeActiveAttemptId(organization, person, 'activity', attempt);
    storeActiveAttemptId(organization, person, 'activity', 'assigned', 'assignment');
    await clearAttemptDraft(organization, person, 'activity', 'old');
    expect(readStoredAttemptId(organization, person, 'activity')).toBe(attempt);
    await clearAttemptDraft(organization, person, 'activity', attempt);
    expect(readStoredAttemptId(organization, person, 'activity')).toBeNull();
    expect(readStoredAttemptId(organization, person, 'activity', 'assignment')).toBe('assigned');
  });

  it('restores a session draft and clears it at the session boundary', async () => {
    const draft = {
      key: `${organization}:${person}:${attempt}`,
      organizationId: organization,
      personId: person,
      attemptId: attempt,
      revision: 3,
      answers: { round: '1' },
      updatedAt: '2026-11-28T00:00:00Z',
    };
    sessionStorage.setItem(draftKey, JSON.stringify(draft));
    sessionStorage.setItem('unrelated-setting', 'retained');

    await expect(loadLocalDraft(organization, person, attempt)).resolves.toEqual(draft);
    await clearAllActivityDrafts();
    await expect(loadLocalDraft(organization, person, attempt)).resolves.toBeNull();
    expect(sessionStorage.getItem('unrelated-setting')).toBe('retained');
  });

  it('invalidates a delayed draft write when the session ends', async () => {
    const writing = saveLocalDraft(organization, person, attempt, 1, { round: '1' });
    await clearAllActivityDrafts();
    await writing;
    await expect(loadLocalDraft(organization, person, attempt)).resolves.toBeNull();
  });
});
