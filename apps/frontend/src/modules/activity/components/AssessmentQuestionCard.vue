<script setup lang="ts">
import { computed, type Component } from 'vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { AppIcon } from '@/shared/ui/icons';
import { actT, questionTypeLabel } from '@/modules/activity/activityI18n';
import type { AssessmentQuestion, QuestionType } from '@/modules/activity/assessmentTypes';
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
  quiz?: boolean;
  quizFull?: boolean;
  canSetFinal?: boolean;
  question: AssessmentQuestion;
  index: number;
  total: number;
  isReadOnly: boolean;
  actions: AssessmentQuestionActions;
  onSaveToBank: (question: AssessmentQuestion) => void;
}>();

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
    class="edu-question-card"
    as="article"
    stacked
  >
    <header class="edu-question-card__head">
      <div class="edu-question-card__meta">
        <strong>
          {{ quiz ? actT('quizQuestionNumber', { num: index + 1 }) : '#' + (index + 1) }}
        </strong>
        <AppBadge
          v-if="!quiz || question.final"
          variant="neutral"
          size="s"
        >
          {{ quiz ? actT('quizFinal') : questionTypeLabel(question.type) }}
        </AppBadge>
      </div>

      <div class="edu-question-card__controls">
        <AppInput
          :id="`asm-points-${question.id}`"
          :model-value="question.points"
          @update:model-value="actions.updateQuestionPoints(question, $event)"
          class="edu-points-input"
          :label="actT('questionPointsLabel')"
          type="number"
          size="s"
          min="1"
          :max="quiz ? 1000 : 100"
          :disabled="isReadOnly"
        />
        <AppButton
          :label="actT('moveUp')"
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
            size="var(--icon-control)"
          />
        </AppButton>
        <AppButton
          :label="actT('moveDown')"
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
            size="var(--icon-control)"
          />
        </AppButton>
        <AppButton
          :label="actT('duplicateQuestion')"
          v-if="!isReadOnly"
          :disabled="quizFull"
          type="button"
          @click="actions.duplicateQuestion(index)"
          variant="secondary"
          size="xs"
          tooltip
        >
          <AppIcon
            name="copy"
            size="var(--icon-control)"
          />
        </AppButton>
        <AppButton
          :label="actT('saveToBank')"
          v-if="!quiz || question.points <= 100"
          type="button"
          @click="onSaveToBank(question)"
          variant="secondary"
          size="xs"
          tooltip
        >
          <AppIcon
            name="star"
            size="var(--icon-control)"
          />
        </AppButton>
        <AppButton
          :label="actT('deleteQuestion')"
          v-if="!isReadOnly"
          type="button"
          @click="actions.removeQuestion(index)"
          variant="secondary"
          size="xs"
          tooltip
        >
          <AppIcon
            name="trash"
            size="var(--icon-control)"
          />
        </AppButton>
      </div>
    </header>

    <div
      v-if="quiz"
      class="edu-quiz-fields"
    >
      <AppInput
        v-if="!question.final"
        :id="`asm-topic-${question.id}`"
        :model-value="question.topic ?? ''"
        @update:model-value="actions.updateQuestionTopic(question, $event)"
        :label="actT('quizTopic')"
        :placeholder="actT('quizGeneral')"
        :maxlength="60"
        :disabled="isReadOnly"
      />
      <AppCheckbox
        v-if="canSetFinal || question.final"
        :id="`asm-final-${question.id}`"
        :label="actT('quizFinal')"
        :model-value="question.final === true"
        :disabled="isReadOnly"
        @update:model-value="actions.setFinal(question, $event)"
      />
    </div>
    <AppInput
      :id="`asm-prompt-${question.id}`"
      :model-value="question.prompt"
      @update:model-value="actions.updateQuestionPrompt(question, $event)"
      :label="actT('questionPromptLabel')"
      multiline
      :rows="2"
      :maxlength="4000"
      :disabled="isReadOnly"
      :placeholder="actT('quizPromptPlaceholder')"
    />

    <AssessmentQuestionMediaField
      v-if="!quiz"
      :question="question"
      :is-read-only="isReadOnly"
      :actions="actions"
    />

    <component
      :is="currentEditor"
      v-bind="quiz ? { quiz: true } : {}"
      :question="question"
      :is-read-only="isReadOnly"
      :actions="actions"
    />

    <component
      :is="quiz ? AppDisclosure : 'div'"
      v-bind="quiz ? { label: actT('quizExtra') } : {}"
      class="app-field-stack"
    >
      <AssessmentQuestionMediaField
        v-if="quiz"
        :question="question"
        :is-read-only="isReadOnly"
        :actions="actions"
      />
      <AppInput
        :id="`asm-explanation-${question.id}`"
        :model-value="question.explanation ?? ''"
        @update:model-value="actions.updateQuestionExplanation(question, $event)"
        :label="actT('solutionExplanation')"
        :disabled="isReadOnly"
      />
    </component>
  </AppCard>
</template>

<style scoped>
.edu-question-card__head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  border-bottom: var(--control-stroke) solid var(--border);
  padding-bottom: var(--space-8);
}

.edu-question-card__meta,
.edu-question-card__controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}

.edu-points-input {
  width: min(100%, 112px);
}

.edu-quiz-fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
  align-items: end;
  gap: var(--space-12);
}
</style>
