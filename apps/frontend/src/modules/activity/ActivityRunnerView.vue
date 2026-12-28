<script setup lang="ts">
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { isMutationOutcomeUnknown, ApiError } from '@/shared/api/errors';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import { subscribeUserEvents } from '@/shared/realtime/userChannel';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import {
  activityApi,
  type ActivityAnalytics,
  type ActivityAttempt,
  type ActivityFinishedResult,
} from './activityApi';
import { actT, attemptStateLabel } from './activityI18n';
import { useActivityAccess, useActivityModuleChanges } from './activityAccess';
import { createAttemptTabSync } from './attemptTabSync';
import { mergeAnswers, sameAnswers } from './mergeAnswers';
import {
  assessmentFlags,
  loadLocalDraft,
  clearAttemptDraft,
  storeActiveAttemptId,
  readStoredAttemptId,
  saveLocalDraft,
} from './draftStorage';
import ActivityRunnerStage from './ActivityRunnerStage.vue';
import { hasPracticeHistory } from './activityRunnerPlugins';
import { isActiveAttempt, useActivityCountdown } from './useActivityCountdown';

const { locale } = i18n.global;
const props = defineProps<{
  activityId?: string;
  attemptId?: string;
  assignmentId?: string;
  organizationId?: string;
  participantPersonId?: string;
  embedded?: boolean;
  headingLevel?: 1 | 2;
  showClose?: boolean;
  initialConfig?: Record<string, unknown>;
}>();

const emit = defineEmits<{
  started: [attemptId: string];
  finished: [result: ActivityFinishedResult];
  close: [];
}>();

const route = useRoute();
const router = useRouter();
const operations = useOperationsCenter();
const access = useActivityAccess();
const organization = computed(() => props.organizationId || operations.organizationId || '');
const participant = computed(() => props.participantPersonId || access.personId.value);

const orgId = ref('');
const personId = ref('');
const attempt = ref<ActivityAttempt | null>(null);
const reviewTarget = computed(() => {
  const item = attempt.value;
  const name = 'education-assessment-attempt-result';
  return item?.canReview && item.pluginCode === 'platform-assessment' && router?.hasRoute(name)
    ? { name, params: { id: item.activityId, attemptId: item.id } }
    : undefined;
});
const runner = ref<InstanceType<typeof AppPage> | null>(null);
const loading = ref(true);
const submitting = ref(false);
const errorMsg = ref('');
const loadFailure = ref<ReturnType<typeof resolvePageErrorKind>>();
const statusMsg = ref('');
const startUnavailable = ref('');
const saveState = ref<'idle' | 'saving' | 'saved' | 'offline' | 'conflict' | 'error'>('idle');
const isOnline = ref(typeof navigator !== 'undefined' ? navigator.onLine : true);
const currentSubmission = ref<Record<string, unknown>>({});
const initialAnswers = ref<Record<string, unknown>>({});
const currentTelemetry = ref<Record<string, unknown>>({});
const submitPending = ref(false);
let syncedFlags: Record<string, boolean> = {};
const flags = computed(() => assessmentFlags(currentTelemetry.value.flagged));

function persistDraft(current: ActivityAttempt): void {
  if (!personId.value || current.pluginCode === 'platform-quiz' || !isActiveAttempt(current))
    return;
  void saveLocalDraft(
    orgId.value,
    personId.value,
    current.id,
    current.revision,
    answerPayload(currentSubmission.value),
    current.pluginCode === 'platform-assessment'
      ? { flagged: flags.value, submitPending: submitPending.value }
      : undefined,
  );
}
const practiceHistory = ref<Array<Record<string, unknown>>>([]);
const practiceSummary = ref<ActivityAnalytics['summary'] | null>(null);
const practiceHistoryError = ref(false);
const practiceHistoryLoading = ref(false);
let historyGeneration = 0;
let reads: AbortController | undefined;
let historyRequest: AbortController | undefined;

let autosaveTimer: ReturnType<typeof setTimeout> | null = null;
let draftInFlight: Promise<void> | null = null;
const typingClockBusy = ref(false);
let draftDirty = false;
/** The answers the server held at the current revision. */
let syncedAnswers: Record<string, unknown> = {};
let unsubRealtime: (() => void) | null = null;
let submitIdempotencyKey: string | null = null;
let generation = 0;
let finishedRevision: number | null = null;
let disabledModule: string | null = null;
const tabSync = createAttemptTabSync((attemptId) => {
  saveState.value = 'conflict';
  void syncAttemptStateFromServer(attemptId).then(resumeAutosave).catch(reportSyncFailure);
});

const resolvedAssignmentId = computed<string | undefined>(() => {
  if (props.assignmentId) return props.assignmentId;
  const q = route?.query?.assignmentId;
  return typeof q === 'string' && q !== '' ? q : undefined;
});

