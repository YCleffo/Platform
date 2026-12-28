<script setup lang="ts">
import { AppIcon } from '@/shared/ui/icons';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import MediaPlayer from '@/shared/ui/media/MediaPlayer.vue';
import { assessmentMedia } from '../assessmentMedia';
import { isAssessmentQuestionType, type AssessmentQuestionView } from '../assessmentTypes';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AssessmentAnswerField from '../components/AssessmentAnswerField.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import { actT } from '../activityI18n';
import { formatNumber } from '@/shared/formatting/number';
const { t, locale } = useI18n();

interface BreakdownItem {
  questionId?: string;
  correct?: boolean | null;
  partial?: boolean;
  pointsEarned?: number;
  earnedPoints?: number;
  maxPoints?: number;
  expected?: unknown;
  correctAnswer?: unknown;
  explanation?: string;
  comment?: string | null;
}

const props = defineProps<{
  exercise: Record<string, unknown>;
  flagged?: Record<string, boolean>;
  submitPending?: boolean;
  initialAnswers?: Record<string, unknown>;
  readonly?: boolean;
  preview?: boolean;
  saveState?: 'idle' | 'saving' | 'saved' | 'offline' | 'conflict' | 'error';
  isOnline?: boolean;
  submitting?: boolean;
  evaluation?: {
    breakdown?: BreakdownItem[];
    feedback?: string;
  } | null;
}>();

const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  submit: [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  'retry-sync': [];
}>();

const questions = computed<AssessmentQuestionView[]>(() =>
  Array.isArray(props.exercise.questions)
    ? (props.exercise.questions as AssessmentQuestionView[])
    : [],
);

const answers = ref<Record<string, unknown>>({ ...(props.initialAnswers ?? {}) });
const currentIndex = ref(0);
const visited = ref<Record<string, boolean>>({});
const markedQuestions = ref<Record<string, boolean>>({});
watch(
  [questions, () => props.flagged],
  ([items, state]) => {
    if (!state) return;
    markedQuestions.value = Object.fromEntries(
      items.filter((item) => state[item.id] === true).map((item) => [item.id, true]),
    );
  },
  { immediate: true },
);
const showSubmitConfirm = ref(false);

watch(
  () => props.initialAnswers,
  (next) => {
    if (next && typeof next === 'object') {
      answers.value = { ...next };
    }
  },
);

watch(
  [questions, currentIndex],
  ([qs, idx]) => {
    const q = qs[idx];
    if (q && !visited.value[q.id]) {
      visited.value = { ...visited.value, [q.id]: true };
    }
  },
  { immediate: true },
);

const currentQuestion = computed<AssessmentQuestionView | null>(
  () => questions.value[currentIndex.value] ?? null,
);

const questionMedia = computed(() => assessmentMedia(currentQuestion.value?.content.media));
function isAnswered(qid: string): boolean {
  const val = answers.value[qid];
  if (val === undefined || val === null || (typeof val === 'string' && val.trim() === ''))
    return false;
  if (Array.isArray(val)) return val.length > 0;
  if (typeof val === 'object') {
    const vals = Object.values(val as Record<string, unknown>);
    return vals.some((v) => v !== undefined && v !== null && String(v).trim() !== '');
  }
  return true;
}

const answeredCount = computed(() =>
  questions.value.reduce((acc, q) => (isAnswered(q.id) ? acc + 1 : acc), 0),
);

const skippedCount = computed(() =>
  questions.value.reduce((acc, q) => (visited.value[q.id] && !isAnswered(q.id) ? acc + 1 : acc), 0),
);

const unansweredCount = computed(() => Math.max(0, questions.value.length - answeredCount.value));

const flaggedCount = computed(() =>
  questions.value.reduce((acc, q) => (markedQuestions.value[q.id] ? acc + 1 : acc), 0),
);

const progressPercent = computed(() =>
  questions.value.length > 0 ? Math.round((answeredCount.value / questions.value.length) * 100) : 0,
);

