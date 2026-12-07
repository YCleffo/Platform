<script setup lang="ts">
import { computed, type Component } from 'vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useEducationI18n } from '@/modules/education/i18n';
import type { AssessmentQuestion, QuestionType } from '@/modules/education/activityTypes';
import type { AssessmentQuestionActions } from '../composables/useAssessmentQuestions';
import AssessmentQuestionMediaField from './AssessmentQuestionMediaField.vue';
import AssessmentAnswerOptionsEditor from './editors/AssessmentAnswerOptionsEditor.vue';
import AssessmentTrueFalseEditor from './editors/AssessmentTrueFalseEditor.vue';
import AssessmentShortTextEditor from './editors/AssessmentShortTextEditor.vue';
import AssessmentLongTextEditor from './editors/AssessmentLongTextEditor.vue';
import AssessmentNumericEditor from './editors/AssessmentNumericEditor.vue';
import AssessmentMatchingEditor from './editors/AssessmentMatchingEditor.vue';
import AssessmentOrderingEditor from './editors/AssessmentOrderingEditor.vue';

const props = defineProps<{
  question: AssessmentQuestion;
  index: number;
  total: number;
  isReadOnly: boolean;
  actions: AssessmentQuestionActions;
  onSaveToBank: (question: AssessmentQuestion) => void;
}>();

const { t } = useEducationI18n();

const questionEditors: Record<QuestionType, Component> = {
  single_choice: AssessmentAnswerOptionsEditor,
  multi_choice: AssessmentAnswerOptionsEditor,
  true_false: AssessmentTrueFalseEditor,
  short_text: AssessmentShortTextEditor,
  long_text: AssessmentLongTextEditor,
  numeric: AssessmentNumericEditor,
  matching: AssessmentMatchingEditor,
  ordering: AssessmentOrderingEditor,
};

const currentEditor = computed(() => questionEditors[props.question.type]);
</script>

<template>
  <AppCard
    class="edu-question-card edu-assessment-stack"
    as="article"
  >
    <header class="edu-question-card__head">
      <div class="edu-question-card__meta">
        <span class="edu-question-num">#{{ index + 1 }}</span>
        <AppBadge
          variant="neutral"
          size="s"
        >
          {{ t(`education.questionType_${question.type}`) }}
        </AppBadge>
      </div>

      <div class="edu-question-card__controls">
        <AppInput
          :id="`asm-points-${question.id}`"
          :model-value="question.points"
          @update:model-value="actions.updateQuestionPoints(question, $event)"
          class="edu-points-input"
          :label="t('education.questionPointsLabel')"
          type="number"
          size="s"
          min="1"
          max="100"
          :disabled="isReadOnly"
        />
        <AppButton
          :label="t('education.moveUp')"
          v-if="!isReadOnly"
          type="button"
          :disabled="index === 0"
          @click="actions.moveQuestion(index, -1)"
          variant="secondary"
          size="xs"
          tooltip
        >
          <AppIcon
            name="arrow-up"
            :size="18"
          />
        </AppButton>
        <AppButton
          :label="t('education.moveDown')"
          v-if="!isReadOnly"
          type="button"
          :disabled="index === total - 1"
          @click="actions.moveQuestion(index, 1)"
          variant="secondary"
          size="xs"
          tooltip
        >
          <AppIcon
            name="arrow-down"
            :size="18"
          />
        </AppButton>
        <AppButton
          :label="t('education.duplicateQuestion')"
          v-if="!isReadOnly"
          type="button"
          @click="actions.duplicateQuestion(index)"
          variant="secondary"
          size="xs"
          tooltip
        >
          <AppIcon
            name="copy"
            :size="18"
          />
        </AppButton>
        <AppButton
          :label="t('education.saveToBank')"
          type="button"
          @click="onSaveToBank(question)"
          variant="secondary"
          size="xs"
          tooltip
        >
          <AppIcon
            name="star"
            :size="18"
          />
        </AppButton>
        <AppButton
          :label="t('education.deleteQuestion')"
          v-if="!isReadOnly"
          type="button"
          @click="actions.removeQuestion(index)"
          variant="secondary"
          size="xs"
          tooltip
        >
          <AppIcon
            name="trash"
            :size="18"
          />
        </AppButton>
      </div>
    </header>

    <AppInput
      :id="`asm-prompt-${question.id}`"
      :model-value="question.prompt"
      @update:model-value="actions.updateQuestionPrompt(question, $event)"
      :label="t('education.questionPromptLabel')"
      multiline
      :rows="2"
      :disabled="isReadOnly"
      :placeholder="t('education.quizPromptPlaceholder')"
    />

    <AssessmentQuestionMediaField
      :question="question"
      :is-read-only="isReadOnly"
      :actions="actions"
    />

    <component
      :is="currentEditor"
      :question="question"
      :is-read-only="isReadOnly"
      :actions="actions"
    />

    <AppInput
      :id="`asm-explanation-${question.id}`"
      :model-value="question.explanation ?? ''"
      @update:model-value="actions.updateQuestionExplanation(question, $event)"
      :label="t('education.explanationLabel')"
      :disabled="isReadOnly"
    />
  </AppCard>
</template>

<style scoped>
.edu-question-card__head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  border-bottom: 1px solid var(--border);
  padding-bottom: var(--space-8);
}

.edu-question-card__meta,
.edu-question-card__controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}

.edu-question-num {
  font-weight: var(--type-h3-weight);
}

.edu-points-input {
  width: 96px;
}

.edu-assessment-stack {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  min-width: 0;
}
</style>
