<script setup lang="ts">
import { computed } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSettingsSwitchRow from '@/shared/ui/settings/AppSettingsSwitchRow.vue';
import { actT } from '@/modules/activity/activityI18n';
import type { RevealAnswersPolicy } from '../composables/useAssessmentEditorModel';

const props = defineProps<{
  idPrefix: string;
  disabled?: boolean;
  passingScoreStep?: number;
  allowRevealAtDeadline?: boolean;
  showShuffleQuestions?: boolean;
}>();

const passingScorePercent = defineModel<number>('passingScorePercent', { required: true });
const revealAnswersPolicy = defineModel<RevealAnswersPolicy>('revealAnswersPolicy', {
  required: true,
});
const shuffleQuestions = defineModel<boolean>('shuffleQuestions', { required: true });
const shuffleOptions = defineModel<boolean>('shuffleOptions', { required: true });

const revealOptions = computed(() => [
  { value: 'after_grading', label: actT('revealAfterGrading') },
  { value: 'immediate', label: actT('revealImmediate') },
  ...(props.allowRevealAtDeadline ? [{ value: 'deadline', label: actT('revealDeadline') }] : []),
  { value: 'never', label: actT('revealNever') },
]);
</script>

<template>
  <AppSettingsRow
    v-slot="{ labelId }"
    :label="actT('assessmentPassingScore')"
    :label-for="`${idPrefix}-passing-score`"
    control-width="full"
  >
    <AppInput
      :id="`${idPrefix}-passing-score`"
      :model-value="passingScorePercent"
      :label="actT('assessmentPassingScore')"
      :aria-labelledby="labelId"
      hide-label
      type="number"
      stepper
      min="0"
      max="100"
      :step="passingScoreStep"
      :disabled="disabled"
      @update:model-value="passingScorePercent = Number($event)"
    />
  </AppSettingsRow>
  <slot />
  <AppSettingsRow
    :label="actT('assessmentRevealPolicy')"
    :label-for="`${idPrefix}-reveal-policy`"
    control-width="full"
  >
    <AppDropdown
      :id="`${idPrefix}-reveal-policy`"
      v-model="revealAnswersPolicy"
      :label="actT('assessmentRevealPolicy')"
      :options="revealOptions"
      :disabled="disabled"
    />
  </AppSettingsRow>
  <AppSettingsSwitchRow
    v-if="showShuffleQuestions !== false"
    :id="`${idPrefix}-shuffle-questions`"
    v-model="shuffleQuestions"
    :label="actT('assessmentShuffleQuestions')"
    :disabled="disabled"
  />
  <AppSettingsSwitchRow
    :id="`${idPrefix}-shuffle-options`"
    v-model="shuffleOptions"
    :label="actT('assessmentShuffleOptions')"
    :disabled="disabled"
  />
</template>
