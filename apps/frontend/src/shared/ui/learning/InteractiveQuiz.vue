<script setup lang="ts">
import type { QuizActivityData, QuizQuestion, QuizResult } from './types';
import QuizChoiceOption from './QuizChoiceOption.vue';
import QuizOrderingList from './QuizOrderingList.vue';
import QuizQuestionCard from './QuizQuestionCard.vue';
import { useQuizEngine } from './useQuizEngine';
import { useQuizTranslate } from './quizI18n';

const props = withDefaults(
  defineProps<{
    quiz: QuizActivityData;
    disabled?: boolean;
    initialAnswers?: Record<string, string | string[]>;
  }>(),
  {
    disabled: false,
    initialAnswers: undefined,
  },
);

const emit = defineEmits<{
  (e: 'complete', result: QuizResult): void;
  (e: 'change', answers: Record<string, string | string[]>): void;
}>();

const t = useQuizTranslate();
const {
  answers,
  isChecked,
  result,
  canSubmit,
  selectSingleChoice,
  toggleMultiChoice,
  reorderItem,
  moveItem,
  checkAnswers,
  resetQuiz,
} = useQuizEngine({
  quiz: () => props.quiz,
  disabled: () => props.disabled,
  initialAnswers: () => props.initialAnswers,
  onChange: (next) => emit('change', next),
  onComplete: (next) => emit('complete', next),
});

function orderedAnswer(questionId: string): string[] {
  const answer = answers[questionId];
  return Array.isArray(answer) ? answer : [];
}
function multiSelected(questionId: string, optionId: string): boolean {
  return orderedAnswer(questionId).includes(optionId);
}
function multiCorrect(question: QuizQuestion, optionId: string): boolean {
  return (
    isChecked.value &&
    Array.isArray(question.correctAnswer) &&
    question.correctAnswer.includes(optionId)
  );
}
function multiWrong(questionId: string, question: QuizQuestion, optionId: string): boolean {
  return (
    isChecked.value &&
    multiSelected(questionId, optionId) &&
    Array.isArray(question.correctAnswer) &&
    !question.correctAnswer.includes(optionId)
  );
}
function handleMove(questionId: string, index: number, direction: 'up' | 'down'): void {
  moveItem(questionId, index, direction);
}
function handleReorder(questionId: string, from: number, to: number): void {
  reorderItem(questionId, from, to);
}
</script>

