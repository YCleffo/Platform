import { onSessionReset } from '@/shared/session/resetHooks';

const DB_NAME = 'platform_activity_drafts_v1';
const STORE_NAME = 'drafts';
const SESSION_PREFIX = 'uact_draft:';
const ACTIVE_PREFIX = 'uact_active:';
let draftGeneration = 0;

export interface AssessmentDraft {
  flagged: Record<string, boolean>;
  submitPending: boolean;
}

export function assessmentFlags(value: unknown): Record<string, boolean> {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return {};
  return Object.fromEntries(Object.entries(value).filter(([, flagged]) => flagged === true));
}

interface DraftRecord {
  assessment?: AssessmentDraft;
  key: string;
  organizationId: string;
  personId: string;
  attemptId: string;
  revision: number;
  answers: Record<string, unknown>;
  updatedAt: string;
}

function makeKey(organizationId: string, personId: string, attemptId: string): string {
  return `${organizationId}:${personId}:${attemptId}`;
}

function draftRecord(value: unknown, key: string): DraftRecord | null {
  if (
    typeof value !== 'object' ||
    value === null ||
    !('key' in value) ||
    value.key !== key ||
    !('organizationId' in value) ||
    typeof value.organizationId !== 'string' ||
    !('personId' in value) ||
    typeof value.personId !== 'string' ||
    !('attemptId' in value) ||
    typeof value.attemptId !== 'string' ||
    makeKey(value.organizationId, value.personId, value.attemptId) !== key ||
    !('revision' in value) ||
    typeof value.revision !== 'number' ||
    !Number.isSafeInteger(value.revision) ||
    !('updatedAt' in value) ||
    typeof value.updatedAt !== 'string' ||
    !('answers' in value) ||
    typeof value.answers !== 'object' ||
    value.answers === null
  )
    return null;
  const assessment =
    'assessment' in value &&
    value.assessment &&
    typeof value.assessment === 'object' &&
    'flagged' in value.assessment &&
    'submitPending' in value.assessment
      ? {
          flagged: assessmentFlags(value.assessment.flagged),
          submitPending: value.assessment.submitPending === true,
        }
      : undefined;
  return {
    ...(assessment && { assessment }),
    key,
    organizationId: value.organizationId,
    personId: value.personId,
    attemptId: value.attemptId,
    revision: value.revision,
    updatedAt: value.updatedAt,
    answers: { ...value.answers },
  };
}

function openDb(): Promise<IDBDatabase | null> {
  if (typeof indexedDB === 'undefined') {
    return Promise.resolve(null);
  }
  return new Promise((resolve) => {
    let req: IDBOpenDBRequest;
    try {
      req = indexedDB.open(DB_NAME, 1);
    } catch {
      resolve(null);
      return;
    }
    let blocked = false;
    req.onblocked = () => {
      blocked = true;
      resolve(null);
    };
    req.onupgradeneeded = () => {
      const db = req.result;
      if (!db.objectStoreNames.contains(STORE_NAME)) {
        db.createObjectStore(STORE_NAME, { keyPath: 'key' });
      }
    };
    req.onsuccess = () => {
      if (blocked) req.result.close();
      else resolve(req.result);
    };
    req.onerror = () => resolve(null);
  });
}

export async function saveLocalDraft(
  organizationId: string,
  personId: string,
  attemptId: string,
  revision: number,
  answers: Record<string, unknown>,
  assessment?: AssessmentDraft,
): Promise<void> {
  const generation = draftGeneration;
  const plainAnswers = JSON.parse(JSON.stringify(answers ?? {})) as Record<string, unknown>;
  const rec: DraftRecord = {
    key: makeKey(organizationId, personId, attemptId),
    organizationId,
    personId,
    attemptId,
    revision,
    answers: plainAnswers,
    ...(assessment && { assessment }),
    updatedAt: new Date().toISOString(),
  };
  const db = await openDb();
  if (generation !== draftGeneration) {
    db?.close();
    return;
  }
  if (!db) {
    try {
      sessionStorage.setItem(SESSION_PREFIX + rec.key, JSON.stringify(rec));
      sessionStorage.removeItem(rec.key);
    } catch {
      // Ignore quota errors
    }
    return;
  }
  try {
    await new Promise<void>((resolve) => {
      const tx = db.transaction(STORE_NAME, 'readwrite');
      tx.oncomplete = tx.onabort = tx.onerror = () => resolve();
      tx.objectStore(STORE_NAME).put(rec);
    });
  } catch {
    // The server draft save remains authoritative when browser storage fails.
  } finally {
    db.close();
  }
}

