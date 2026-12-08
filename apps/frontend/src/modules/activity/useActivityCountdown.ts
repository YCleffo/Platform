import { computed, ref, type Ref } from 'vue';
import type { ActivityAttempt } from './activityApi';

export function isActiveAttempt({ state }: Pick<ActivityAttempt, 'state'>): boolean {
  return state === 'CREATED' || state === 'IN_PROGRESS';
}

type DeadlineSnapshot = Pick<
  ActivityAttempt,
  'state' | 'remainingSeconds' | 'expiresAt' | 'serverNow'
>;

export function useActivityCountdown(options: {
  attempt: Ref<ActivityAttempt | null>;
  onExpire: (attemptId: string) => void;
}) {
  const secondsLeft = ref<number | null>(null);
  let serverDeadlinePerfMs: number | null = null;
  let countdownTimer: ReturnType<typeof setInterval> | null = null;
  let expiryRefreshTriggered = false;

  const isDeadlineReached = computed(() => secondsLeft.value === 0);

  const formattedTimeLeft = computed(() => {
    if (secondsLeft.value === null) return null;
    const mins = Math.floor(secondsLeft.value / 60);
    const secs = secondsLeft.value % 60;
    return `${mins}:${secs < 10 ? '0' : ''}${secs}`;
  });

  function syncMonotonicDeadline(snapshot: DeadlineSnapshot): void {
    const { remainingSeconds, expiresAt, serverNow } = snapshot;
    if (!isActiveAttempt(snapshot)) {
      serverDeadlinePerfMs = null;
      secondsLeft.value = expiresAt ? 0 : null;
      return;
    }
    if (typeof remainingSeconds === 'number') {
      serverDeadlinePerfMs = performance.now() + Math.max(0, remainingSeconds) * 1000;
      secondsLeft.value = Math.max(0, remainingSeconds);
      return;
    }
    if (expiresAt) {
      const baseMs = serverNow ? Date.parse(serverNow) : Date.now();
      const diffMs = Math.max(0, Date.parse(expiresAt) - baseMs);
      serverDeadlinePerfMs = performance.now() + diffMs;
      secondsLeft.value = Math.ceil(diffMs / 1000);
      return;
    }
    serverDeadlinePerfMs = null;
    secondsLeft.value = null;
  }

  function updateClock(): void {
    const attempt = options.attempt.value;
    if (!attempt || serverDeadlinePerfMs === null || !isActiveAttempt(attempt)) {
      if (attempt && !attempt.expiresAt) secondsLeft.value = null;
      return;
    }
    const diff = Math.max(0, Math.ceil((serverDeadlinePerfMs - performance.now()) / 1000));
    secondsLeft.value = diff;
    if (diff === 0 && !expiryRefreshTriggered) {
      expiryRefreshTriggered = true;
      options.onExpire(attempt.id);
    }
  }

  function start(): void {
    stop();
    updateClock();
    countdownTimer = setInterval(updateClock, 1000);
  }

  function stop(): void {
    if (countdownTimer) clearInterval(countdownTimer);
    countdownTimer = null;
  }

  function reset(): void {
    expiryRefreshTriggered = false;
    serverDeadlinePerfMs = null;
    secondsLeft.value = null;
    stop();
  }

  return {
    secondsLeft,
    formattedTimeLeft,
    isDeadlineReached,
    syncMonotonicDeadline,
    updateClock,
    start,
    stop,
    reset,
  };
}
