<script setup lang="ts">
import '@/modules/education/i18n';
import { AppIcon } from '@/shared/ui/icons';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { computed, ref, watch } from 'vue';
import MediaPlayer from '@/shared/ui/media/MediaPlayer.vue';
import { assessmentMedia } from '../assessmentMedia';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { actT } from '../activityI18n';

interface QuestionView {
  id: string;
  questionType: string;
  points: number;
  content: {
    prompt?: string;
    media?: unknown;
    options?: Array<string | { id?: string; value?: string; label?: string }>;
    pairs?: Array<{ left: string; right?: string }>;
    items?: string[];
  };
}

interface BreakdownItem {
  questionId?: string;
  correct?: boolean;
  pointsEarned?: number;
  earnedPoints?: number;
  maxPoints?: number;
  expected?: unknown;
  correctAnswer?: unknown;
  explanation?: string;
}

const props = defineProps<{
  exercise: Record<string, unknown>;
  initialAnswers?: Record<string, unknown>;
  readonly?: boolean;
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

const questions = computed<QuestionView[]>(() =>
  Array.isArray(props.exercise.questions) ? (props.exercise.questions as QuestionView[]) : [],
);

const answers = ref<Record<string, unknown>>({ ...(props.initialAnswers ?? {}) });
const currentIndex = ref(0);
const visited = ref<Record<string, boolean>>({});
const flagged = ref<Record<string, boolean>>({});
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

const currentQuestion = computed<QuestionView | null>(
  () => questions.value[currentIndex.value] ?? null,
);

const questionMedia = computed(() => assessmentMedia(currentQuestion.value?.content.media));

function isAnswered(qid: string): boolean {
  const val = answers.value[qid];
  if (val === undefined || val === null || val === '') return false;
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
  questions.value.reduce((acc, q) => (flagged.value[q.id] ? acc + 1 : acc), 0),
);

const progressPercent = computed(() =>
  questions.value.length > 0 ? Math.round((answeredCount.value / questions.value.length) * 100) : 0,
);

const breakdownByQid = computed<Record<string, BreakdownItem>>(() => {
  const map: Record<string, BreakdownItem> = {};
  for (const item of props.evaluation?.breakdown ?? []) {
    if (item.questionId) {
      map[item.questionId] = item;
    }
  }
  return map;
});

function normalizeOption(opt: string | { id?: string; value?: string; label?: string }): {
  value: string;
  label: string;
} {
  if (typeof opt === 'string') return { value: opt, label: opt };
  const val = String(opt.value ?? opt.id ?? opt.label ?? '');
  const lbl = String(opt.label ?? opt.value ?? opt.id ?? '');
  return { value: val, label: lbl };
}

function toggleMulti(qid: string, val: string): void {
  if (props.readonly) return;
  const cur = Array.isArray(answers.value[qid]) ? [...(answers.value[qid] as string[])] : [];
  const idx = cur.indexOf(val);
  if (idx >= 0) cur.splice(idx, 1);
  else cur.push(val);
  answers.value = { ...answers.value, [qid]: cur };
}

function setMatch(qid: string, leftKey: string, rightVal: string): void {
  if (props.readonly) return;
  const cur =
    typeof answers.value[qid] === 'object' && answers.value[qid] !== null
      ? { ...(answers.value[qid] as Record<string, string>) }
      : {};
  cur[leftKey] = rightVal;
  answers.value = { ...answers.value, [qid]: cur };
}

function moveOrdering(qid: string, items: string[], idx: number, dir: -1 | 1): void {
  if (props.readonly) return;
  const list = Array.isArray(answers.value[qid])
    ? [...(answers.value[qid] as string[])]
    : [...items];
  const nextIdx = idx + dir;
  if (nextIdx < 0 || nextIdx >= list.length) return;
  const tmp = list[idx]!;
  list[idx] = list[nextIdx]!;
  list[nextIdx] = tmp;
  answers.value = { ...answers.value, [qid]: list };
}

function toggleFlag(qid: string): void {
  flagged.value = { ...flagged.value, [qid]: !flagged.value[qid] };
}

function goToQuestion(idx: number): void {
  if (idx >= 0 && idx < questions.value.length) {
    currentIndex.value = idx;
  }
}

watch(
  answers,
  (val) => {
    if (!props.readonly) {
      emit(
        'update:submission',
        { answers: val },
        {
          flagged: flagged.value,
          currentIndex: currentIndex.value,
        },
      );
    }
  },
  { deep: true },
);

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
      flagged: flagged.value,
      currentIndex: currentIndex.value,
    },
  );
}
</script>