const feedback = computed(() => {
  const id = currentQuestion.value?.id;
  return id ? props.evaluation?.breakdown?.find((item) => item.questionId === id) : undefined;
});

function toggleFlag(qid: string): void {
  if (props.readonly || props.submitting) return;
  markedQuestions.value = { ...markedQuestions.value, [qid]: !markedQuestions.value[qid] };
  updateSubmission();
}

function goToQuestion(idx: number): void {
  if (idx >= 0 && idx < questions.value.length) {
    currentIndex.value = idx;
  }
}

function setAnswer(questionId: string, value: unknown) {
  if (props.readonly) return;
  answers.value = { ...answers.value, [questionId]: value };
  updateSubmission();
}

function updateSubmission() {
  emit(
    'update:submission',
    { answers: answers.value },
    { flagged: markedQuestions.value, currentIndex: currentIndex.value },
  );
}

function requestSubmit(): void {
  if (props.readonly || props.submitting) return;
  showSubmitConfirm.value = true;
}

function confirmSubmit(): void {
  if (props.readonly || props.submitting) return;
  showSubmitConfirm.value = false;
  emit(
    'submit',
    { answers: answers.value },
    {
      flagged: markedQuestions.value,
      currentIndex: currentIndex.value,
    },
  );
}
</script>

