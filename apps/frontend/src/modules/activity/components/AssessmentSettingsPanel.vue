<script setup lang="ts">
import { computed } from 'vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsSwitchRow from '@/shared/ui/settings/AppSettingsSwitchRow.vue';
import { actT } from '@/modules/activity/activityI18n';
import AssessmentPolicyFields from './AssessmentPolicyFields.vue';
import type { GradingPolicy, RevealAnswersPolicy } from '../composables/useAssessmentEditorModel';

defineProps<{
  quiz?: boolean;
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

const timeLimitLabel = computed(() => `${actT('assessmentTimeLimit')} (${actT('minutes')})`);

const gradingOptions = computed(() => [
  { value: 'highest', label: actT('gradingHighest') },
  { value: 'latest', label: actT('gradingLatest') },
  { value: 'average', label: actT('gradingAverage') },
]);
</script>

<template>
  <AppSettingsSection :title="quiz ? undefined : actT('exerciseSettings')">
    <AssessmentPolicyFields
      id-prefix="asm"
      v-model:passing-score-percent="passingScorePercent"
      v-model:reveal-answers-policy="revealAnswersPolicy"
      v-model:shuffle-questions="shuffleQuestions"
      v-model:shuffle-options="shuffleOptions"
      :disabled="isReadOnly"
      :show-shuffle-questions="!quiz"
      allow-reveal-at-deadline
    >
      <AppSettingsRow
        v-slot="{ labelId }"
        :label="timeLimitLabel"
        label-for="asm-time"
        control-width="full"
      >
        <AppInput
          id="asm-time"
          :model-value="timeLimitMinutes ?? ''"
          @update:model-value="timeLimitMinutes = $event === '' ? null : Number($event)"
          :label="timeLimitLabel"
          :aria-labelledby="labelId"
          hide-label
          type="number"
          stepper
          min="1"
          max="240"
          :disabled="isReadOnly"
          :placeholder="actT('noTimeLimit')"
        />
      </AppSettingsRow>

      <AppSettingsRow
        v-slot="{ labelId }"
        :label="actT('assessmentMaxAttempts')"
        label-for="asm-attempts"
        control-width="full"
      >
        <AppInput
          id="asm-attempts"
          v-model.number="maxAttempts"
          :label="actT('assessmentMaxAttempts')"
          :aria-labelledby="labelId"
          hide-label
          type="number"
          stepper
          :min="0"
          max="20"
          :disabled="isReadOnly"
        />
      </AppSettingsRow>

      <AppSettingsRow
        :label="actT('assessmentGradingPolicy')"
        label-for="asm-grading"
        control-width="full"
      >
        <AppDropdown
          id="asm-grading"
          v-model="gradingPolicy"
          :label="actT('assessmentGradingPolicy')"
          :options="gradingOptions"
          :disabled="isReadOnly"
        />
      </AppSettingsRow>
    </AssessmentPolicyFields>
    <AppSettingsSwitchRow
      id="asm-open-practice"
      v-model="openPractice"
      :label="actT('assessmentOpenPractice')"
      :disabled="isReadOnly"
    />
  </AppSettingsSection>
</template>
