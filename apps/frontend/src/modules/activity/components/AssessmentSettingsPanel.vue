<script setup lang="ts">
import { computed } from 'vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import { useEducationI18n } from '@/modules/education/i18n';
import type { GradingPolicy, RevealAnswersPolicy } from '../composables/useAssessmentEditorModel';

defineProps<{
  isReadOnly: boolean;
}>();

const passingScorePercent = defineModel<number>('passingScorePercent', { required: true });
const timeLimitMinutes = defineModel<number | null>('timeLimitMinutes', { required: true });
const maxAttempts = defineModel<number>('maxAttempts', { required: true });
const gradingPolicy = defineModel<GradingPolicy>('gradingPolicy', { required: true });
const revealAnswersPolicy = defineModel<RevealAnswersPolicy>('revealAnswersPolicy', {
  required: true,
});
const shuffleQuestions = defineModel<boolean>('shuffleQuestions', { required: true });
const shuffleOptions = defineModel<boolean>('shuffleOptions', { required: true });
const openPractice = defineModel<boolean>('openPractice', { required: true });

const { t } = useEducationI18n();

const gradingOptions = computed(() => [
  { value: 'highest', label: t('education.gradingHighest') },
  { value: 'latest', label: t('education.gradingLatest') },
  { value: 'average', label: t('education.gradingAverage') },
]);
const revealOptions = computed(() => [
  { value: 'after_grading', label: t('education.revealAfterGrading') },
  { value: 'immediate', label: t('education.revealImmediate') },
  { value: 'deadline', label: t('education.revealDeadline') },
  { value: 'never', label: t('education.revealNever') },
]);
</script>

<template>
  <AppCard
    class="edu-settings-card edu-assessment-stack"
    as="section"
  >
    <h2 class="edu-settings-card__title">{{ t('education.exerciseSettings') }}</h2>

    <AppInput
      id="asm-pass"
      v-model.number="passingScorePercent"
      :label="t('education.assessmentPassingScore')"
      type="number"
      stepper
      min="0"
      max="100"
      :disabled="isReadOnly"
    />

    <AppInput
      id="asm-time"
      :model-value="timeLimitMinutes ?? ''"
      @update:model-value="timeLimitMinutes = $event === '' ? null : Number($event)"
      :label="`${t('education.assessmentTimeLimit')} (${t('education.minutes')})`"
      type="number"
      stepper
      min="1"
      max="240"
      :disabled="isReadOnly"
      :placeholder="t('education.noTimeLimit')"
    />

    <AppInput
      id="asm-attempts"
      v-model.number="maxAttempts"
      :label="t('education.assessmentMaxAttempts')"
      type="number"
      stepper
      :min="0"
      max="20"
      :disabled="isReadOnly"
    />

    <AppDropdown
      id="asm-grading"
      v-model="gradingPolicy"
      :label="t('education.assessmentGradingPolicy')"
      :options="gradingOptions"
      show-label
      :disabled="isReadOnly"
    />

    <AppDropdown
      id="asm-reveal"
      v-model="revealAnswersPolicy"
      :label="t('education.assessmentRevealPolicy')"
      :options="revealOptions"
      show-label
      :disabled="isReadOnly"
    />

    <AppCheckbox
      id="asm-shuffle-questions"
      v-model="shuffleQuestions"
      :label="t('education.assessmentShuffleQuestions')"
      :disabled="isReadOnly"
    />
    <AppCheckbox
      id="asm-shuffle-options"
      v-model="shuffleOptions"
      :label="t('education.assessmentShuffleOptions')"
      :disabled="isReadOnly"
    />
    <AppCheckbox
      id="asm-open-practice"
      v-model="openPractice"
      :label="t('education.assessmentOpenPractice')"
      :disabled="isReadOnly"
    />
  </AppCard>
</template>

<style scoped>
.edu-assessment-stack {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  min-width: 0;
}

.edu-settings-card__title {
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  margin: 0;
}
</style>
