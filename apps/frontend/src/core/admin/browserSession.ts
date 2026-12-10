// Only a nonsecret tab selector is stored here. The refresh credential belongs
// to the browser's HttpOnly cookie jar and is never written to web storage.
const storageKey = 'platform.core.browser-tab';
const validTab = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
let tab: string | null = null;
let claiming: Promise<string | null> | null = null;
let release: (() => void) | null = null;
let generation = 0;

function savedTab(): string | null {
  try {
    const value = sessionStorage.getItem(storageKey);
    return value !== null && validTab.test(value) ? value : null;
  } catch {
    return null;
  }
}

export function hasBrowserSession(): boolean {
  return savedTab() !== null;
}

export function currentBrowserTab(): string | null {
  return tab;
}

export function rememberBrowserSession(): void {
  if (!tab) return;
  try {
    sessionStorage.setItem(storageKey, tab);
  } catch {
    // The current page continues to own the in-memory session.
  }
}

export function forgetBrowserSession(): void {
  generation++;
  tab = null;
  release?.();
  release = null;
  claiming = null;
  try {
    sessionStorage.removeItem(storageKey);
  } catch {
    // No browser hint to clear.
  }
}

function claim(id: string): Promise<string | null> {
  const epoch = generation;
  return new Promise((resolve) => {
    void navigator.locks
      .request('platform.core.browser-tab:' + id, { ifAvailable: true }, (lock) => {
        if (!lock || epoch !== generation) {
          resolve(null);
          return;
        }
        tab = id;
        resolve(id);
        // Duplicating a tab copies its sessionStorage. Only the original document
        // can use the cookie until its lease ends, including across token rotation.
        return new Promise<void>((unlock) => {
          release = unlock;
        });
      })
      .catch(() => resolve(null));
  });
}

export async function browserTab(create = true): Promise<string | null> {
  if (typeof navigator === 'undefined' || !navigator.locks || !globalThis.crypto?.randomUUID)
    return null;
  const saved = savedTab();
  if (!create && !saved) return null;
  if (tab) return create || tab === saved ? tab : null;
  if (!claiming) {
    const epoch = generation;
    const request = (async () => {
      if (saved) {
        const restored = await claim(saved);
        if (restored || epoch !== generation) return restored;
        try {
          sessionStorage.removeItem(storageKey);
        } catch {
          /* No storage. */
        }
      }
      return create && epoch === generation ? claim(crypto.randomUUID()) : null;
    })();
    claiming = request;
    void request.finally(() => {
      if (claiming === request) claiming = null;
    });
  }
  const current = await claiming;
  return create || current === saved ? current : null;
}