<template>
  <div class="app-quiz">
    <header class="app-quiz__header">
      <div class="app-quiz__header-meta">
        <h3 class="app-quiz__title">{{ quiz.title }}</h3>
        <span class="app-quiz__badge">
          {{ quiz.questions.length }} {{ t('education.questionsCount') }}
        </span>
      </div>
      <p
        v-if="quiz.description"
        class="app-quiz__desc"
      >
        {{ quiz.description }}
      </p>
    </header>

    <div class="app-quiz__questions">
      <QuizQuestionCard
        v-for="(q, qIndex) in quiz.questions"
        :key="q.id"
        :question="q"
        :index="qIndex"
        :checked="isChecked"
        :question-result="result?.questionResults[qIndex]"
        :disabled="disabled"
      >
        <div
          v-if="q.type === 'single_choice'"
          class="app-quiz__options"
          role="radiogroup"
        >
          <QuizChoiceOption
            v-for="opt in q.options"
            :key="opt.id"
            :option-text="opt.text"
            control="radio"
            :selected="answers[q.id] === opt.id"
            :correct="isChecked && q.correctAnswer === opt.id"
            :wrong="isChecked && answers[q.id] === opt.id && q.correctAnswer !== opt.id"
            :disabled="isChecked || disabled"
            @select="selectSingleChoice(q.id, opt.id)"
          />
        </div>
        <div
          v-else-if="q.type === 'multi_choice'"
          class="app-quiz__options"
          role="group"
        >
          <QuizChoiceOption
            v-for="opt in q.options"
            :key="opt.id"
            :option-text="opt.text"
            control="checkbox"
            :selected="multiSelected(q.id, opt.id)"
            :correct="multiCorrect(q, opt.id)"
            :wrong="multiWrong(q.id, q, opt.id)"
            :disabled="isChecked || disabled"
            @select="toggleMultiChoice(q.id, opt.id)"
          />
        </div>
        <QuizOrderingList
          v-else
          :items="orderedAnswer(q.id)"
          :options="q.options"
          :correct-answer="q.correctAnswer"
          :checked="isChecked"
          :disabled="disabled"
          @move="(itemIndex, direction) => handleMove(q.id, itemIndex, direction)"
          @reorder="(from, to) => handleReorder(q.id, from, to)"
        />
      </QuizQuestionCard>
    </div>

    <div
      v-if="isChecked && result"
      class="app-quiz__result-banner"
      :class="{
        'app-quiz__result-banner--pass': result.passed,
        'app-quiz__result-banner--fail': !result.passed,
      }"
    >
      <div class="app-quiz__result-text">
        <strong>
          {{ result.passed ? t('education.quizPassedTitle') : t('education.quizFailedTitle') }}
        </strong>
        <span>
          {{
            t('education.quizScoreDetail', {
              score: result.score,
              total: result.totalPoints,
              percent: result.percent,
            })
          }}
        </span>
      </div>
      <button
        type="button"
        class="app-quiz__btn app-quiz__btn--retry"
        @click="resetQuiz"
      >
        {{ t('education.quizRetry') }}
      </button>
    </div>

    <div
      v-if="!isChecked"
      class="app-quiz__actions"
    >
      <button
        type="button"
        class="app-quiz__btn app-quiz__btn--submit"
        :disabled="!canSubmit || disabled"
        @click="checkAnswers"
      >
        {{ t('education.quizCheckAnswers') }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.app-quiz {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  background-color: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  padding: var(--space-16);
  box-sizing: border-box;
  color: var(--text-1);
  width: 100%;
}

.app-quiz__header {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
  border-bottom: 1px solid var(--border);
  padding-bottom: var(--space-12);
}

.app-quiz__header-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
}

.app-quiz__title {
  margin: 0;
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}

.app-quiz__badge {
  background: var(--surface-2);
  border-radius: var(--radius-card-s);
  padding: var(--space-2) var(--space-8);
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--accent);
}

.app-quiz__desc {
  margin: 0;
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
}

.app-quiz__questions {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}

.app-quiz__options {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.app-quiz__result-banner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-card-s);
  gap: var(--space-12);
}

.app-quiz__result-banner--pass {
  background: var(--surface-2);
  border: 1px solid var(--success);
  color: var(--text-1);
}

.app-quiz__result-banner--fail {
  background: var(--surface-2);
  border: 1px solid var(--danger);
  color: var(--text-1);
}

.app-quiz__result-text {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-1);
}

.app-quiz__actions {
  display: flex;
  justify-content: flex-end;
}

.app-quiz__btn {
  border: none;
  border-radius: var(--radius-card-s);
  padding: var(--space-8) var(--space-16);
  font-size: var(--type-button-s-size);
  line-height: var(--type-button-s-line);
  font-weight: var(--type-button-s-weight);
  cursor: pointer;
  transition:
    background-color var(--theme-transition),
    transform var(--motion-control-duration) var(--motion-linear);
}

.app-quiz__btn--submit {
  background-color: var(--accent);
  color: var(--on-accent);
}

.app-quiz__btn--submit:hover:not(:disabled) {
  opacity: 0.9;
  transform: scale(1.02);
}

.app-quiz__btn--submit:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.app-quiz__btn--retry {
  background-color: var(--surface-2);
  color: var(--text-1);
  border: 1px solid var(--border);
}

.app-quiz__btn--retry:hover {
  background-color: var(--surface);
}

@media (pointer: coarse) {
  .app-quiz__btn {
    min-height: 44px;
  }
}
</style>
