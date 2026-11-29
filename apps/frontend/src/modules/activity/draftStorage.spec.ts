import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { clearAllActivityDrafts, loadLocalDraft, saveLocalDraft } from './draftStorage';

const organization = '01950000-0000-7000-8000-000000000001';
const person = '01950000-0000-7000-8000-000000000002';
const attempt = '01950000-0000-7000-8000-000000000003';
const legacyKey = `${organization}:${person}:${attempt}`;

describe('activity draft storage without IndexedDB', () => {
  beforeEach(() => {
    vi.stubGlobal('indexedDB', undefined);
    sessionStorage.clear();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    sessionStorage.clear();
  });

  it('restores a previous installation draft and clears it at the session boundary', async () => {
    const legacyDraft = {
      key: legacyKey,
      organizationId: organization,
      personId: person,
      attemptId: attempt,
      revision: 3,
      answers: { round: '1' },
      updatedAt: '2026-11-28T00:00:00Z',
    };
    sessionStorage.setItem(legacyKey, JSON.stringify(legacyDraft));
    sessionStorage.setItem('unrelated-setting', 'retained');

    await expect(loadLocalDraft(organization, person, attempt)).resolves.toEqual(legacyDraft);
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