<template>
  <div class="uact-assess">
    <!-- Offline banner -->
    <div
      v-if="isOnline === false || saveState === 'offline'"
      class="uact-assess__banner uact-assess__banner--offline"
      role="status"
    >
      <span>{{ actT('offlineBanner') }}</span>
      <AppButton
        v-if="!readonly"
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
          v-if="!readonly"
          class="uact-assess__save-pill"
          :class="`uact-assess__save-pill--${saveState ?? 'idle'}`"
        >
          <template v-if="saveState === 'saving'">{{ actT('saving') }}</template>
          <template v-else-if="saveState === 'saved'">{{ actT('saved') }}</template>
          <template v-else-if="saveState === 'error'">{{ actT('saveError') }}</template>
        </span>
      </div>
      <div
        class="uact-assess__track"
        role="progressbar"
        :aria-valuenow="progressPercent"
        aria-valuemin="0"
        aria-valuemax="100"
      >
        <div
          class="uact-assess__fill"
          :style="{ width: `${progressPercent}%` }"
        />
      </div>
    </div>

    <!-- Question Navigator -->
    <nav
      v-if="questions.length > 1"
      class="uact-assess__nav"
      :aria-label="actT('questionNavigator')"
    >
      <button
        v-for="(q, idx) in questions"
        :key="q.id"
        type="button"
        class="uact-assess__pill"
        :class="{
          'is-active': idx === currentIndex,
          'is-answered': isAnswered(q.id),
          'is-skipped': visited[q.id] && !isAnswered(q.id) && idx !== currentIndex,
          'is-flagged': !!flagged[q.id],
        }"
        :aria-current="idx === currentIndex ? 'step' : undefined"
        @click="goToQuestion(idx)"
      >
        <span>{{ idx + 1 }}</span>
        <span
          v-if="flagged[q.id]"
          class="uact-assess__flag-dot"
          aria-hidden="true"
        />
      </button>
    </nav>

    <!-- Active Question Card -->
    <article
      v-if="currentQuestion"
      :key="currentQuestion.id"
      class="uact-assess__card"
    >
      <header class="uact-assess__qhead">
        <div class="uact-assess__qmeta">
          <span class="uact-assess__qindex">
            {{ actT('questionOf') }} {{ currentIndex + 1 }} {{ actT('ofLabel') }}
            {{ questions.length }}
          </span>
          <span class="uact-assess__qpts">
            {{ currentQuestion.points }} {{ actT('pointsLabel') }} ·
            {{ currentQuestion.questionType }}
          </span>
        </div>
        <button
          v-if="!readonly"
          type="button"
          class="uact-mini-btn"
          :class="{ 'is-flagged': !!flagged[currentQuestion.id] }"
          @click="toggleFlag(currentQuestion.id)"
        >
          {{ flagged[currentQuestion.id] ? actT('unflagQuestion') : actT('flagQuestion') }}
        </button>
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

      <!-- Single Choice / True-False -->
      <div
        v-if="
          currentQuestion.questionType === 'single_choice' ||
          currentQuestion.questionType === 'true_false'
        "
        class="uact-assess__opts"
      >
        <label
          v-for="opt in currentQuestion.content.options ||
          (currentQuestion.questionType === 'true_false' ? ['true', 'false'] : [])"
          :key="normalizeOption(opt).value"
          class="uact-assess__opt"
          :class="{ 'is-selected': answers[currentQuestion.id] === normalizeOption(opt).value }"
        >
          <input
            v-model="answers[currentQuestion.id]"
            type="radio"
            :name="`q-${currentQuestion.id}`"
            :value="normalizeOption(opt).value"
            :disabled="readonly"
          />
          <span>{{ normalizeOption(opt).label }}</span>
        </label>
      </div>

      <!-- Multi Choice -->
      <div
        v-else-if="currentQuestion.questionType === 'multi_choice'"
        class="uact-assess__opts"
      >
        <label
          v-for="opt in currentQuestion.content.options || []"
          :key="normalizeOption(opt).value"
          class="uact-assess__opt"
          :class="{
            'is-selected':
              Array.isArray(answers[currentQuestion.id]) &&
              (answers[currentQuestion.id] as string[]).includes(normalizeOption(opt).value),
          }"
        >
          <input
            type="checkbox"
            :checked="
              Array.isArray(answers[currentQuestion.id]) &&
              (answers[currentQuestion.id] as string[]).includes(normalizeOption(opt).value)
            "
            :disabled="readonly"
            @change="toggleMulti(currentQuestion.id, normalizeOption(opt).value)"
          />
          <span>{{ normalizeOption(opt).label }}</span>
        </label>
      </div>

      <!-- Short Text / Numeric -->
      <AppInput
        v-else-if="
          currentQuestion.questionType === 'short_text' ||
          currentQuestion.questionType === 'numeric'
        "
        :id="`assessment-answer-${currentQuestion.id}`"
        :model-value="(answers[currentQuestion.id] as string | number | undefined) ?? ''"
        class="uact-assess__input"
        :label="currentQuestion.content.prompt || actT('studentAnswerLabel')"
        hide-label
        :type="currentQuestion.questionType === 'numeric' ? 'number' : 'text'"
        :disabled="readonly"
        @update:model-value="answers[currentQuestion.id] = $event"
      />

      <!-- Long Text -->
      <AppInput
        v-else-if="currentQuestion.questionType === 'long_text'"
        :id="`assessment-answer-${currentQuestion.id}`"
        :model-value="(answers[currentQuestion.id] as string | undefined) ?? ''"
        class="uact-assess__input"
        :label="currentQuestion.content.prompt || actT('studentAnswerLabel')"
        hide-label
        multiline
        :rows="4"
        :disabled="readonly"
        @update:model-value="answers[currentQuestion.id] = String($event)"
      />

      <!-- Matching -->
      <div
        v-else-if="currentQuestion.questionType === 'matching'"
        class="uact-assess__opts"
      >
        <div
          v-for="pair in currentQuestion.content.pairs || []"
          :key="pair.left"
          class="uact-assess__pair"
        >
          <span>{{ pair.left }}</span>
          <AppInput
            :id="`assessment-match-${currentQuestion.id}-${pair.left}`"
            class="uact-assess__input uact-assess__pair-input"
            :label="pair.left"
            hide-label
            :model-value="
              (answers[currentQuestion.id] as Record<string, string> | undefined)?.[pair.left] ?? ''
            "
            :disabled="readonly"
            @update:model-value="setMatch(currentQuestion.id, pair.left, String($event))"
          />
        </div>
      </div>

      <!-- Ordering -->
      <div
        v-else-if="currentQuestion.questionType === 'ordering'"
        class="uact-assess__opts"
      >
        <div
          v-for="(item, oi) in Array.isArray(answers[currentQuestion.id])
            ? (answers[currentQuestion.id] as string[])
            : currentQuestion.content.items || []"
          :key="`${item}-${oi}`"
          class="uact-assess__pair"
        >
          <span>{{ oi + 1 }}. {{ item }}</span>
          <div
            v-if="!readonly"
            class="uact-assess__order-btns"
          >
            <button
              v-tooltip="true"
              :aria-label="$t('education.moveUp')"
              type="button"
              class="uact-mini-btn"
              :disabled="oi === 0"
              @click="moveOrdering(currentQuestion.id, currentQuestion.content.items || [], oi, -1)"
            >
              <AppIcon
                name="arrow-up"
                :size="18"
              />
            </button>
            <button
              v-tooltip="true"
              :aria-label="$t('education.moveDown')"
              type="button"
              class="uact-mini-btn"
              :disabled="
                oi ===
                (Array.isArray(answers[currentQuestion.id])
                  ? (answers[currentQuestion.id] as string[])
                  : currentQuestion.content.items || []
                ).length -
                  1
              "
              @click="moveOrdering(currentQuestion.id, currentQuestion.content.items || [], oi, 1)"
            >
              <AppIcon
                name="arrow-down"
                :size="18"
              />
            </button>
          </div>
        </div>
      </div>

      <!-- Post-evaluation feedback for current question (only when revealed by server policy) -->
      <div
        v-if="readonly && breakdownByQid[currentQuestion.id]"
        class="uact-assess__feedback"
        :class="breakdownByQid[currentQuestion.id]!.correct ? 'is-correct' : 'is-incorrect'"
      >
        <strong>
          {{
            breakdownByQid[currentQuestion.id]!.correct
              ? actT('correctLabel')
              : actT('incorrectLabel')
          }}
          ({{
            breakdownByQid[currentQuestion.id]!.pointsEarned ??
            breakdownByQid[currentQuestion.id]!.earnedPoints ??
            0
          }}
          / {{ breakdownByQid[currentQuestion.id]!.maxPoints ?? currentQuestion.points }})
        </strong>
        <p v-if="breakdownByQid[currentQuestion.id]!.explanation">
          {{ actT('explanationLabel') }}: {{ breakdownByQid[currentQuestion.id]!.explanation }}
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
            :size="16"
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
            :size="16"
          />
        </AppButton>
      </div>

      <AppButton
        v-if="!readonly"
        variant="primary"
        :disabled="submitting"
        @click="requestSubmit"
      >
        {{ actT('submit') }}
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
  border: 1px solid var(--danger);
  color: var(--danger-text);
}
.uact-assess__banner--conflict {
  background: var(--surface);
  border: 1px solid var(--accent);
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
.uact-assess__track {
  height: 8px;
  width: 100%;
  border-radius: 999px;
  background: var(--surface);
  border: 1px solid var(--border);
  overflow: hidden;
}
.uact-assess__fill {
  height: 100%;
  background: var(--accent);
  transition:
    var(--theme-transition),
    width var(--motion-control-duration) var(--motion-ease);
}
.uact-assess__nav {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-6);
}
.uact-assess__pill {
  position: relative;
  min-width: 34px;
  height: 34px;
  padding: 0 var(--space-8);
  border-radius: var(--radius-control-s);
  border: 1px solid var(--border);
  background: var(--card);
  color: var(--text-1);
  font-weight: var(--type-h3-weight);
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.uact-assess__pill.is-answered {
  border-color: var(--accent);
  background: var(--surface);
}
.uact-assess__pill.is-skipped {
  border-style: dashed;
  color: var(--text-2);
}
.uact-assess__pill.is-active {
  background: var(--accent);
  color: var(--on-accent);
  border-color: var(--accent);
}
.uact-assess__flag-dot {
  position: absolute;
  top: 3px;
  right: 3px;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--danger);
}
.uact-assess__card {
  padding: var(--space-16);
  border: 1px solid var(--border);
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
.uact-assess__qindex {
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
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
.uact-assess__opts {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}
.uact-assess__opt,
.uact-assess__pair {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-10);
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-s);
  border: 1px solid var(--border);
  background: var(--surface);
  cursor: pointer;
}
.uact-assess__opt {
  justify-content: flex-start;
}
.uact-assess__opt.is-selected {
  border-color: var(--accent);
}
.uact-assess__input {
  width: 100%;
}
.uact-assess__pair-input {
  max-width: 260px;
}
.uact-assess__order-btns {
  display: flex;
  gap: var(--space-6);
}
.uact-mini-btn {
  border: 1px solid var(--border);
  background: var(--card);
  color: var(--text-1);
  border-radius: var(--radius-control-s);
  padding: var(--space-4) var(--space-10);
  cursor: pointer;
}
.uact-mini-btn.is-flagged {
  border-color: var(--danger-text);
  color: var(--danger-text);
}
.uact-assess__feedback {
  padding: var(--space-10) var(--space-12);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  border: 1px solid var(--border);
}
.uact-assess__feedback.is-correct {
  border-color: var(--success-text);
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
  .uact-assess__pair {
    flex-direction: column;
    align-items: stretch;
  }
  .uact-assess__pair-input {
    max-width: none;
  }
  .uact-assess__footer {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
