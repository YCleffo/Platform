type AttemptUpdate = { type: 'revision_updated'; revision: number } | { type: 'attempt_submitted' };

export function createAttemptTabSync(onUpdate: (attemptId: string) => void) {
  const tabId =
    typeof crypto !== 'undefined' && crypto.randomUUID
      ? crypto.randomUUID()
      : String(Math.random());

  let channel: BroadcastChannel | null = null;

  function close() {
    channel?.close();
    channel = null;
  }

  function open(attemptId: string) {
    close();
    if (typeof BroadcastChannel === 'undefined') return;
    try {
      const active = new BroadcastChannel(`uact_attempt_${attemptId}`);
      channel = active;
      active.onmessage = ({ data }: MessageEvent<(AttemptUpdate & { tabId?: string }) | null>) => {
        if (channel !== active || !data || data.tabId === tabId) return;
        if (data.type === 'revision_updated' || data.type === 'attempt_submitted')
          onUpdate(attemptId);
      };
    } catch {
      // Browser storage policies can disable cross-tab messaging.
      close();
    }
  }

  function publish(update: AttemptUpdate) {
    try {
      channel?.postMessage({ ...update, tabId });
    } catch {
      // A local messaging failure must not invalidate a successful server write.
      close();
    }
  }

  return { open, close, publish };
}
