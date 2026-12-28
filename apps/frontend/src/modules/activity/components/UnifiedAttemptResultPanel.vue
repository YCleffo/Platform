<script setup lang="ts">
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { ApiError } from '@/shared/api/errors';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AttemptResultBadge from './AttemptResultBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useOrganizationMutation } from '@/shared/composables/useOrganizationResource';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import { activityApi, type ActivityAttempt } from '../activityApi';
import { actT, attemptReasonLabel, attemptTransitionLabel } from '../activityI18n';

const { locale } = i18n.global;
const props = defineProps<{
  organizationId: string;
  attempt: ActivityAttempt;
  canReview?: boolean;
}>();

const emit = defineEmits<{
  updated: [attempt: ActivityAttempt];
  refresh: [];
}>();

interface QuestionDraft {
  pointsEarned: number | string;
  comment: string;
}

const drafts = reactive<Record<string, QuestionDraft>>({});
const reviewNotes = ref('');
const { busy, error, uncertain, run } = useOrganizationMutation(
  () => props.organizationId,
  () => props.attempt.id,
);
const conflict = computed(() => error.value instanceof ApiError && error.value.status === 409);
const saving = computed(() => busy.value || uncertain.value || conflict.value);
const reviewable = computed(
  () =>
    props.canReview &&
    ['SUBMITTED', 'PENDING_REVIEW', 'EVALUATED', 'COMPLETED', 'EXPIRED'].includes(
      props.attempt.state,
    ),
);
const publishable = computed(
  () =>
    ['EVALUATED', 'COMPLETED'].includes(props.attempt.state) ||
    (props.attempt.state === 'EXPIRED' && !!props.attempt.evaluatedAt),
);
const scoreErrors = ref<Record<string, string>>({});
const initial = ref('');
const snapshot = computed(() => JSON.stringify([reviewNotes.value, drafts]));
const dirty = computed(() => !!reviewable.value && snapshot.value !== initial.value);
const { discardOpen, confirmDiscard, requestDiscard } = useUnsavedChangesGuard(dirty);
const saved = ref(false);
watch(
  () => props.attempt.id,
  () => {
    saved.value = false;
  },
);

const breakdown = computed<Array<Record<string, unknown>>>(() => {
  const b = props.attempt.evaluation?.breakdown;
  return Array.isArray(b) ? b : [];
});

watch(
  () => props.attempt,
  (att) => {
    reviewNotes.value = att.reviewNotes ?? '';
    const list = Array.isArray(att.evaluation?.breakdown) ? att.evaluation.breakdown : [];
    for (const key of Object.keys(drafts)) {
      delete drafts[key];
    }
    for (const item of list) {
      const qid = String(item.questionId ?? '');
      if (!qid) continue;
      drafts[qid] = {
        pointsEarned: Number(item.pointsEarned ?? 0),
        comment: typeof item.comment === 'string' ? item.comment : '',
      };
    }
    initial.value = snapshot.value;
    scoreErrors.value = {};
  },
  { immediate: true },
);

watch(snapshot, () => {
  if (!dirty.value) return;
  saved.value = false;
  if (!uncertain.value && !conflict.value) error.value = null;
});

const reviewError = computed(() => {
  const failure = error.value;
  if (!failure) return undefined;
  if (conflict.value) return actT('reviewConflict');
  if (failure instanceof ApiError && failure.code === 'invalid_score_bounds')
    return actT('scoreInvalid');
  return resolveErrorMessage(failure, actT('saveError'));
});

async function reloadReview() {
  if (await requestDiscard()) emit('refresh');
}

function scoreError(item: Record<string, unknown>, draft: QuestionDraft): string {
  const points = draft.pointsEarned;
  const max = Number(item.maxPoints ?? 1);
  if (
    typeof points !== 'number' ||
    !Number.isFinite(points) ||
    points < 0 ||
    points > max ||
    Math.abs(points * 100 - Math.round(points * 100)) > 1e-8
  )
    return actT('questionScoreInvalid', { max: formatNumber(max, locale.value) });
  return '';
}

async function focusFirstError() {
  await nextTick();
  const id = Object.keys(scoreErrors.value)[0];
  if (id) document.getElementById('attempt-score-' + id)?.focus();
}

const isPendingReview = computed(() => props.attempt.state === 'PENDING_REVIEW');
const isPendingPublication = computed(
  () =>
    !props.canReview &&
    props.attempt.resultsPublished === false &&
    props.attempt.state === 'EVALUATED',
);