<template>
  <div class="uact-assess">
    <p
      v-if="submitPending && !readonly"
      class="uact-assess__banner uact-assess__banner--offline"
      role="alert"
    >
      {{ actT('submitPending') }}
    </p>
    <!-- Offline banner -->
    <div
      v-if="!preview && !readonly && (isOnline === false || saveState === 'offline')"
      class="uact-assess__banner uact-assess__banner--offline"
      role="status"
    >
      <span>{{ actT('offlineBanner') }}</span>
      <AppButton
        v-if="isOnline"
        size="s"
        variant="secondary"
        @click="emit('retry-sync')"
      >
        {{ actT('retrySync') }}
      </AppButton>
    </div>

    <!-- Conflict banner -->
    <div
      v-else-if="saveState === 'conflict'"
      class="uact-assess__banner uact-assess__banner--conflict"
      role="status"
    >
      <span>{{ actT('multiTabConflict') }}</span>
    </div>

    <!-- Progress + Save Status Bar -->
    <div class="uact-assess__progress-bar-wrap">
      <div class="uact-assess__progress-meta">
        <span>
          {{ actT('answeredCount') }}:
          <strong>{{ answeredCount }}</strong>
          / {{ questions.length }}
          <template v-if="skippedCount > 0">
            · {{ actT('skippedCount') }}:
            <strong>{{ skippedCount }}</strong>
          </template>
          <template v-if="flaggedCount > 0">
            · {{ actT('flaggedCount') }}:
            <strong>{{ flaggedCount }}</strong>
          </template>
        </span>
        <span
          v-if="!preview && !readonly && saveState !== 'idle'"
          class="uact-assess__save-pill"
          :class="`uact-assess__save-pill--${saveState ?? 'idle'}`"
        >
          <template v-if="saveState === 'saving'">{{ actT('saving') }}</template>
          <template v-else-if="saveState === 'saved'">{{ actT('saved') }}</template>
          <template v-else-if="saveState === 'error'">{{ actT('saveError') }}</template>
        </span>
      </div>
      <AppProgress
        :label="t('common.progress')"
        :value="progressPercent"
      />
    </div>

    <!-- Question Navigator -->
    <nav
      v-if="questions.length > 1"
      class="uact-assess__nav"
      :aria-label="actT('questionNavigator')"
    >
      <AppButton
        v-for="(q, idx) in questions"
        :key="q.id"
        size="s"
        :variant="idx === currentIndex ? 'primary' : 'secondary'"
        class="uact-assess__pill"
        :class="{
          'is-answered': isAnswered(q.id),
          'is-skipped': visited[q.id] && !isAnswered(q.id) && idx !== currentIndex,
          'is-flagged': !!markedQuestions[q.id],
        }"
        :aria-current="idx === currentIndex ? 'step' : undefined"
        :label="
          [
            actT('questionOf') + ' ' + (idx + 1),
            isAnswered(q.id)
              ? actT('answeredLabel')
              : visited[q.id] && idx !== currentIndex
                ? actT('skippedLabel')
                : actT('unansweredLabel'),
            markedQuestions[q.id] ? actT('flaggedLabel') : null,
          ]
            .filter(Boolean)
            .join(', ')
        "
        @click="goToQuestion(idx)"
      >
        <span>{{ idx + 1 }}</span>
        <span
          v-if="markedQuestions[q.id]"
          class="uact-assess__flag-dot"
          aria-hidden="true"
        />
      </AppButton>
    </nav>

    <!-- Active Question Card -->
    <article
      v-if="currentQuestion"
      :key="currentQuestion.id"
      class="uact-assess__card"
    >
      <header class="uact-assess__qhead">
        <div class="uact-assess__qmeta">
          <strong>
            {{ actT('questionOf') }} {{ currentIndex + 1 }} {{ actT('ofLabel') }}
            {{ questions.length }}
          </strong>
          <span class="uact-assess__qpts">
            {{ formatNumber(currentQuestion.points, locale) }} {{ actT('pointsLabel') }}
            <template v-if="isAssessmentQuestionType(currentQuestion.questionType)">
              · {{ actT(`questionType_${currentQuestion.questionType}`) }}
            </template>
          </span>
        </div>
        <AppButton
          v-if="!readonly"
          size="s"
          :variant="markedQuestions[currentQuestion.id] ? 'soft' : 'secondary'"
          @click="toggleFlag(currentQuestion.id)"
        >
          {{ markedQuestions[currentQuestion.id] ? actT('unflagQuestion') : actT('flagQuestion') }}
        </AppButton>
      </header>

      <p class="uact-assess__prompt">
        {{ currentQuestion.content.prompt || currentQuestion.id }}
      </p>
      <MediaPlayer
        v-if="questionMedia"
        :key="currentQuestion.id + questionMedia.url"
        :kind="questionMedia.kind"
        expandable
        :src="questionMedia.url"
        :name="currentQuestion.content.prompt"
      />

      <AssessmentAnswerField
        :question="currentQuestion"
        :readonly="readonly"
        :model-value="answers[currentQuestion.id]"
        @update:model-value="setAnswer(currentQuestion.id, $event)"
      />

      <!-- Post-evaluation feedback for current question (only when revealed by server policy) -->
      <div
        v-if="readonly && feedback"
        class="uact-assess__feedback"
        :class="{
          'is-correct': !feedback.partial && feedback.correct === true,
          'is-incorrect': !feedback.partial && feedback.correct === false,
          'is-partial': feedback.partial,
        }"
      >
        <strong>
          <template v-if="feedback.partial">{{ actT('partialCreditBadge') }}</template>
          <template v-else-if="feedback.correct != null">
            {{ feedback.correct ? actT('correctLabel') : actT('incorrectLabel') }}
          </template>
          <template v-if="feedback.pointsEarned != null || feedback.earnedPoints != null">
            ({{ formatNumber(feedback.pointsEarned ?? feedback.earnedPoints, locale) }} /
            {{ formatNumber(feedback.maxPoints ?? currentQuestion.points, locale) }})
          </template>
        </strong>
        <p v-if="feedback.comment">{{ actT('teacherCommentLabel') }}: {{ feedback.comment }}</p>
        <p v-if="feedback.explanation">
          {{ actT('explanationLabel') }}: {{ feedback.explanation }}
        </p>
      </div>
    </article>

    <!-- Bottom Navigation & Submit Controls -->
    <footer class="uact-assess__footer">
      <div class="uact-assess__step-btns">
        <AppButton
          size="s"
          variant="secondary"
          :disabled="currentIndex === 0"
          @click="goToQuestion(currentIndex - 1)"
        >
          <AppIcon
            name="arrow-left"
            size="var(--icon-s)"
          />
          {{ actT('prevQuestion') }}
        </AppButton>
        <AppButton
          size="s"
          variant="secondary"
          :disabled="currentIndex >= questions.length - 1"
          @click="goToQuestion(currentIndex + 1)"
        >
          {{ actT('nextQuestion') }}
          <AppIcon
            name="arrow-right"
            size="var(--icon-s)"
          />
        </AppButton>
      </div>

      <AppButton
        v-if="!readonly"
        variant="primary"
        :disabled="submitting || (submitPending && !isOnline)"
        @click="requestSubmit"
      >
        {{ actT(submitPending ? 'retrySubmit' : 'submit') }}
      </AppButton>
    </footer>

    <AppConfirmDialog
      v-model="showSubmitConfirm"
      :title="actT('confirmSubmitTitle')"
      :description="actT('confirmSubmitBody')"
      :confirm-label="actT('confirmSubmitBtn')"
      :cancel-label="actT('cancelBtn')"
      :busy="submitting"
      @confirm="confirmSubmit"
    >
      <ul class="uact-assess__summary">
        <li>
          {{ actT('answeredCount') }}:
          <strong>{{ answeredCount }} / {{ questions.length }}</strong>
        </li>
        <li v-if="unansweredCount > 0">
          {{ actT('unansweredLabel') }}:
          <strong>{{ unansweredCount }}</strong>
        </li>
        <li v-if="flaggedCount > 0">
          {{ actT('flaggedCount') }}:
          <strong>{{ flaggedCount }}</strong>
        </li>
      </ul>
    </AppConfirmDialog>
  </div>
