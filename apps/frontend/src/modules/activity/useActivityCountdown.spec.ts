import { afterEach, describe, expect, it, vi } from 'vitest';
import { shallowRef } from 'vue';
import type { ActivityAttempt } from './activityApi';
import { useActivityCountdown } from './useActivityCountdown';

describe('activity countdown', () => {
  afterEach(() => {
    vi.useRealTimers();
  });

  it('expires an active attempt once and never expires a terminal one', () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'performance'] });
    const attempt = shallowRef({
      id: 'try-1',
      state: 'IN_PROGRESS',
      expiresAt: '2099-01-01T00:00:00Z',
      remainingSeconds: 2,
    } as ActivityAttempt);
    const expire = vi.fn();
    const countdown = useActivityCountdown({ attempt, onExpire: expire });
    countdown.syncMonotonicDeadline(attempt.value);
    countdown.start();
    vi.advanceTimersByTime(2000);
    expect(countdown.isDeadlineReached.value).toBe(true);
    expect(expire).not.toHaveBeenCalled();
    vi.advanceTimersByTime(1000);
    expect(expire).toHaveBeenCalledExactlyOnceWith('try-1');
    vi.advanceTimersByTime(9000);
    expect(expire).toHaveBeenCalledExactlyOnceWith('try-1');

    countdown.reset();
    attempt.value = { ...attempt.value, id: 'try-2', state: 'EVALUATED' };
    countdown.syncMonotonicDeadline(attempt.value);
    countdown.start();
    vi.advanceTimersByTime(9000);
    expect(expire).toHaveBeenCalledTimes(1);
    countdown.stop();
  });
});
