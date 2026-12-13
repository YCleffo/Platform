import { afterEach, expect, it, vi } from 'vitest';
import { createAttemptTabSync } from './attemptTabSync';

afterEach(() => vi.unstubAllGlobals());

it('keeps the attempt usable when the browser blocks cross-tab messaging', () => {
  vi.stubGlobal(
    'BroadcastChannel',
    class {
      constructor() {
        throw new DOMException('Blocked', 'SecurityError');
      }
    },
  );
  const sync = createAttemptTabSync(vi.fn());
  expect(() => sync.open('attempt')).not.toThrow();
  expect(() => sync.publish({ type: 'attempt_submitted' })).not.toThrow();
});

it('ignores callbacks for a previous attempt and detaches after a failed publish', () => {
  const channels: Channel[] = [];
  class Channel {
    onmessage?: (event: { data: unknown }) => void;
    postMessage = vi.fn();
    close = vi.fn();
    constructor() {
      channels.push(this);
    }
  }
  vi.stubGlobal('BroadcastChannel', Channel);
  const onUpdate = vi.fn();
  const sync = createAttemptTabSync(onUpdate);
  sync.open('first');
  sync.open('second');
  const [old, active] = channels;
  expect(old!.close).toHaveBeenCalledOnce();
  old!.onmessage?.({ data: { type: 'attempt_submitted' } });
  sync.publish({ type: 'revision_updated', revision: 2 });
  active!.onmessage?.({ data: active!.postMessage.mock.calls[0]![0] });
  expect(onUpdate).not.toHaveBeenCalled();
  active!.onmessage?.({ data: { type: 'revision_updated', revision: 3, tabId: 'peer' } });
  expect(onUpdate).toHaveBeenCalledExactlyOnceWith('second');

  active!.postMessage.mockImplementationOnce(() => {
    throw new DOMException('Closed');
  });
  expect(() => sync.publish({ type: 'attempt_submitted' })).not.toThrow();
  expect(active!.close).toHaveBeenCalledOnce();
  active!.onmessage?.({ data: { type: 'attempt_submitted', tabId: 'peer' } });
  expect(onUpdate).toHaveBeenCalledTimes(1);
});
