<script setup lang="ts">
import { chatApi } from '@/modules/chat/chatApi';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { activityApi, type ActivityAttempt, type ActivityFinishedResult } from './activityApi';
import { actT } from './activityI18n';
import { loadLocalDraft, removeLocalDraft, saveLocalDraft } from './draftStorage';
import ActivityRunnerStage from './ActivityRunnerStage.vue';
import { isActiveAttempt, useActivityCountdown } from './useActivityCountdown';

const { locale } = i18n.global;
const props = defineProps<{
  activityId?: string;
  attemptId?: string;
  assignmentId?: string;
  organizationId?: string;
  participantPersonId?: string;
  embedded?: boolean;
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

const orgId = ref('');
const personId = ref('');
const attempt = ref<ActivityAttempt | null>(null);
const runner = ref<HTMLElement | null>(null);
const loading = ref(true);
const submitting = ref(false);
const errorMsg = ref('');
const statusMsg = ref('');
const saveState = ref<'idle' | 'saving' | 'saved' | 'offline' | 'conflict' | 'error'>('idle');
const isOnline = ref(typeof navigator !== 'undefined' ? navigator.onLine : true);
const currentSubmission = ref<Record<string, unknown>>({});
const initialAnswers = ref<Record<string, unknown>>({});
const currentTelemetry = ref<Record<string, unknown>>({});
const typingHistory = ref<Array<Record<string, unknown>>>([]);
const typingHistoryError = ref(false);
let historyGeneration = 0;

let autosaveTimer: ReturnType<typeof setTimeout> | null = null;
let draftInFlight: Promise<void> | null = null;
let draftDirty = false;
let unsubRealtime: (() => void) | null = null;
let tabChannel: BroadcastChannel | null = null;
let submitIdempotencyKey: string | null = null;
let generation = 0;
let finishedRevision: number | null = null;
const tabId =
  typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID() : String(Math.random());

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

function restoreSubmission(
  current: ActivityAttempt,
  answers = answerPayload(current.answers),
): void {
  initialAnswers.value = answers;
  currentSubmission.value = current.pluginCode === 'platform-typing' ? answers : { answers };
  currentTelemetry.value = current.telemetry;
}

const countdown = useActivityCountdown({
  attempt,
  onExpire: (attemptId) => {
    if (autosaveTimer) {
      clearTimeout(autosaveTimer);
      autosaveTimer = null;
    }
    void syncAttemptStateFromServer(attemptId).catch(reportSyncFailure);
  },
});
const { secondsLeft, formattedTimeLeft, isDeadlineReached } = countdown;

const isReadonly = computed(
  () => attempt.value !== null && (!isActiveAttempt(attempt.value) || isDeadlineReached.value),
);

function activeSessionKey(oid: string, pid: string, aid: string, asgnId?: string): string {
  return `uact_active:${oid}:${pid}:${aid}:${asgnId ?? 'practice'}`;
}

function readStoredAttemptId(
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

function storeActiveAttemptId(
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

function clearStoredAttemptId(oid: string, pid: string, aid: string, asgnId?: string): void {
  try {
    sessionStorage.removeItem(activeSessionKey(oid, pid, aid, asgnId));
  } catch {
    // Ignore storage errors
  }
}

function setupTabChannel(attId: string): void {
  tabChannel?.close();
  tabChannel = null;
  if (typeof BroadcastChannel === 'undefined') return;
  tabChannel = new BroadcastChannel(`uact_attempt_${attId}`);
  tabChannel.onmessage = (ev: MessageEvent) => {
    const msg = ev.data as { type?: string; tabId?: string; revision?: number } | null;
    if (!msg || msg.tabId === tabId) return;
    if (msg.type === 'revision_updated' || msg.type === 'attempt_submitted') {
      saveState.value = 'conflict';
      void syncAttemptStateFromServer(attId).catch(reportSyncFailure);
    }
  };
}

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
      feedback: att.evaluation?.feedback,
    });
  }
}

function reportSyncFailure(error: unknown): void {
  saveState.value = navigator.onLine ? 'error' : 'offline';
  errorMsg.value = error instanceof Error ? error.message : actT('saveError');
}

