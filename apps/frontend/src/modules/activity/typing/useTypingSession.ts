import { computed, onBeforeUnmount, ref, watch } from 'vue';
import type { ActivityAttempt } from '../activityApi';
import {
  appendWpmSample,
  buildPromptWords,
  buildTypingSubmission,
  buildTypingTelemetry,
  calculateTypingStats,
  computeCharacterStates,
  defaultTypingArenaConfig,
  diffInputUpdate,
  mapTypingHistoryRows,
  normalizeTypingAttemptResult,
  resolveTypingContext,
  splitGraphemes,
  type TypingArenaConfig,
  type WpmSample,
} from './typingEngine';

export interface TypingSessionProps {
  exercise: Record<string, unknown>;
  initialAnswers?: Record<string, unknown>;
  readonly?: boolean;
  typingClockBusy?: boolean;
  config?: Record<string, unknown>;
  attempt?: ActivityAttempt | null;
  assigned?: boolean;
  history?: Array<Record<string, unknown>>;
}

export interface TypingSessionCallbacks {
  onUpdateSubmission: (
    submission: Record<string, unknown>,
    telemetry: Record<string, unknown>,
  ) => void;
  onSubmit: (submission: Record<string, unknown>, telemetry: Record<string, unknown>) => void;
  onRestart: (config: TypingArenaConfig) => void;
}

