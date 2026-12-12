<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { actT } from '@/modules/activity/activityI18n';
import { QUESTION_TYPES, type AssessmentQuestion } from '../assessmentTypes';
import type { AssessmentQuestionActions } from '../composables/useAssessmentQuestions';
import AssessmentQuestionCard from './AssessmentQuestionCard.vue';

defineProps<{
  questions: AssessmentQuestion[];
  isReadOnly: boolean;
  totalPoints: number;
  actions: AssessmentQuestionActions;
  onSaveToBank: (question: AssessmentQuestion) => void;
}>();

const emit = defineEmits<{
  openBank: [];
}>();
</script>

<template>
  <div class="edu-question-list">
    <div class="edu-questions-toolbar">
      <div class="edu-questions-toolbar__summary">
        <strong>{{ questions.length }}</strong>
        {{ actT('questionsCount') }} ·
        <strong>{{ totalPoints }}</strong>
        {{ actT('score') }}
      </div>
      <AppButton
        v-if="!isReadOnly"
        type="button"
        @click="emit('openBank')"
        variant="secondary"
        size="s"
      >
        + {{ actT('importFromBank') }}
      </AppButton>
    </div>

    <AppCard
      v-if="questions.length === 0"
      stacked
    >
      <p>{{ actT('noQuestionsYet') }}</p>
    </AppCard>

    <AssessmentQuestionCard
      v-for="(q, idx) in questions"
      :key="q.id"
      :question="q"
      :index="idx"
      :total="questions.length"
      :is-read-only="isReadOnly"
      :actions="actions"
      :on-save-to-bank="onSaveToBank"
    />

    <AppCard
      v-if="!isReadOnly"
      as="section"
      stacked
    >
      <h2 class="edu-add-palette__title">{{ actT('addQuestion') }}</h2>
      <div class="edu-add-palette__grid">
        <AppButton
          v-for="qt in QUESTION_TYPES"
          :key="qt"
          type="button"
          @click="actions.addQuestion(qt)"
          variant="secondary"
          size="s"
        >
          + {{ actT(`questionType_${qt}`) }}
        </AppButton>
      </div>
    </AppCard>
  </div>
</template>

<style scoped>
.edu-question-list {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}

.edu-questions-toolbar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-4) 0;
}

.edu-add-palette__title {
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  margin: 0;
}

.edu-add-palette__grid {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