async function syncAttemptStateFromServer(attId: string): Promise<void> {
  const operation = generation;
  if (!orgId.value || attempt.value?.id !== attId) return;
  let fresh: ActivityAttempt;
  try {
    fresh = await activityApi.getAttempt(orgId.value, attId);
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
  countdown.syncMonotonicDeadline(fresh);
  restoreSubmission(fresh);
  if (!isActiveAttempt(fresh) && personId.value) {
    clearStoredAttemptId(
      orgId.value,
      personId.value,
      fresh.activityId,
      fresh.assignmentId ?? undefined,
    );
    void removeLocalDraft(orgId.value, personId.value, fresh.id);
    if (fresh.pluginCode === 'platform-typing') void refreshTypingHistory();
    emitFinishedIfFinalized(fresh);
  }
}

function clearAttemptResources(): void {
  countdown.stop();
  if (autosaveTimer) clearTimeout(autosaveTimer);
  autosaveTimer = null;
  draftInFlight = null;
  draftDirty = false;
  unsubRealtime?.();
  unsubRealtime = null;
  tabChannel?.close();
  tabChannel = null;
}

async function initAttempt(restartConfig?: Record<string, unknown>): Promise<void> {
  const operation = ++generation;
  const selectedAttemptId = restartConfig ? undefined : resolvedAttemptId.value;
  const activityId = props.activityId ?? attempt.value?.activityId;
  const assignmentId = resolvedAssignmentId.value;
  clearAttemptResources();
  countdown.reset();
  submitIdempotencyKey = null;
  finishedRevision = null;
  saveState.value = 'idle';
  submitting.value = false;
  loading.value = true;
  errorMsg.value = '';
  statusMsg.value = '';
  typingHistory.value = [];
  typingHistoryError.value = false;
  attempt.value = null;
  try {
    let organization = props.organizationId ?? '';
    let person = props.participantPersonId ?? '';
    if (!organization || !person) {
      const context = await chatApi.listOrganizations();
      organization ||= context.items[0]?.id ?? '';
      person ||= context.personId;
    }
    if (operation !== generation) return;
    if (!organization) throw new Error('Organization context is unavailable');

    let current: ActivityAttempt | undefined;
    if (selectedAttemptId) {
      current = await activityApi.getAttempt(organization, selectedAttemptId);
    } else if (activityId) {
      const storedId =
        person && !restartConfig
          ? readStoredAttemptId(organization, person, activityId, assignmentId)
          : null;
      if (storedId) {
        try {
          const stored = await activityApi.getAttempt(organization, storedId);
          if (isActiveAttempt(stored)) current = stored;
        } catch (error) {
          if (operation !== generation) return;
          if (!(error instanceof ApiError && error.status === 404)) throw error;
        }
        if (operation !== generation) return;
        if (!current) clearStoredAttemptId(organization, person, activityId, assignmentId);
      }

      if (!current) {
        const config = restartConfig ?? props.initialConfig;
        current = await activityApi.startAttempt(organization, activityId, {
          assignmentId,
          resumeActive: !restartConfig,
          ...(!assignmentId && config ? { config } : {}),
        });
      }
    } else {
      throw new Error('Activity ID or Attempt ID is required');
    }

    if (operation !== generation) return;
    if (assignmentId && current.assignmentId !== assignmentId) {
      throw new Error(actT('loadError'));
    }
    const local =
      person && isActiveAttempt(current)
        ? await loadLocalDraft(organization, person, current.id)
        : null;
    if (operation !== generation) return;

    orgId.value = organization;
    personId.value = person;
    attempt.value = current;
    restoreSubmission(
      current,
      local && local.revision >= current.revision ? local.answers : undefined,
    );
    countdown.syncMonotonicDeadline(current);
    setupTabChannel(current.id);

    if (person) {
      if (isActiveAttempt(current)) {
        storeActiveAttemptId(
          organization,
          person,
          current.activityId,
          current.id,
          current.assignmentId ?? undefined,
        );
      } else {
        clearStoredAttemptId(
          organization,
          person,
          current.activityId,
          current.assignmentId ?? undefined,
        );
        void removeLocalDraft(organization, person, current.id);
      }
      unsubRealtime = realtimeClient.subscribe(`user:${person}`, (event) => {
        const currentId = attempt.value?.id;
        if (
          currentId &&
          ['activity.attempt.evaluated', 'activity.attempt.results_published'].includes(
            event.eventType,
          ) &&
          event.payload.attemptId === currentId
        ) {
          void syncAttemptStateFromServer(currentId).catch(reportSyncFailure);
        }
      });
    }

    if (!selectedAttemptId && isActiveAttempt(current)) {
      emit('started', current.id);
      if (!props.embedded && router && route && route.query.attemptId !== current.id) {
        void router.replace({ query: { ...route.query, attemptId: current.id } });
      }
    }
    countdown.start();
    if (current.pluginCode === 'platform-typing') void refreshTypingHistory();
  } catch (error) {
    if (operation === generation) {
      errorMsg.value = error instanceof Error ? error.message : 'Failed to load activity';
    }
  } finally {
    if (operation === generation) loading.value = false;
  }
}

watch(
  [
    () => props.organizationId,
    () => props.participantPersonId,
    () => props.activityId,
    resolvedAssignmentId,
    coreAdminSessionEpoch,
    resolvedAttemptId,
  ],
  (next, previous) => {
    // A route can reflect a freshly started attempt without triggering a duplicate read.
    if (
      next[5] &&
      next[5] === attempt.value?.id &&
      next.slice(0, 5).every((value, index) => value === previous[index])
    )
      return;
    void initAttempt();
  },
);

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
  if (!current || isReadonly.value || !orgId.value || submitting.value) return;
  currentSubmission.value = submission;
  currentTelemetry.value = telemetry;
  draftDirty = true;

  if (personId.value) {
    void saveLocalDraft(
      orgId.value,
      personId.value,
      current.id,
      current.revision,
      answerPayload(submission),
    );
  }
  if (!isOnline.value) {
    saveState.value = 'offline';
    return;
  }
  queueDraftSave();
}