function formatAnswer(val: unknown, type?: unknown): string {
  if (type === 'true_false' && (val === 'true' || val === 'false'))
    return actT(val === 'true' ? 'trueLabel' : 'falseLabel');
  if (val === null || val === undefined || val === '') return '—';
  if (typeof val === 'boolean') return actT(val ? 'trueLabel' : 'falseLabel');
  if (typeof val === 'number') return formatNumber(val, locale.value);
  if (Array.isArray(val)) return val.map((value) => formatAnswer(value, type)).join(', ');
  if (typeof val === 'object') return JSON.stringify(val);
  return String(val);
}
function updateAttempt(action: () => Promise<ActivityAttempt>, showConfirmation = false) {
  if (!reviewable.value || !props.organizationId || saving.value) return;
  saved.value = false;
  return run(action, (updated) => {
    saved.value = showConfirmation;
    emit('updated', updated);
    if (showConfirmation && discardOpen.value) confirmDiscard();
  });
}
async function submitReview(publish: boolean) {
  if (!reviewable.value || saving.value || (!publish && props.attempt.resultsPublished)) return;
  scoreErrors.value = {};
  const questionReviews: Array<{ questionId: string; pointsEarned: number; comment: string }> = [];
  for (const item of breakdown.value) {
    const questionId = String(item.questionId ?? '');
    const draft = drafts[questionId];
    if (!questionId || !draft) continue;
    const message = scoreError(item, draft);
    if (message) scoreErrors.value[questionId] = message;
    else
      questionReviews.push({
        questionId,
        pointsEarned: Number(draft.pointsEarned),
        comment: draft.comment.trim(),
      });
  }
  if (Object.keys(scoreErrors.value).length) return focusFirstError();

  await updateAttempt(
    () =>
      activityApi.reviewAttempt(props.organizationId, props.attempt.id, {
        revision: props.attempt.revision,
        questionReviews: questionReviews.length > 0 ? questionReviews : undefined,
        rawScore: questionReviews.length === 0 ? Number(props.attempt.rawScore ?? 0) : undefined,
        reviewNotes: reviewNotes.value.trim(),
        publish,
      }),
    true,
  );
  const failure = error.value;
  if (failure instanceof ApiError && failure.code === 'invalid_score_bounds') {
    const questionId = failure.meta?.questionId;
    if (typeof questionId === 'string' && drafts[questionId]) {
      scoreErrors.value[questionId] = actT('scoreInvalid');
      await focusFirstError();
    }
  }
}

async function saveDraftAndLeave() {
  if (saving.value || props.attempt.resultsPublished) return;
  await submitReview(false);
  if (discardOpen.value) {
    // Invalid input or an unsuccessful write must keep the original attempt open.
    discardOpen.value = false;
    await focusFirstError();
  }
}

function togglePublish(publish: boolean) {
  if (dirty.value || !publishable.value) return;
  return updateAttempt(() =>
    activityApi.publishAttemptResults(
      props.organizationId,
      props.attempt.id,
      publish,
      props.attempt.revision,
    ),
  );
}

function regrade() {
  if (dirty.value) return;
  return updateAttempt(() =>
    activityApi.regradeAttempt(props.organizationId, props.attempt.id, {
      revision: props.attempt.revision,
    }),
  );
}
</script>