export function useTypingSession(props: TypingSessionProps, callbacks: TypingSessionCallbacks) {
  const localConfig = ref<TypingArenaConfig>(
    defaultTypingArenaConfig({ ...props.exercise, ...props.config }),
  );
  const showCustomEditor = ref(false);
  const customTextDraft = ref(localConfig.value.customText);
  const zenFocusMode = ref(false);

  const context = computed(() =>
    resolveTypingContext(props.exercise, localConfig.value, Boolean(props.readonly)),
  );
  const promptText = computed(() => context.value.promptText);
  const effectiveSubmode = computed(() => context.value.submode);
  const isZen = computed(() => context.value.isZen);
  const language = computed(() => context.value.language);
  const timeLimitSeconds = computed(() => context.value.timeLimitSeconds);
  const wordCount = computed(() => context.value.wordCount);

  const typedText = ref(String(props.initialAnswers?.typedText ?? ''));
  const startedAtMs = ref<number | null>(null);
  const elapsedMs = ref(0);
  const corrections = ref(0);
  const inputErrors = ref(0);
  const isComposing = ref(false);
  const composingText = ref('');
  const hasStartedTyping = ref(typedText.value.length > 0);
  const submittedLocally = ref(false);
  let final: { submission: Record<string, unknown>; telemetry: Record<string, unknown> } | null =
    null;
  const wpmSamples = ref<WpmSample[]>([]);
  const sessionEpoch = ref(0);

  let lastSampleSecond = 0;
  let timer: number | null = null;

  const expectedGraphemes = computed(() => splitGraphemes(promptText.value, language.value));
  const promptWords = computed(() => buildPromptWords(expectedGraphemes.value));
  const actualGraphemes = ref<string[]>(splitGraphemes(typedText.value, language.value));
  const cursorIndex = computed(() => actualGraphemes.value.length);
  const paused = computed(() => props.attempt?.typingClock?.state === 'paused');
  const inputLocked = computed(() => !!(props.readonly || props.typingClockBusy || paused.value));
  const canSubmit = computed(() => cursorIndex.value > 0 && !inputLocked.value);
  const characterStates = computed(() =>
    computeCharacterStates(expectedGraphemes.value, actualGraphemes.value),
  );
  const historyRows = computed(() => mapTypingHistoryRows(props.history));

  const stats = computed(() =>
    calculateTypingStats({
      actualGraphemes: actualGraphemes.value,
      expectedGraphemes: expectedGraphemes.value,
      elapsedMs: elapsedMs.value,
      wpmSamples: wpmSamples.value,
      isZen: isZen.value,
    }),
  );

  const remainingSeconds = computed(() => {
    if (effectiveSubmode.value !== 'time' || timeLimitSeconds.value <= 0) return null;
    return Math.max(0, Math.ceil((timeLimitSeconds.value * 1000 - elapsedMs.value) / 1000));
  });

  const isEvaluated = computed(
    () =>
      props.attempt !== null &&
      props.attempt !== undefined &&
      ['EVALUATED', 'COMPLETED', 'EXPIRED'].includes(props.attempt.state),
  );

  const canonicalResult = computed(() => {
    if (props.attempt && isEvaluated.value && props.attempt.resultsPublished !== false) {
      return normalizeTypingAttemptResult(props.attempt);
    }
    return null;
  });

  const chartSamples = computed(() => {
    const samples = canonicalResult.value?.wpmSamples;
    return samples && samples.length ? samples : wpmSamples.value;
  });

  function stopTimer(): void {
    if (timer !== null) {
      window.clearInterval(timer);
      timer = null;
    }
  }

  function tick(): void {
    if (startedAtMs.value === null || props.readonly || submittedLocally.value) return;
    const nowElapsed = Date.now() - startedAtMs.value;
    elapsedMs.value = nowElapsed;

    const curSec = Math.floor(nowElapsed / 1000);
    if (curSec > lastSampleSecond) {
      lastSampleSecond = curSec;
      const nextSamples = appendWpmSample(wpmSamples.value, {
        second: curSec,
        wpm: stats.value.wpm,
        rawWpm: stats.value.rawWpm,
        errors: stats.value.errors,
      });
      if (nextSamples !== wpmSamples.value) {
        wpmSamples.value = nextSamples;
      }
    }

    if (effectiveSubmode.value === 'time' && timeLimitSeconds.value > 0) {
      if (nowElapsed >= timeLimitSeconds.value * 1000) {
        finishTyping();
      }
    }
  }

  function startClock(): void {
    if (startedAtMs.value !== null || props.readonly) return;
    startedAtMs.value = Date.now();
    hasStartedTyping.value = true;
    stopTimer();
    timer = window.setInterval(tick, 100);
  }

  function buildTelemetry(sec: number): Record<string, unknown> {
    return buildTypingTelemetry({
      corrections: corrections.value,
      inputErrors: inputErrors.value,
      consistency: stats.value.consistency,
      wpmSamples: wpmSamples.value,
      elapsedSeconds: sec,
    });
  }

  function applyTypedValue(nextValue: string): void {
    if (inputLocked.value || submittedLocally.value) return;
    const nextGraphemes = splitGraphemes(nextValue, language.value);
    const { correctionsDelta, inputErrorsDelta } = diffInputUpdate(
      actualGraphemes.value,
      nextGraphemes,
      expectedGraphemes.value,
      isZen.value,
    );
    corrections.value += correctionsDelta;
    inputErrors.value += inputErrorsDelta;
    typedText.value = nextValue;
    actualGraphemes.value = nextGraphemes;

    if (nextGraphemes.length > 0) {
      startClock();
    }

    const sec = startedAtMs.value
      ? Math.max(1, (Date.now() - startedAtMs.value) / 1000)
      : Math.max(1, elapsedMs.value / 1000);

    callbacks.onUpdateSubmission(buildTypingSubmission(typedText.value, sec), buildTelemetry(sec));

    if (
      !isZen.value &&
      effectiveSubmode.value !== 'time' &&
      expectedGraphemes.value.length > 0 &&
      nextGraphemes.length >= expectedGraphemes.value.length
    ) {
      finishTyping();
    }
  }

  function onInput(event: Event): void {
    const target = event.target as HTMLTextAreaElement;
    if (isComposing.value || (event as InputEvent).isComposing) {
      composingText.value = target.value.slice(typedText.value.length);
      return;
    }
    composingText.value = '';
    applyTypedValue(target.value);
  }

  function onCompositionStart(): void {
    isComposing.value = true;
  }

  function onCompositionUpdate(event: CompositionEvent): void {
    composingText.value = event.data ?? '';
  }

  function onCompositionEnd(event: CompositionEvent): void {
    isComposing.value = false;
    composingText.value = '';
    const target = event.target as HTMLTextAreaElement;
    applyTypedValue(target.value);
  }

  function finishTyping(): void {
    if (props.readonly || !canSubmit.value) return;
    if (final) {
      callbacks.onSubmit(final.submission, final.telemetry);
      return;
    }
    submittedLocally.value = true;
    stopTimer();
    const sec = startedAtMs.value
      ? Math.max(1, Math.round(((Date.now() - startedAtMs.value) / 1000) * 100) / 100)
      : Math.max(1, Math.round((elapsedMs.value / 1000) * 100) / 100);

    wpmSamples.value = appendWpmSample(
      wpmSamples.value,
      {
        second: Math.max(1, Math.round(sec)),
        wpm: stats.value.wpm,
        rawWpm: stats.value.rawWpm,
        errors: stats.value.errors,
      },
      { dedupeSecond: false, limit: Number.MAX_SAFE_INTEGER },
    );

    final = {
      submission: buildTypingSubmission(typedText.value, sec),
      telemetry: buildTelemetry(sec),
    };
    callbacks.onSubmit(final.submission, final.telemetry);
  }

  function updateConfigAndRestart(patch: Partial<TypingArenaConfig>): void {
    if (props.assigned || props.readonly || submittedLocally.value) return;
    const next: TypingArenaConfig = { ...localConfig.value, ...patch };
    if (patch.submode === 'zen') {
      next.mode = 'zen';
    } else if (patch.submode === 'quote') {
      next.mode = 'quote';
    } else if (patch.submode === 'custom') {
      next.mode = 'custom';
      showCustomEditor.value = true;
      localConfig.value = next;
      return;
    } else if (patch.submode === 'time' || patch.submode === 'words') {
      if (next.mode === 'zen' || next.mode === 'quote' || next.mode === 'custom') {
        next.mode = 'words';
      }
    }
    showCustomEditor.value = false;
    localConfig.value = next;
    callbacks.onRestart(next);
  }

  function applyCustomText(): void {
    if (props.assigned || props.readonly || submittedLocally.value) return;
    const cleaned = customTextDraft.value.trim();
    if (!cleaned) return;
    showCustomEditor.value = false;
    localConfig.value = {
      ...localConfig.value,
      submode: 'custom',
      mode: 'custom',
      customText: cleaned,
    };
    callbacks.onRestart(localConfig.value);
  }

  function triggerRestart(): void {
    callbacks.onRestart({ ...localConfig.value });
  }

  watch(
    () => [props.exercise, props.attempt?.id],
    () => {
      stopTimer();
      localConfig.value = defaultTypingArenaConfig({ ...props.exercise, ...props.config });
      customTextDraft.value = localConfig.value.customText;
      typedText.value = String(props.initialAnswers?.typedText ?? '');
      actualGraphemes.value = splitGraphemes(typedText.value, language.value);
      startedAtMs.value = null;
      elapsedMs.value = 0;
      corrections.value = 0;
      inputErrors.value = 0;
      isComposing.value = false;
      composingText.value = '';
      hasStartedTyping.value = typedText.value.length > 0;
      submittedLocally.value = false;
      final = null;
      wpmSamples.value = [];
      lastSampleSecond = 0;
      sessionEpoch.value += 1;
    },
    { deep: false },
  );

  watch(
    () => props.readonly,
    (readonly) => {
      if (readonly) stopTimer();
    },
  );

  watch(
    () => props.attempt?.typingClock,
    (clock) => {
      if (!clock) return;
      stopTimer();
      elapsedMs.value = clock.elapsedMs;
      startedAtMs.value = null;
      if (clock.state === 'running' && !props.readonly && !submittedLocally.value) {
        startedAtMs.value = Date.now() - clock.elapsedMs;
        hasStartedTyping.value = true;
        timer = window.setInterval(tick, 100);
      }
    },
    { immediate: true },
  );

  onBeforeUnmount(stopTimer);

  return {
    localConfig,
    showCustomEditor,
    customTextDraft,
    zenFocusMode,
    promptText,
    effectiveSubmode,
    isZen,
    language,
    timeLimitSeconds,
    wordCount,
    typedText,
    elapsedMs,
    corrections,
    inputErrors,
    isComposing,
    composingText,
    hasStartedTyping,
    submittedLocally,
    canSubmit,
    paused,
    inputLocked,
    wpmSamples,
    sessionEpoch,
    expectedGraphemes,
    promptWords,
    cursorIndex,
    characterStates,
    historyRows,
    stats,
    remainingSeconds,
    isEvaluated,
    canonicalResult,
    chartSamples,
    applyTypedValue,
    onInput,
    onCompositionStart,
    onCompositionUpdate,
    onCompositionEnd,
    finishTyping,
    updateConfigAndRestart,
    applyCustomText,
    triggerRestart,
  };
}