</template>

<style scoped>
.uact-assess {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}
.uact-assess__banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-10);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-m);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
}
.uact-assess__banner--offline {
  background: var(--surface);
  border: var(--control-stroke) solid var(--danger);
  color: var(--danger-text);
}
.uact-assess__banner--conflict {
  background: var(--surface);
  border: var(--control-stroke) solid var(--accent);
  color: var(--text-1);
}
.uact-assess__progress-bar-wrap {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}
.uact-assess__progress-meta {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
  color: var(--text-2);
}
.uact-assess__save-pill {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
}
.uact-assess__save-pill--saved {
  color: var(--success-text);
}
.uact-assess__save-pill--error {
  color: var(--danger-text);
}

.uact-assess__nav {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-6);
}
.uact-assess__pill {
  min-width: var(--control-size-s);
}
.uact-assess__pill.is-answered {
  border-color: var(--accent);
}
.uact-assess__pill.is-skipped {
  border-style: dashed;
  color: var(--text-2);
}
.uact-assess__flag-dot {
  position: absolute;
  top: var(--space-4);
  right: var(--space-4);
  width: var(--space-6);
  height: var(--space-6);
  border-radius: var(--radius-circle);
  background: var(--danger);
}
.uact-assess__card {
  padding: var(--space-16);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--card);
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}
.uact-assess__qhead {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
}
.uact-assess__qmeta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-10);
}
.uact-assess__qpts {
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
}
.uact-assess__prompt {
  margin: 0;
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
  color: var(--text-1);
}
.uact-assess__feedback {
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
}
.uact-assess__feedback.is-correct {
  border-color: var(--success-text);
}
.uact-assess__feedback.is-partial {
  border-color: var(--warning-text);
}
.uact-assess__feedback.is-incorrect {
  border-color: var(--danger-text);
}
.uact-assess__footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-12);
}
.uact-assess__step-btns {
  display: flex;
  gap: var(--space-8);
}
.uact-assess__summary {
  margin: 0;
  padding-left: var(--space-16);
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}
@media (max-width: 600px) {
  .uact-assess__footer {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
