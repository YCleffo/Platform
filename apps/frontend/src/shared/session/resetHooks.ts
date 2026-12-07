const listeners = new Set<() => void>();

export function onSessionReset(listener: () => void): void {
  listeners.add(listener);
}

export function runSessionReset(): void {
  for (const listener of listeners) {
    try {
      listener();
    } catch {
      // A stale in-memory cleanup must not block logout.
    }
  }
}
