import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, disposePinia, setActivePinia, type Pinia } from 'pinia';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { coreAdminSession } from './session';
import { useCorePresence } from './presenceStore';
vi.mock('@/shared/api/core/adminHttp', () => ({ coreAdminHttp: { post: vi.fn() } }));
let pinia: Pinia;
function deferred<T>() {
  let resolve!: (v: T) => void;
  const promise = new Promise<T>((yes) => {
    resolve = yes;
  });
  return { resolve, promise };
}
beforeEach(() => {
  vi.useFakeTimers();
  vi.resetAllMocks();
  pinia = createPinia();
  setActivePinia(pinia);
  coreAdminSession.clear();
  vi.mocked(coreAdminHttp.post).mockResolvedValue({ status: 'online' });
});
afterEach(() => {
  useCorePresence().stop();
  disposePinia(pinia);
  vi.useRealTimers();
});
describe('Core presence lifecycle', () => {
  it('sends nothing until saved opt-in is enabled and the page is available', async () => {
    const store = useCorePresence();
    store.configure(false, true);
    await vi.advanceTimersByTimeAsync(120000);
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
    store.configure(true, false);
    await vi.advanceTimersByTimeAsync(120000);
    expect(store.state).toBe('paused');
    expect(coreAdminHttp.post).not.toHaveBeenCalled();
  });
  it('sends one heartbeat every 30 seconds and never overlaps a pending request', async () => {
    const pending = deferred<{ status: string }>();
    vi.mocked(coreAdminHttp.post).mockReturnValueOnce(pending.promise);
    const store = useCorePresence();
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(0);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(1);
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(9000);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(1);
    pending.resolve({ status: 'online' });
    await vi.advanceTimersByTimeAsync(0);
    expect(store.state).toBe('online');
    await vi.advanceTimersByTimeAsync(29999);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(1);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(2);
  });
  it('aborts on hide and ignores late success; focus changes cannot create a burst', async () => {
    const pending = deferred<{ status: string }>();
    vi.mocked(coreAdminHttp.post).mockReturnValueOnce(pending.promise);
    const store = useCorePresence();
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(0);
    const signal = vi.mocked(coreAdminHttp.post).mock.calls[0]![2]!;
    store.configure(true, false);
    expect(signal.aborted).toBe(true);
    pending.resolve({ status: 'online' });
    await vi.advanceTimersByTimeAsync(0);
    expect(store.state).toBe('paused');
    for (let i = 0; i < 5; i++) {
      store.configure(true, true);
      await vi.advanceTimersByTimeAsync(0);
      store.configure(true, false);
    }
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(1);
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(30000);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(2);
  });
  it('backs off failed or unknown heartbeats and times out a stalled request', async () => {
    vi.mocked(coreAdminHttp.post).mockImplementationOnce(
      (_path, _body, signal) =>
        new Promise((_resolve, reject) =>
          signal!.addEventListener('abort', () =>
            reject(new DOMException('Aborted', 'AbortError')),
          ),
        ),
    );
    const store = useCorePresence();
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(10000);
    expect(store.state).toBe('unknown');
    await vi.advanceTimersByTimeAsync(59999);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(1);
    vi.mocked(coreAdminHttp.post).mockResolvedValueOnce({ status: 'unknown' });
    await vi.advanceTimersByTimeAsync(1);
    expect(store.state).toBe('unknown');
    await vi.advanceTimersByTimeAsync(119999);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(2);
    await vi.advanceTimersByTimeAsync(1);
    expect(store.state).toBe('online');
  });
  it('stops immediately after opt-out and after a session change', async () => {
    const store = useCorePresence();
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(0);
    store.configure(false, true);
    await vi.advanceTimersByTimeAsync(120000);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(1);
    expect(store.state).toBe('disabled');
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(0);
    coreAdminSession.clear();
    await vi.advanceTimersByTimeAsync(120000);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(2);
    expect(store.state).toBe('disabled');
  });
  it('does not let an old account reply change the new account timer or state', async () => {
    const pending = deferred<{ status: string }>();
    vi.mocked(coreAdminHttp.post).mockReturnValueOnce(pending.promise);
    const store = useCorePresence();
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(0);
    coreAdminSession.clear();
    store.configure(true, true);
    await vi.advanceTimersByTimeAsync(0);
    pending.resolve({ status: 'unknown' });
    await vi.advanceTimersByTimeAsync(10000);
    expect(store.state).toBe('online');
    await vi.advanceTimersByTimeAsync(20000);
    expect(coreAdminHttp.post).toHaveBeenCalledTimes(3);
  });
});