const resolvedAttemptId = computed<string | undefined>(() => {
  if (props.attemptId) return props.attemptId;
  const q = route?.query?.attemptId;
  return typeof q === 'string' && q !== '' ? q : undefined;
});

function isAnswerMap(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function answerPayload(value: Record<string, unknown>): Record<string, unknown> {
  return isAnswerMap(value.answers) ? value.answers : value;
}

function copyAnswers(value: Record<string, unknown>): Record<string, unknown> {
  return JSON.parse(JSON.stringify(value)) as Record<string, unknown>;
}

function restoreSubmission(
  current: ActivityAttempt,
  answers = answerPayload(current.answers),
): void {
  syncedAnswers = copyAnswers(answerPayload(current.answers));
  initialAnswers.value = answers;
  currentSubmission.value = current.pluginCode === 'platform-typing' ? answers : { answers };
  currentTelemetry.value = current.telemetry;
  syncedFlags = assessmentFlags(current.telemetry?.flagged);
  if (!isActiveAttempt(current)) submitPending.value = false;
}

const countdown = useActivityCountdown({
  attempt,
  onExpire: (attemptId) => {
    if (autosaveTimer) {
      clearTimeout(autosaveTimer);
      autosaveTimer = null;
    }
    if (isOnline.value) void syncAttemptStateFromServer(attemptId).catch(reportSyncFailure);
  },
});
const { secondsLeft, formattedTimeLeft, isDeadlineReached } = countdown;

const waitingForExpiry = computed(
  () => !!attempt.value && isActiveAttempt(attempt.value) && isDeadlineReached.value,
);
const finishedOnTimeout = computed(() => {
  const current = attempt.value;
  return (
    current?.state === 'EXPIRED' ||
    (!!current &&
      ['PENDING_REVIEW', 'EVALUATED', 'COMPLETED'].includes(current.state) &&
      current.resultHistory?.some((event) => event.toState === 'EXPIRED'))
  );
});
const isReadonly = computed(
  () => attempt.value !== null && (!isActiveAttempt(attempt.value) || isDeadlineReached.value),
);
const canSaveDraft = computed(
  () => attempt.value && !isReadonly.value && attempt.value.pluginCode !== 'platform-cps',
);

function emitFinishedIfFinalized(att: ActivityAttempt): void {
  if (
    finishedRevision !== att.revision &&
    ['EVALUATED', 'COMPLETED', 'PENDING_REVIEW', 'EXPIRED'].includes(att.state)
  ) {
    finishedRevision = att.revision;
    emit('finished', {
      attemptId: att.id,
      state: att.state,
      score: Number(att.rawScore ?? 0),
      maxScore: Number(att.maxScore ?? 0),
      percentage: Number(att.percentage ?? 0),
      passed: Boolean(att.passed ?? false),
      breakdown: att.evaluation?.breakdown,
      feedback: att.reviewNotes ?? undefined,
    });
  }
}

function reportSyncFailure(error: unknown): void {
  if (error instanceof ApiError && [401, 403, 404].includes(error.status)) {
    disabledModule = error.code === 'module_unavailable' ? (attempt.value?.pluginCode ?? '') : null;
    clearAttemptResources();
    generation++;
    attempt.value = null;
    currentSubmission.value = {};
    currentTelemetry.value = {};
    initialAnswers.value = {};
    practiceHistory.value = [];
    practiceSummary.value = null;
    loadFailure.value = resolvePageErrorKind(error);
    submitting.value = false;
  }
  saveState.value = navigator.onLine ? 'error' : 'offline';
  errorMsg.value =
    disabledModule === null
      ? resolveErrorMessage(error, actT('saveError'))
      : actT('activityUnavailable');
}

async function syncAttemptStateFromServer(attId: string): Promise<void> {
  const operation = generation;
  if (!orgId.value || attempt.value?.id !== attId) return;
  let fresh: ActivityAttempt;
  try {
    fresh = await activityApi.getAttempt(orgId.value, attId, reads?.signal);
  } catch (error) {
    if (operation === generation) throw error;
    return;
  }
  if (
    operation !== generation ||
    attempt.value?.id !== attId ||
    fresh.revision < attempt.value.revision
  )
    return;
  attempt.value = fresh;
  if (fresh.state === 'CANCELLED') statusMsg.value = actT('assignmentRevoked');
  countdown.syncMonotonicDeadline(fresh);
  if (canSaveDraft.value && fresh.pluginCode !== 'platform-quiz') mergeUnsavedAnswers(fresh);
  else restoreSubmission(fresh);
  if (fresh.pluginCode === 'platform-quiz' || !isActiveAttempt(fresh)) {
    draftDirty = false;
    saveState.value = 'saved';
    errorMsg.value = '';
  }
  if (!isActiveAttempt(fresh) && personId.value) {
    void clearAttemptDraft(
      orgId.value,
      personId.value,
      fresh.activityId,
      fresh.id,
      fresh.assignmentId ?? undefined,
    );
    if (hasPracticeHistory(fresh.pluginCode)) void refreshPracticeHistory();
    emitFinishedIfFinalized(fresh);
  }
}

function mergeUnsavedAnswers(fresh: ActivityAttempt): void {
  const local = answerPayload(currentSubmission.value);
  const server = answerPayload(fresh.answers);
  const telemetry = currentTelemetry.value;
  const mergedFlags =
    fresh.pluginCode === 'platform-assessment'
      ? mergeAnswers(syncedFlags, flags.value, assessmentFlags(fresh.telemetry?.flagged))
      : undefined;
  // A typing submission is one continuous text with its timing, so its fields are not separable.
  const separable = fresh.pluginCode !== 'platform-typing';
  const merged =
    separable || sameAnswers(syncedAnswers, local)
      ? mergeAnswers(syncedAnswers, local, server)
      : local;
  restoreSubmission(fresh, merged);
  draftDirty =
    !sameAnswers(merged, server) || (!!mergedFlags && !sameAnswers(mergedFlags, syncedFlags));
  if (!draftDirty) return;
  currentTelemetry.value = mergedFlags ? { ...telemetry, flagged: mergedFlags } : telemetry;
  persistDraft(fresh);
}

function resumeAutosave(): void {
  if (draftDirty && canSaveDraft.value && isOnline.value && !submitting.value) queueDraftSave();
}

function clearAttemptResources(): void {
  reads?.abort();
  historyRequest?.abort();
  countdown.stop();
  if (autosaveTimer) clearTimeout(autosaveTimer);
  autosaveTimer = null;
  draftInFlight = null;
  draftDirty = false;
  submitPending.value = false;
  unsubRealtime?.();
  unsubRealtime = null;
  tabSync.close();
}

async function initAttempt(
  restartConfig?: Record<string, unknown>,
  repeatAttemptId?: string,
): Promise<void> {
  const operation = ++generation;
  disabledModule = null;
  const restarting = Boolean(restartConfig || repeatAttemptId);
  const selectedAttemptId = restarting ? undefined : resolvedAttemptId.value;
  const activityId = props.activityId ?? attempt.value?.activityId;
  const assignmentId = resolvedAssignmentId.value;
  clearAttemptResources();
  reads = new AbortController();
  const { signal } = reads;
  countdown.reset();
  submitIdempotencyKey = null;
  finishedRevision = null;
  saveState.value = 'idle';
  submitting.value = false;
  typingClockBusy.value = false;
  loading.value = true;
  errorMsg.value = '';
  loadFailure.value = undefined;
  startUnavailable.value = '';
  statusMsg.value = '';
  practiceHistory.value = [];
  practiceSummary.value = null;
  practiceHistoryError.value = false;
  practiceHistoryLoading.value = false;
  attempt.value = null;
  orgId.value = '';
  personId.value = '';
  currentSubmission.value = {};
  currentTelemetry.value = {};
  initialAnswers.value = {};
  try {
    if (!access.canUse.value) {
      loadFailure.value = 'access-denied';
      return;
    }
    const person = participant.value;
    const activeOrganization = organization.value || (await operations.ensureOrganization());
    if (operation !== generation) return;
    if (!activeOrganization || !person) {
      errorMsg.value = i18n.global.t('workspace.noOrganization');
      return;
    }

    let current: ActivityAttempt | undefined;
    if (selectedAttemptId) {
      current = await activityApi.getAttempt(activeOrganization, selectedAttemptId, signal);
    } else if (activityId) {
      const storedId =
        person && !restarting
          ? readStoredAttemptId(activeOrganization, person, activityId, assignmentId)
          : null;
      if (storedId) {
        try {
          const stored = await activityApi.getAttempt(activeOrganization, storedId, signal);
          if (isActiveAttempt(stored)) current = stored;
        } catch (error) {
          if (operation !== generation) return;
          if (
            !(error instanceof ApiError && error.status === 404) ||
            error.code === 'module_unavailable'
          )
            throw error;
        }
        if (operation !== generation) return;
        if (!current)
          void clearAttemptDraft(activeOrganization, person, activityId, storedId, assignmentId);
      }

      if (!current) {
        const config = repeatAttemptId ? undefined : (restartConfig ?? props.initialConfig);
        current = await activityApi.startAttempt(activeOrganization, activityId, {
          assignmentId,
          resumeActive: !restarting,
          ...(!restarting && assignmentId ? { resumeLatestOnLimit: true } : {}),
          ...(repeatAttemptId ? { repeatAttemptId } : {}),
          ...(!assignmentId && config ? { config } : {}),
        });
      }
    } else {
      throw new Error('Activity ID or Attempt ID is required');
    }

    if (operation !== generation) return;
    if (
      (assignmentId && current.assignmentId !== assignmentId) ||
      (props.activityId && current.activityId !== props.activityId) ||
      (selectedAttemptId && current.id !== selectedAttemptId)
    ) {
      throw new Error(actT('loadError'));
    }
    const local =
      person && isActiveAttempt(current) && current.pluginCode !== 'platform-quiz'
        ? await loadLocalDraft(activeOrganization, person, current.id)
        : null;
    if (operation !== generation) return;

    orgId.value = activeOrganization;
    personId.value = person;
    attempt.value = current;
    const recover = local && local.revision >= current.revision ? local : null;
    restoreSubmission(current, recover?.answers);
    if (current.pluginCode === 'platform-assessment') {
      submitPending.value = !!local?.assessment?.submitPending;
      if (recover?.assessment) {
        currentTelemetry.value = { ...currentTelemetry.value, flagged: recover.assessment.flagged };
        draftDirty =
          !sameAnswers(recover.answers, syncedAnswers) || !sameAnswers(flags.value, syncedFlags);
        if (draftDirty && isOnline.value) queueDraftSave();
      }
    }
    countdown.syncMonotonicDeadline(current);
    tabSync.open(current.id);

    if (person) {
      if (isActiveAttempt(current)) {
        storeActiveAttemptId(
          activeOrganization,
          person,
          current.activityId,
          current.id,
          current.assignmentId ?? undefined,
        );
      } else {
        void clearAttemptDraft(
          activeOrganization,
          person,
          current.activityId,
          current.id,
          current.assignmentId ?? undefined,
        );
      }
      unsubRealtime = subscribeUserEvents(
        { organizationId: activeOrganization, personId: person },
        (event) => {
          const currentId = attempt.value?.id;
          if (
            currentId &&
            [
              'activity.attempt.evaluated',
              'activity.attempt.results_published',
              'activity.attempt.results_unpublished',
              'activity.attempt.pending_review',
              'activity.attempt.cancelled',
            ].includes(event.eventType) &&
            event.payload.attemptId === currentId
          ) {
            void syncAttemptStateFromServer(currentId).catch(reportSyncFailure);
          }
        },
        reconcileResult,
      );
    }

    if (!selectedAttemptId && isActiveAttempt(current)) {
      emit('started', current.id);
      if (!props.embedded && router && route && route.query.attemptId !== current.id) {
        void router.replace({ query: { ...route.query, attemptId: current.id } });
      }
    }
    countdown.start();
    if (hasPracticeHistory(current.pluginCode)) void refreshPracticeHistory();
  } catch (error) {
    if (operation === generation) {
      if (
        error instanceof ApiError &&
        ['max_attempts_reached', 'assignment_required'].includes(error.code)
      ) {
        startUnavailable.value = actT(
          error.code === 'assignment_required' ? 'assignmentRequired' : 'attemptsExhausted',
        );
        return;
      }
      loadFailure.value = resolvePageErrorKind(error);
      if (error instanceof ApiError && error.code === 'module_unavailable') {
        disabledModule = '';
        errorMsg.value = actT('activityUnavailable');
      } else errorMsg.value = resolveErrorMessage(error, actT('loadError'));
    }
  } finally {
    if (operation === generation) loading.value = false;
  }
}

watch(
  [
    organization,
    participant,
    () => props.activityId,
    resolvedAssignmentId,
    coreAdminSessionEpoch,
    resolvedAttemptId,
    access.canUse,
  ],
  (next, previous) => {
    // A route can reflect a freshly started attempt without triggering a duplicate read.
    if (
      next[5] &&
      next[5] === attempt.value?.id &&
      next[6] === previous[6] &&
      next.slice(0, 5).every((value, index) => value === previous[index])
    )
      return;
    void initAttempt();
  },
);

useActivityModuleChanges(organization, (code, enabled) => {
  const current = attempt.value;
  if (!current) {
    if (
      disabledModule !== null &&
      enabled !== false &&
      (!code || !disabledModule || code === disabledModule)
    )
      void initAttempt();
    return;
  }
  if ((code && current.pluginCode !== code) || enabled === true) return;
  if (enabled === false) {
    reportSyncFailure(new ApiError(404, 'module_unavailable', actT('activityUnavailable')));
  } else {
    void syncAttemptStateFromServer(current.id).catch(reportSyncFailure);
  }
});

function queueDraftSave(): void {
  if (autosaveTimer) clearTimeout(autosaveTimer);
  autosaveTimer = setTimeout(() => {
    autosaveTimer = null;
    void saveDraftNow();
  }, 800);
}

function onSubmissionUpdate(
  submission: Record<string, unknown>,
  telemetry: Record<string, unknown>,
): void {
  const current = attempt.value;
  if (
    !current ||
    isReadonly.value ||
    !orgId.value ||
    submitting.value ||
    typingClockBusy.value ||
    current.typingClock?.state === 'paused'
  )
    return;
  if (current.pluginCode === 'platform-quiz' && (draftDirty || draftInFlight)) return;
  currentSubmission.value = submission;
  currentTelemetry.value = telemetry;
  draftDirty = true;

  if (current.pluginCode === 'platform-quiz') {
    void saveDraftNow();
    return;
  }
  persistDraft(current);
  if (!isOnline.value) {
    saveState.value = 'offline';
    return;
  }
  if (current.typingClock?.state === 'waiting' && submission.typedText && !draftInFlight) {
    void saveDraftNow();
  } else queueDraftSave();
}

function applyTypingClock(
  current: ActivityAttempt,
  response: Awaited<ReturnType<typeof activityApi.saveDraft>>,
) {
  if (!response.typingClock) return;
  current.typingClock = response.typingClock;
  current.expiresAt = response.expiresAt ?? null;
  current.remainingSeconds = response.remainingSeconds;
  current.serverNow = response.serverNow;
  countdown.syncMonotonicDeadline(current);
}

async function changeTypingClock(typingAction: 'pause' | 'resume') {
  const current = attempt.value;
  if (
    !current?.typingClock ||
    typingClockBusy.value ||
    !isOnline.value ||
    submitting.value ||
    isReadonly.value
  )
    return;
  const operation = generation;
  typingClockBusy.value = true;
  if (autosaveTimer) clearTimeout(autosaveTimer);
  autosaveTimer = null;
  try {
    if (draftInFlight) await draftInFlight;
    if (operation !== generation || current !== attempt.value || isReadonly.value) return;
    if (draftDirty && typingAction === 'pause') {
      await saveDraftNow();
      if (operation !== generation || current !== attempt.value || saveState.value !== 'saved')
        return;
    }
    if (autosaveTimer) clearTimeout(autosaveTimer);
    autosaveTimer = null;
    const response = await activityApi.saveDraft(orgId.value, current.id, {
      revision: current.revision,
      typingAction,
    });
    if (
      operation !== generation ||
      current !== attempt.value ||
      response.revision < current.revision
    )
      return;
    current.revision = response.revision;
    applyTypingClock(current, response);
    tabSync.publish({ type: 'revision_updated', revision: current.revision });
    saveState.value = 'saved';
    errorMsg.value = '';
  } catch (error) {
    if (operation !== generation) return;
    reportSyncFailure(error);
    await syncAttemptStateFromServer(current.id).catch(reportSyncFailure);
  } finally {
    if (operation === generation) typingClockBusy.value = false;
  }
}

async function saveDraftNow(): Promise<void> {
  const current = attempt.value;
  if (
    !current ||
    !canSaveDraft.value ||
    submitting.value ||
    draftInFlight ||
    current.typingClock?.state === 'paused'
  )
    return;
  if (current.pluginCode === 'platform-quiz' && !draftDirty) return;
  if (!isOnline.value) {
    saveState.value = 'offline';
    return;
  }
  const operation = generation;
  draftDirty = false;
  errorMsg.value = '';
  saveState.value = 'saving';
  const sent = copyAnswers(answerPayload(currentSubmission.value));
  const sentFlags = flags.value;
  const run = (async () => {
    try {
      const response = await activityApi.saveDraft(orgId.value, current.id, {
        answers: sent,
        telemetry: currentTelemetry.value,
        revision: current.revision,
      });
      if (operation !== generation || !attempt.value || response.revision < attempt.value.revision)
        return;

      if (current.pluginCode === 'platform-quiz' && !response.quiz) {
        await syncAttemptStateFromServer(current.id);
        return;
      }
      attempt.value.revision = response.revision;
      syncedAnswers = sent;
      syncedFlags = sentFlags;
      if (current.pluginCode === 'platform-quiz') {
        attempt.value.quiz = response.quiz;
        attempt.value.answers = answerPayload(currentSubmission.value);
      }
      if (response.typingClock) {
        applyTypingClock(attempt.value, response);
      } else if (response.remainingSeconds !== undefined || response.serverNow) {
        countdown.syncMonotonicDeadline({
          state: attempt.value.state,
          expiresAt: attempt.value.expiresAt,
          remainingSeconds: response.remainingSeconds,
          serverNow: response.serverNow,
        });
      }
      if (draftDirty || submitPending.value) persistDraft(attempt.value);
      saveState.value = 'saved';
      statusMsg.value = actT('revisionSynced');
      tabSync.publish({ type: 'revision_updated', revision: response.revision });
      if (draftDirty && !submitting.value) queueDraftSave();
    } catch (error) {
      if (operation !== generation) return;
      if (current.pluginCode === 'platform-quiz') draftDirty = true;
      if (
        error instanceof ApiError &&
        error.status === 409 &&
        ['revision_conflict', 'attempt_expired', 'attempt_not_editable'].includes(error.code)
      ) {
        try {
          await syncAttemptStateFromServer(current.id);
        } catch (failure) {
          if (operation === generation) reportSyncFailure(failure);
          return;
        }
        if (operation !== generation) return;
        if (current.pluginCode === 'platform-quiz') return;
        if (error.code === 'revision_conflict') {
          saveState.value = 'conflict';
          statusMsg.value = actT('multiTabConflict');
          resumeAutosave();
          return;
        }
      }
      reportSyncFailure(error);
    } finally {
      if (operation === generation) draftInFlight = null;
    }
  })();
  draftInFlight = run;
  await run;
}

async function submitNow(
  sub?: Record<string, unknown>,
  tel?: Record<string, unknown>,
): Promise<void> {
  if (
    !attempt.value ||
    isReadonly.value ||
    submitting.value ||
    typingClockBusy.value ||
    attempt.value.typingClock?.state === 'paused'
  )
    return;
  const operation = generation;
  submitting.value = true;
  if (autosaveTimer) {
    clearTimeout(autosaveTimer);
    autosaveTimer = null;
  }
  if (draftInFlight) await draftInFlight;
  if (operation !== generation) return;
  if (!attempt.value || isReadonly.value) {
    submitting.value = false;
    return;
  }

  errorMsg.value = '';
  if (attempt.value.pluginCode === 'platform-assessment') {
    if (sub) currentSubmission.value = sub;
    if (tel) currentTelemetry.value = tel;
    if (!isOnline.value) {
      submitPending.value = true;
      saveState.value = 'offline';
      persistDraft(attempt.value);
      submitting.value = false;
      return;
    }
  }
  if (!submitIdempotencyKey) {
    submitIdempotencyKey =
      typeof crypto !== 'undefined' && crypto.randomUUID
        ? crypto.randomUUID()
        : `${attempt.value.id}-${Date.now()}`;
  }

  try {
    if (submitPending.value) {
      const expectedRevision = attempt.value.revision;
      await syncAttemptStateFromServer(attempt.value.id);
      if (operation !== generation || !attempt.value || isReadonly.value) return;
      if (attempt.value.revision !== expectedRevision) {
        submitIdempotencyKey = null;
        errorMsg.value = actT('submitConflict');
        return;
      }
    }
    const finalSub = sub ?? currentSubmission.value;
    const finalTel = tel ?? currentTelemetry.value;
    const submitted = await activityApi.submitAttempt(orgId.value, attempt.value.id, {
      submission: finalSub,
      telemetry: finalTel,
      revision: attempt.value.revision,
      idempotencyKey: submitIdempotencyKey,
    });
    if (operation !== generation) return;
    const current = attempt.value;
    if (!current || submitted.revision < current.revision) return;
    attempt.value = submitted;
    restoreSubmission(submitted);
    countdown.syncMonotonicDeadline(attempt.value);
    tabSync.publish({ type: 'attempt_submitted' });
    if (personId.value) {
      void clearAttemptDraft(
        orgId.value,
        personId.value,
        attempt.value.activityId,
        attempt.value.id,
        attempt.value.assignmentId ?? undefined,
      );
    }
    if (hasPracticeHistory(attempt.value.pluginCode)) {
      void refreshPracticeHistory();
    }
    emitFinishedIfFinalized(attempt.value);
  } catch (err) {
    if (operation !== generation) return;
    if (err instanceof ApiError && err.status === 409 && attempt.value) {
      if (
        err.code === 'revision_conflict' ||
        err.code === 'attempt_expired' ||
        err.code === 'attempt_already_finalized'
      ) {
        // The rejected answers were not applied, and the next ones will differ.
        submitIdempotencyKey = null;
        if (sub) currentSubmission.value = sub;
        await syncAttemptStateFromServer(attempt.value.id).catch(reportSyncFailure);
        if (operation === generation && attempt.value && !isReadonly.value && !errorMsg.value)
          errorMsg.value = actT('submitConflict');
        return;
      }
    }
    if (err instanceof ApiError && [401, 403, 404].includes(err.status)) {
      reportSyncFailure(err);
      return;
    }
    if (
      attempt.value?.pluginCode === 'platform-assessment' &&
      isActiveAttempt(attempt.value) &&
      isMutationOutcomeUnknown(err)
    ) {
      submitPending.value = true;
      persistDraft(attempt.value);
      if (isOnline.value)
        await syncAttemptStateFromServer(attempt.value.id).catch(reportSyncFailure);
      return;
    }
    errorMsg.value = resolveErrorMessage(err, actT('submitError'));
  } finally {
    if (operation === generation) submitting.value = false;
  }
}

function reconcileResult(): void {
  const current = attempt.value;
  if (current && isReadonly.value && isOnline.value)
    void syncAttemptStateFromServer(current.id).catch(reportSyncFailure);
}

function handleOnline(): void {
  isOnline.value = true;
  if (isReadonly.value) {
    saveState.value = 'idle';
    reconcileResult();
    return;
  }
  if (submitPending.value && attempt.value) {
    const operation = generation;
    void syncAttemptStateFromServer(attempt.value.id)
      .then(() => {
        if (operation !== generation || isReadonly.value) return;
        saveState.value = 'idle';
        errorMsg.value = '';
        if (draftDirty) void saveDraftNow();
      })
      .catch(reportSyncFailure);
    return;
  }
  if (saveState.value === 'offline' || saveState.value === 'error') {
    if (attempt.value?.pluginCode === 'platform-quiz' && !draftDirty) {
      saveState.value = 'idle';
      return;
    }
    void saveDraftNow();
  }
}

function handleOffline(): void {
  isOnline.value = false;
  saveState.value = 'offline';
}

async function refreshPracticeHistory(): Promise<void> {
  const current = attempt.value;
  if (!orgId.value || !current || !hasPracticeHistory(current.pluginCode)) return;
  const operation = generation;
  const request = ++historyGeneration;
  historyRequest?.abort();
  historyRequest = new AbortController();
  practiceHistoryLoading.value = true;
  try {
    const res = await activityApi.analytics(
      orgId.value,
      {
        pluginCode: current.pluginCode,
        ...(current.participantPersonId && current.participantPersonId !== personId.value
          ? { personId: current.participantPersonId }
          : {}),
      },
      historyRequest.signal,
    );
    if (operation !== generation || request !== historyGeneration) return;
    practiceHistory.value = res.recentAttempts.filter((r) =>
      ['EVALUATED', 'COMPLETED', 'EXPIRED'].includes(String(r.state ?? '')),
    );
    practiceSummary.value = res.summary;
    practiceHistoryError.value = false;
  } catch {
    if (operation === generation && request === historyGeneration)
      practiceHistoryError.value = true;
  } finally {
    if (operation === generation && request === historyGeneration)
      practiceHistoryLoading.value = false;
  }
}

async function restartPractice(config: object): Promise<void> {
  if (!attempt.value || attempt.value.assignmentId || loading.value || submitting.value) return;
  const active = document.activeElement;
  const selection =
    active?.closest<HTMLElement>('[data-typing-selection]')?.dataset.typingSelection;
  const operation = generation + 1;
  await initAttempt({ ...config });
  await nextTick();
  if (
    !selection ||
    operation !== generation ||
    (document.activeElement && document.activeElement !== document.body)
  )
    return;
  const group = Array.from(
    (runner.value?.$el as HTMLElement | undefined)?.querySelectorAll('[data-typing-selection]') ??
      [],
  ).find((element) => element.getAttribute('data-typing-selection') === selection);
  group
    ?.querySelector<HTMLElement>(
      '[role="tab"][aria-selected="true"], input:checked, [data-dropdown-trigger]',
    )
    ?.focus({ preventScroll: true });
}

async function repeatPractice(): Promise<void> {
  const current = attempt.value;
  if (
    !current ||
    current.assignmentId ||
    !hasPracticeHistory(current.pluginCode) ||
    loading.value ||
    submitting.value
  )
    return;
  await initAttempt(undefined, current.id);
}

defineExpose({ restartPractice });

onMounted(() => {
  window.addEventListener('online', handleOnline);
  window.addEventListener('offline', handleOffline);
  void initAttempt();
});

onBeforeUnmount(() => {
  window.removeEventListener('online', handleOnline);
  window.removeEventListener('offline', handleOffline);
  generation += 1;
  clearAttemptResources();
});
</script>

<template>
  <AppPage
    ref="runner"
    :embedded="embedded"
    width="full"
    class="uact-runner"
  >
    <AppSkeleton
      v-if="loading"
      variant="card"
      :lines="3"
    />
    <div
      v-if="startUnavailable"
      class="uact-result"
    >
      <p role="status">{{ startUnavailable }}</p>
      <AppButton
        v-if="showClose"
        @click="emit('close')"
      >
        {{ i18n.global.t('common.back') }}
      </AppButton>
      <AppButton
        v-else
        :to="{
          name:
            router.hasRoute('education-student-home') && route.path.startsWith('/student/')
              ? 'education-student-home'
              : 'universal-activities',
        }"
      >
        {{ i18n.global.t('common.back') }}
      </AppButton>
    </div>
    <AppErrorState
      v-if="errorMsg || loadFailure"
      :message="errorMsg"
      :kind="loadFailure"
      :retry="!loading && (!attempt || (isReadonly && isOnline))"
      @retry="attempt ? reconcileResult() : initAttempt()"
    />
    <AppErrorState
      v-if="practiceHistoryError"
      :message="actT('typingHistoryError')"
      retry
      compact
      @retry="refreshPracticeHistory"
    />

    <template #header>
      <AppPageHeader
        :title="attempt?.activityTitle ?? actT('runnerTitle')"
        :heading-level="headingLevel ?? (embedded ? 2 : 1)"
        :title-visually-hidden="
          embedded && attempt?.pluginCode === 'platform-typing' && !attempt.assignmentId
        "
        size="m"
      >
        <template
          v-if="attempt"
          #status
        >
          <AppBadge variant="primary">
            {{ waitingForExpiry ? actT('expiredState') : attemptStateLabel(attempt.state) }}
          </AppBadge>
          <span
            v-if="!isReadonly && formattedTimeLeft !== null"
            class="uact-runner__timer"
            :class="{ 'is-urgent': secondsLeft !== null && secondsLeft <= 60 }"
          >
            {{ actT('timeRemaining') }}:
            <strong>{{ formattedTimeLeft }}</strong>
          </span>
        </template>
        <template
          v-if="attempt && (canSaveDraft || showClose || reviewTarget)"
          #actions
        >
          <AppButton
            v-if="reviewTarget"
            :to="reviewTarget"
            size="s"
            variant="secondary"
          >
            {{ actT('openReview') }}
          </AppButton>
          <AppButton
            v-if="canSaveDraft && attempt.pluginCode !== 'platform-quiz'"
            size="s"
            variant="secondary"
            @click="saveDraftNow"
          >
            {{ actT('saveDraft') }}
          </AppButton>
          <AppButton
            v-if="showClose"
            size="s"
            variant="ghost"
            @click="emit('close')"
          >
            {{ actT('cancelBtn') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>

    <template v-if="attempt">
      <div
        v-if="finishedOnTimeout"
        class="uact-result uact-result--expired"
        role="status"
      >
        <strong>{{ actT('timeExpiredNote') }}</strong>
      </div>
      <div
        v-if="submitting"
        class="uact-result"
        role="status"
      >
        {{ actT('submittingNote') }}
      </div>
      <div
        v-else-if="waitingForExpiry && !errorMsg"
        class="uact-result"
        role="status"
      >
        {{ actT(isOnline ? 'checkingResult' : 'checkResultOnline') }}
      </div>
      <div
        v-else-if="
          attempt.state === 'PENDING_REVIEW' ||
          (attempt.state === 'EXPIRED' && attempt.submittedAt && !attempt.evaluatedAt)
        "
        class="uact-result"
        role="status"
      >
        <strong>{{ actT('pendingReviewNote') }}</strong>
      </div>

      <div
        v-else-if="
          (attempt.state === 'EVALUATED' || (attempt.state === 'EXPIRED' && attempt.evaluatedAt)) &&
          attempt.resultsPublished === false &&
          attempt.percentage === null
        "
        class="uact-result"
        role="status"
      >
        {{ actT('pendingPublicationNote') }}
      </div>

      <div
        v-else-if="
          (attempt.state === 'EXPIRED' ||
            (['EVALUATED', 'COMPLETED'].includes(attempt.state) &&
              !hasPracticeHistory(attempt.pluginCode))) &&
          attempt.percentage !== null
        "
        class="uact-result"
      >
        <h2>
          {{ actT('scoreSummary') }}: {{ formatPercent(attempt.percentage, locale) }} ({{
            formatNumber(attempt.rawScore, locale)
          }}
          / {{ formatNumber(attempt.maxScore, locale) }})
        </h2>
        <p v-if="attempt.reviewNotes">{{ attempt.reviewNotes }}</p>
      </div>

      <ActivityRunnerStage
        :attempt="attempt"
        :initial-answers="initialAnswers"
        :flagged="flags"
        :submit-pending="submitPending"
        :readonly="isReadonly"
        :save-state="saveState"
        :typing-clock-busy="typingClockBusy"
        :is-online="isOnline"
        :submitting="submitting"
        :practice-history="practiceHistory"
        :practice-summary="practiceSummary"
        :practice-history-loading="practiceHistoryLoading"
        :practice-history-error="practiceHistoryError"
        @update:submission="onSubmissionUpdate"
        @submit="submitNow"
        @restart="restartPractice"
        @repeat="repeatPractice"
        @retry-sync="saveDraftNow"
        @typing-clock="changeTypingClock"
      />
    </template>
  </AppPage>
</template>

<style scoped>
.uact-runner__timer {
  padding: var(--space-4) var(--space-10);
  border-radius: var(--radius-control-s);
  border: var(--control-stroke) solid var(--border);
  background: var(--surface);
  font-variant-numeric: tabular-nums;
}
.uact-runner__timer.is-urgent {
  border-color: var(--danger);
  color: var(--danger);
}
.uact-result {
  padding: var(--space-12);
  border: var(--control-stroke) solid var(--accent);
  border-radius: var(--radius-control-m);
  background: var(--surface);
}
.uact-result--expired {
  border-color: var(--danger);
}
</style>