<template>
  <AppEntityPage
    class="uact-result-panel"
    :title="attempt.activityTitle"
    :heading-level="2"
    header-size="m"
  >
    <template #meta>
      {{ formatDateTime(attempt.submittedAt || attempt.startedAt, locale) }}
    </template>
    <template #status>
      <AttemptResultBadge
        :attempt="attempt"
        :pending-publication="isPendingPublication"
      />
      <AppBadge
        v-if="canReview"
        :variant="attempt.resultsPublished ? 'success' : 'neutral'"
      >
        {{ attempt.resultsPublished ? actT('publishedBadge') : actT('unpublishedBadge') }}
      </AppBadge>
    </template>

    <p
      v-if="canReview && !reviewable"
      class="uact-result-panel__notice"
    >
      {{ actT('reviewUnavailable') }}
    </p>
    <p
      v-else-if="isPendingReview"
      class="uact-result-panel__notice uact-result-panel__notice--warn"
    >
      {{ actT('pendingReviewNote') }}
    </p>
    <p
      v-else-if="isPendingPublication"
      class="uact-result-panel__notice"
    >
      {{ actT('pendingPublicationNote') }}
    </p>

    <AppMetricGrid
      v-if="!isPendingPublication && (!canReview || reviewable)"
      density="compact"
    >
      <AppMetricCard
        :label="actT('activityPointsLabel')"
        :value="`${formatNumber(attempt.rawScore, locale)} / ${formatNumber(attempt.maxScore, locale)}`"
      />
      <AppMetricCard
        :label="actT('completionPercentLabel')"
        :value="formatPercent(attempt.percentage, locale)"
        :description="`${actT('passingThresholdLabel')}: ${formatPercent(attempt.passingScorePercent ?? 60, locale)}`"
      />
    </AppMetricGrid>

    <p
      v-if="!attempt.canRevealAnswers && !canReview && !isPendingPublication"
      class="uact-result-panel__notice"
    >
      {{ actT('answersHiddenNote') }}
    </p>

    <div
      v-if="breakdown.length > 0 && !isPendingPublication"
      class="uact-result-panel__breakdown"
    >
      <article
        v-for="(item, idx) in breakdown"
        :key="String(item.questionId || idx)"
        class="uact-breakdown-item"
        :class="{
          'uact-breakdown-item--correct': item.correct === true,
          'uact-breakdown-item--incorrect': item.correct === false,
          'uact-breakdown-item--pending': item.pendingReview === true,
        }"
      >
        <div class="uact-breakdown-item__top">
          <div class="uact-breakdown-item__q">
            <span class="uact-breakdown-item__num">#{{ idx + 1 }}</span>
            <span>{{ item.prompt || item.questionId }}</span>
            <AppBadge
              v-if="item.partial"
              variant="warning"
            >
              {{ actT('partialCreditBadge') }}
            </AppBadge>
            <AppBadge
              v-if="item.pendingReview"
              variant="warning"
            >
              {{ actT('manualReviewBadge') }}
            </AppBadge>
          </div>
          <strong class="uact-breakdown-item__pts">
            {{ formatNumber(Number(item.pointsEarned ?? 0), locale) }} /
            {{ formatNumber(Number(item.maxPoints ?? 1), locale) }} {{ actT('pointsLabel') }}
          </strong>
        </div>

        <div class="uact-breakdown-item__answers">
          <div>
            <span class="uact-muted">{{ actT('studentAnswerLabel') }}:</span>
            <span>{{ formatAnswer(item.actual, item.questionType) }}</span>
          </div>
          <div v-if="item.expected !== undefined">
            <span class="uact-muted">{{ actT('correctAnswerLabel') }}:</span>
            <span>{{ formatAnswer(item.expected, item.questionType) }}</span>
          </div>
          <p
            v-if="item.explanation"
            class="uact-breakdown-item__exp"
          >
            {{ actT('explanationLabel') }}: {{ item.explanation }}
          </p>
          <p
            v-if="item.comment && !canReview"
            class="uact-breakdown-item__comment"
          >
            {{ actT('teacherCommentLabel') }}: {{ item.comment }}
          </p>
        </div>

        <div
          v-if="reviewable && item.questionId && drafts[String(item.questionId)]"
          class="uact-breakdown-item__review-row"
        >
          <AppInput
            :id="`attempt-score-${item.questionId}`"
            v-model.number="drafts[String(item.questionId)]!.pointsEarned"
            class="uact-score-input"
            :label="`${actT('questionScoreLabel')} (0\u2013${item.maxPoints ?? 1})`"
            type="number"
            size="s"
            required
            step="0.01"
            :disabled="busy"
            :error="scoreErrors[String(item.questionId)]"
            @update:model-value="delete scoreErrors[String(item.questionId)]"
            min="0"
            :max="Number(item.maxPoints ?? 1)"
          />
          <AppInput
            :id="`attempt-comment-${item.questionId}`"
            v-model="drafts[String(item.questionId)]!.comment"
            class="uact-comment-input"
            :disabled="busy"
            :label="actT('teacherCommentLabel')"
          />
        </div>
      </article>
    </div>

    <div
      v-if="attempt.reviewNotes && !canReview && !isPendingPublication"
      class="uact-result-panel__feedback"
    >
      <strong>{{ actT('overallFeedbackLabel') }}:</strong>
      <p>{{ attempt.reviewNotes }}</p>
    </div>

    <section
      v-if="reviewable"
      class="uact-result-panel__grader"
    >
      <AppInput
        id="attempt-review-notes"
        v-model="reviewNotes"
        :disabled="busy"
        :label="actT('overallFeedbackLabel')"
        multiline
        :rows="3"
      />

      <AppErrorState
        inline
        :message="reviewError"
        :retry="uncertain || conflict"
        :retry-label="i18n.global.t('common.refresh')"
        @retry="reloadReview"
      />
      <p
        v-if="saved"
        role="status"
        class="uact-success"
      >
        {{ actT('saveReviewSuccess') }}
      </p>

      <div class="uact-result-panel__actions">
        <AppButton
          :disabled="saving"
          variant="primary"
          @click="void submitReview(true)"
        >
          {{ actT('saveAndPublish') }}
        </AppButton>
        <AppButton
          v-if="!attempt.resultsPublished"
          :disabled="saving"
          variant="secondary"
          @click="void submitReview(false)"
        >
          {{ actT('saveDraftReview') }}
        </AppButton>
        <AppButton
          v-if="publishable"
          :disabled="saving || dirty"
          variant="secondary"
          @click="void togglePublish(!attempt.resultsPublished)"
        >
          {{ attempt.resultsPublished ? actT('unpublishResultsBtn') : actT('publishResultsBtn') }}
        </AppButton>
        <AppButton
          :disabled="saving || dirty"
          variant="ghost"
          @click="void regrade()"
        >
          {{ actT('regradeBtn') }}
        </AppButton>
      </div>
    </section>

    <section
      v-if="attempt.resultHistory && attempt.resultHistory.length > 0"
      class="uact-result-panel__history"
    >
      <h3>{{ actT('resultHistoryTitle') }}</h3>
      <ul class="uact-history-list">
        <li
          v-for="ev in attempt.resultHistory"
          :key="ev.id"
          class="uact-history-item"
        >
          <span class="uact-history-item__reason">{{ attemptReasonLabel(ev.reason) }}</span>
          <span class="uact-muted">
            {{ attemptTransitionLabel(ev.fromState, ev.toState) }}
          </span>
          <span
            v-if="ev.metadata && ev.metadata.newScore !== undefined"
            class="uact-history-item__score"
          >
            {{ formatAnswer(ev.metadata.previousScore) }} → {{ formatAnswer(ev.metadata.newScore) }}
          </span>
          <span class="uact-muted">{{ formatDateTime(ev.createdAt, locale) }}</span>
        </li>
      </ul>
    </section>
  </AppEntityPage>
  <AppUnsavedChangesDialog
    v-model="discardOpen"
    :busy="busy"
    :save-label="
      !attempt.resultsPublished && !conflict && !uncertain ? actT('saveDraftAndLeave') : undefined
    "
    @save="saveDraftAndLeave"
    @discard="confirmDiscard"
  />
