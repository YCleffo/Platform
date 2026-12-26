<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { actT } from '@/modules/activity/activityI18n';
import { QUESTION_TYPES, type AssessmentQuestion } from '../assessmentTypes';
import type { AssessmentQuestionActions } from '../composables/useAssessmentQuestions';
import AssessmentQuestionCard from './AssessmentQuestionCard.vue';

const props = defineProps<{
  quiz?: boolean;
  invalidQuestionId?: string;
  questions: AssessmentQuestion[];
  isReadOnly: boolean;
  totalPoints: number;
  actions: AssessmentQuestionActions;
  onSaveToBank: (question: AssessmentQuestion) => void;
}>();

const emit = defineEmits<{
  openBank: [];
}>();

const activeId = ref('');
const activeIndex = computed(() => props.questions.findIndex((q) => q.id === activeId.value));
const full = computed(() => props.quiz && props.questions.length >= 100);
const questionOptions = computed(() =>
  props.questions.map((q, idx) => ({
    value: q.id,
    label: `${idx + 1} · ${q.final ? actT('quizFinal') : q.prompt.trim() || actT('quizQuestionNumber', { num: idx + 1 })}`,
  })),
);
watch(
  () => props.questions.map((q) => q.id),
  (ids, old = []) => {
    if (!props.quiz) return;
    const added = ids.find((id) => !old.includes(id));
    if (added && old.length) activeId.value = added;
    else if (!ids.includes(activeId.value)) {
      activeId.value =
        ids[Math.min(ids.length - 1, Math.max(0, old.indexOf(activeId.value)))] ?? '';
    }
  },
  { immediate: true },
);
watch(
  () => props.invalidQuestionId,
  (id) => {
    if (props.quiz && id) activeId.value = id;
  },
);

async function addQuizQuestion() {
  props.actions.addQuestion('single_choice');
  await nextTick();
  document.getElementById(`asm-prompt-${activeId.value}`)?.focus();
}
</script>

<template>
  <div class="edu-question-list">
    <AppToolbar>
      <template #start>
        <p>
          <strong>{{ questions.length }}</strong>
          {{ actT('questionsCount') }} ·
          <strong>{{ totalPoints }}</strong>
          {{ actT('score') }}
        </p>
      </template>
      <template
        v-if="!isReadOnly"
        #actions
      >
        <AppButton
          v-if="quiz"
          :disabled="full"
          leading-icon="plus"
          size="s"
          @click="addQuizQuestion"
        >
          {{ actT('addQuestion') }}
        </AppButton>
        <AppButton
          type="button"
          :disabled="full"
          @click="emit('openBank')"
          variant="secondary"
          size="s"
          leading-icon="plus"
        >
          {{ actT('importFromBank') }}
        </AppButton>
      </template>
    </AppToolbar>

    <AppDropdown
      v-if="quiz && questions.length > 1"
      :model-value="activeId"
      :label="actT('quizQuestionPicker')"
      :options="questionOptions"
      @update:model-value="activeId = String($event)"
    />

    <AppContentState
      v-if="questions.length === 0"
      :empty="actT('noQuestionsYet')"
      compact
    />

    <template
      v-for="(q, idx) in questions"
      :key="q.id"
    >
      <AssessmentQuestionCard
        v-if="!quiz || idx === activeIndex"
        :question="q"
        :quiz="quiz"
        :quiz-full="full"
        :can-set-final="
          questions.length > 1 && !questions.some((other) => other !== q && other.final)
        "
        :index="idx"
        :total="questions.length"
        :is-read-only="isReadOnly"
        :actions="actions"
        :on-save-to-bank="onSaveToBank"
      />
    </template>

    <AppCard
      v-if="!isReadOnly && !quiz"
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