export async function loadLocalDraft(
  organizationId: string,
  personId: string,
  attemptId: string,
): Promise<DraftRecord | null> {
  const generation = draftGeneration;
  const key = makeKey(organizationId, personId, attemptId);
  const db = await openDb();
  if (generation !== draftGeneration) {
    db?.close();
    return null;
  }
  if (!db) {
    try {
      const raw = sessionStorage.getItem(SESSION_PREFIX + key);
      return raw ? draftRecord(JSON.parse(raw), key) : null;
    } catch {
      return null;
    }
  }
  try {
    return await new Promise<DraftRecord | null>((resolve) => {
      const tx = db.transaction(STORE_NAME, 'readonly');
      tx.onabort = () => resolve(null);
      const req = tx.objectStore(STORE_NAME).get(key);
      req.onsuccess = () =>
        resolve(generation === draftGeneration ? draftRecord(req.result, key) : null);
      req.onerror = () => resolve(null);
    });
  } catch {
    return null;
  } finally {
    db.close();
  }
}

export async function removeLocalDraft(
  organizationId: string,
  personId: string,
  attemptId: string,
): Promise<void> {
  const generation = draftGeneration;
  const key = makeKey(organizationId, personId, attemptId);
  const db = await openDb();
  if (generation !== draftGeneration) {
    db?.close();
    return;
  }
  try {
    sessionStorage.removeItem(SESSION_PREFIX + key);
  } catch {
    // Session storage may be disabled.
  }
  if (!db) return;
  try {
    await new Promise<void>((resolve) => {
      const tx = db.transaction(STORE_NAME, 'readwrite');
      tx.oncomplete = tx.onabort = tx.onerror = () => resolve();
      tx.objectStore(STORE_NAME).delete(key);
    });
  } catch {
    // The attempt is already finalized on the server.
  } finally {
    db.close();
  }
}

export async function clearAllActivityDrafts(): Promise<void> {
  draftGeneration += 1;
  try {
    for (let index = sessionStorage.length - 1; index >= 0; index -= 1) {
      const key = sessionStorage.key(index);
      if (key && (key.startsWith(SESSION_PREFIX) || key.startsWith(ACTIVE_PREFIX))) {
        sessionStorage.removeItem(key);
      }
    }
  } catch {
    // Session storage may be disabled.
  }
  const db = await openDb();
  if (!db) return;
  try {
    await new Promise<void>((resolve) => {
      const tx = db.transaction(STORE_NAME, 'readwrite');
      tx.oncomplete = tx.onabort = tx.onerror = () => resolve();
      tx.objectStore(STORE_NAME).clear();
    });
  } catch {
    // Browser storage may have been disabled or removed.
  } finally {
    db.close();
  }
}

onSessionReset(() => {
  void clearAllActivityDrafts();
});

function activeSessionKey(oid: string, pid: string, aid: string, asgnId?: string): string {
  return `${ACTIVE_PREFIX}${oid}:${pid}:${aid}:${asgnId ?? 'practice'}`;
}

export function readStoredAttemptId(
  oid: string,
  pid: string,
  aid: string,
  asgnId?: string,
): string | null {
  try {
    return sessionStorage.getItem(activeSessionKey(oid, pid, aid, asgnId));
  } catch {
    return null;
  }
}

export function storeActiveAttemptId(
  oid: string,
  pid: string,
  aid: string,
  attId: string,
  asgnId?: string,
): void {
  try {
    sessionStorage.setItem(activeSessionKey(oid, pid, aid, asgnId), attId);
  } catch {
    // Ignore storage quota errors
  }
}

export async function clearAttemptDraft(
  oid: string,
  pid: string,
  aid: string,
  attId: string,
  asgnId?: string,
): Promise<void> {
  // Viewing history must not discard a newer attempt for the same exercise.
  try {
    const key = activeSessionKey(oid, pid, aid, asgnId);
    if (sessionStorage.getItem(key) === attId) sessionStorage.removeItem(key);
  } catch {
    // IndexedDB may still be available when session storage is blocked.
  }
  await removeLocalDraft(oid, pid, attId);
}
