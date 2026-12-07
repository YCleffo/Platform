<script setup lang="ts">
import { computed } from 'vue';
import type { QuizQuestion, QuizQuestionEvaluation } from './types';
import { useQuizTranslate } from './quizI18n';

const props = defineProps<{
  question: QuizQuestion;
  index: number;
  checked: boolean;
  questionResult: QuizQuestionEvaluation | undefined;
  disabled: boolean;
}>();
const t = useQuizTranslate();

const typeLabel = computed(() =>
  props.question.type === 'single_choice'
    ? t('education.quizSingleChoice')
    : props.question.type === 'multi_choice'
      ? t('education.quizMultiChoice')
      : t('education.quizOrdering'),
);
</script>

<template>
  <section
    class="app-quiz__card"
    :class="{
      'app-quiz__card--correct': checked && questionResult?.correct,
      'app-quiz__card--incorrect': checked && !questionResult?.correct,
    }"
  >
    <div class="app-quiz__q-header">
      <span class="app-quiz__q-number">#{{ index + 1 }}</span>
      <p class="app-quiz__prompt">{{ question.prompt }}</p>
      <span class="app-quiz__q-type">{{ typeLabel }}</span>
    </div>

    <slot />

    <div
      v-if="checked && question.explanation"
      class="app-quiz__explanation"
    >
      <strong>{{ t('education.explanation') }}:</strong>
      <p>{{ question.explanation }}</p>
    </div>
  </section>
</template>

<style scoped>
.app-quiz__card {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  background: var(--surface-2);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  padding: var(--space-12);
  transition: border-color var(--theme-transition);
}

.app-quiz__card--correct {
  border-color: var(--success);
}

.app-quiz__card--incorrect {
  border-color: var(--danger);
}

.app-quiz__q-header {
  display: flex;
  align-items: flex-start;
  gap: var(--space-8);
}

.app-quiz__q-number {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--accent);
  flex-shrink: 0;
}

.app-quiz__prompt {
  margin: 0;
  flex: 1;
  font-size: var(--type-body-medium-emphasis-size);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  color: var(--text-1);
}

.app-quiz__q-type {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
  flex-shrink: 0;
}

.app-quiz__explanation {
  margin-top: var(--space-6);
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-card-s);
  background: var(--surface-2);
  border-left: 3px solid var(--accent);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
}
</style>