</template>

<style scoped>
.uact-result-panel__notice {
  margin: 0;
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-control-s);
  background: var(--surface-2);
  border: var(--control-stroke) solid var(--border);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
}

.uact-result-panel__notice--warn {
  border-color: var(--warning);
}

.uact-result-panel__breakdown {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}

.uact-breakdown-item {
  padding: var(--space-16);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  display: flex;
  flex-direction: column;
  gap: var(--space-10);
}

.uact-breakdown-item--correct {
  border-left: var(--status-stripe-width) solid var(--success);
}

.uact-breakdown-item--incorrect {
  border-left: var(--status-stripe-width) solid var(--danger);
}

.uact-breakdown-item--pending {
  border-left: var(--status-stripe-width) solid var(--warning);
}

.uact-breakdown-item__top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-12);
  flex-wrap: wrap;
}

.uact-breakdown-item__q {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  font-weight: var(--type-h3-weight);
  flex-wrap: wrap;
}

.uact-breakdown-item__num {
  color: var(--text-2);
}

.uact-breakdown-item__answers {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
}

.uact-breakdown-item__exp,
.uact-breakdown-item__comment {
  margin: var(--space-4) 0 0;
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
  color: var(--text-2);
}

.uact-breakdown-item__review-row {
  display: flex;
  gap: var(--space-12);
  flex-wrap: wrap;
  padding-top: var(--space-8);
  border-top: var(--control-stroke) dashed var(--border);
}

.uact-result-panel__grader {
  padding: var(--space-16);
  border-radius: var(--radius-control-s);
  background: var(--surface-2);
  border: var(--control-stroke) solid var(--border);
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}

.uact-result-panel__actions {
  display: flex;
  gap: var(--space-8);
  flex-wrap: wrap;
}

.uact-score-input {
  width: 110px;
}

.uact-comment-input {
  flex: 1;
  min-width: 220px;
}

.uact-result-panel__history h3 {
  margin: 0 0 var(--space-8);
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
}

.uact-history-list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.uact-history-item {
  display: flex;
  gap: var(--space-12);
  flex-wrap: wrap;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  padding: var(--space-6) var(--space-10);
  border-radius: var(--radius-control-xs);
  background: var(--surface-2);
}

.uact-history-item__reason {
  font-weight: var(--type-h3-weight);
}

.uact-muted {
  color: var(--text-2);
}

.uact-success {
  margin: 0;
  color: var(--success-text);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
}
</style>