async function saveDraftNow(): Promise<void> {
  const current = attempt.value;
  if (!current || isReadonly.value || submitting.value || draftInFlight) return;
  if (!isOnline.value) {
    saveState.value = 'offline';
    return;
  }
  const operation = generation;
  draftDirty = false;
  saveState.value = 'saving';
  const run = (async () => {
    try {
      const response = await activityApi.saveDraft(orgId.value, current.id, {
        answers: answerPayload(currentSubmission.value),
        telemetry: currentTelemetry.value,
        revision: current.revision,
      });
      if (operation !== generation || !attempt.value || response.revision < attempt.value.revision)
        return;

      attempt.value.revision = response.revision;
      if (response.remainingSeconds !== undefined || response.serverNow) {
        countdown.syncMonotonicDeadline({
          state: attempt.value.state,
          expiresAt: attempt.value.expiresAt,
          remainingSeconds: response.remainingSeconds,
          serverNow: response.serverNow,
        });
      }
      if (draftDirty && personId.value) {
        void saveLocalDraft(
          orgId.value,
          personId.value,
          current.id,
          response.revision,
          answerPayload(currentSubmission.value),
        );
      }
      saveState.value = 'saved';
      statusMsg.value = actT('revisionSynced');
      tabChannel?.postMessage({ type: 'revision_updated', revision: response.revision, tabId });
      if (draftDirty && !submitting.value) queueDraftSave();
    } catch (error) {
      if (operation !== generation) return;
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
        if (error.code === 'revision_conflict') {
          saveState.value = 'conflict';
          statusMsg.value = actT('multiTabConflict');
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
  if (!attempt.value || isReadonly.value || submitting.value) return;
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
  if (!submitIdempotencyKey) {
    submitIdempotencyKey =
      typeof crypto !== 'undefined' && crypto.randomUUID
        ? crypto.randomUUID()
        : `${attempt.value.id}-${Date.now()}`;
  }

  try {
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
    tabChannel?.postMessage({ type: 'attempt_submitted', tabId });
    if (personId.value) {
      clearStoredAttemptId(
        orgId.value,
        personId.value,
        attempt.value.activityId,
        attempt.value.assignmentId ?? undefined,
      );
      void removeLocalDraft(orgId.value, personId.value, attempt.value.id);
    }
    if (attempt.value.pluginCode === 'platform-typing') {
      void refreshTypingHistory();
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
        await syncAttemptStateFromServer(attempt.value.id).catch(reportSyncFailure);
        return;
      }
    }
    errorMsg.value = err instanceof Error ? err.message : 'Submit failed';
  } finally {
    if (operation === generation) submitting.value = false;
  }
}

function handleOnline(): void {
  isOnline.value = true;
  if (saveState.value === 'offline' || saveState.value === 'error') {
    void saveDraftNow();
  }
}

function handleOffline(): void {
  isOnline.value = false;
  saveState.value = 'offline';
}

async function refreshTypingHistory(): Promise<void> {
  if (!orgId.value) return;
  const operation = generation;
  const request = ++historyGeneration;
  try {
    const res = await activityApi.analytics(orgId.value, { pluginCode: 'platform-typing' });
    if (operation !== generation || request !== historyGeneration) return;
    typingHistory.value = res.recentAttempts.filter((r) =>
      ['EVALUATED', 'COMPLETED', 'EXPIRED'].includes(String(r.state ?? '')),
    );
    typingHistoryError.value = false;
  } catch {
    if (operation === generation && request === historyGeneration) typingHistoryError.value = true;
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
  const group = Array.from(runner.value?.querySelectorAll('[data-typing-selection]') ?? []).find(
    (element) => element.getAttribute('data-typing-selection') === selection,
  );
  group
    ?.querySelector<HTMLElement>('[role="tab"][aria-selected="true"], input:checked')
    ?.focus({ preventScroll: true });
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
  <section
    ref="runner"
    class="uact-runner"
  >
    <AppSkeleton
      v-if="loading"
      variant="card"
      :lines="3"
    />
    <AppErrorState
      v-if="errorMsg"
      :message="errorMsg"
    />
    <AppErrorState
      v-if="typingHistoryError"
      :message="actT('typingHistoryError')"
      retry
      compact
      @retry="refreshTypingHistory"
    />

    <template v-if="attempt">
      <AppPageHeader
        class="uact-runner__head"
        :title="attempt.activityTitle"
        :heading-level="embedded ? 2 : 1"
        :title-visually-hidden="
          embedded && attempt.pluginCode === 'platform-typing' && !attempt.assignmentId
        "
        size="m"
      >
        <template #status>
          <AppBadge variant="primary">{{ attempt.state }}</AppBadge>
          <span
            v-if="formattedTimeLeft !== null"
            class="uact-runner__timer"
            :class="{ 'is-urgent': secondsLeft !== null && secondsLeft <= 60 }"
          >
            {{ actT('timeRemaining') }}:
            <strong>{{ formattedTimeLeft }}</strong>
          </span>
        </template>
        <template
          v-if="!isReadonly || showClose"
          #actions
        >
          <div class="uact-runner__btns">
            <AppButton
              v-if="!isReadonly"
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
          </div>
        </template>
      </AppPageHeader>

      <div
        v-if="submitting"
        class="uact-result"
        role="status"
      >
        {{ actT('submittingNote') }}
      </div>
      <div
        v-else-if="attempt.state === 'PENDING_REVIEW'"
        class="uact-result"
        role="status"
      >
        <strong>{{ actT('pendingReviewNote') }}</strong>
      </div>

      <div
        v-else-if="
          attempt.state === 'EVALUATED' &&
          attempt.resultsPublished === false &&
          attempt.percentage === null
        "
        class="uact-result"
        role="status"
      >
        {{ actT('pendingPublicationNote') }}
      </div>

      <div
        v-else-if="attempt.state === 'EXPIRED'"
        class="uact-result uact-result--expired"
      >
        <strong>{{ actT('timeExpiredNote') }}</strong>
        <p v-if="attempt.percentage !== null">
          {{ actT('scoreSummary') }}: {{ formatPercent(attempt.percentage, locale) }} ({{
            formatNumber(attempt.rawScore, locale)
          }}
          / {{ formatNumber(attempt.maxScore, locale) }})
        </p>
      </div>

      <div
        v-else-if="
          (attempt.state === 'EVALUATED' || attempt.state === 'COMPLETED') &&
          attempt.pluginCode !== 'platform-typing' &&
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
        <p v-if="attempt.evaluation?.feedback">{{ attempt.evaluation.feedback }}</p>
      </div>

      <ActivityRunnerStage
        :attempt="attempt"
        :initial-answers="initialAnswers"
        :readonly="isReadonly"
        :save-state="saveState"
        :is-online="isOnline"
        :submitting="submitting"
        :typing-history="typingHistory"
        @update:submission="onSubmissionUpdate"
        @submit="submitNow"
        @restart="restartPractice"
        @retry-sync="saveDraftNow"
      />
    </template>
  </section>
</template>

<style scoped>
.uact-runner {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  padding: var(--space-16);
}
.uact-runner__timer {
  padding: var(--space-4) var(--space-10);
  border-radius: var(--radius-control-s);
  border: 1px solid var(--border);
  background: var(--surface);
  font-variant-numeric: tabular-nums;
}
.uact-runner__timer.is-urgent {
  border-color: var(--danger);
  color: var(--danger);
}
.uact-runner__btns {
  display: flex;
  align-items: center;
  gap: var(--space-10);
}
.uact-result {
  padding: var(--space-12);
  border: 1px solid var(--accent);
  border-radius: var(--radius-control-m);
  background: var(--surface);
}
.uact-result--expired {
  border-color: var(--danger);
}
</style>
