<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import { computed, ref, watch } from 'vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AssessmentPolicyFields from '@/modules/activity/components/AssessmentPolicyFields.vue';
import { useEducationI18n } from './i18n';
import type { ActivityConfig } from './activityTypes';
import { activityApi, type ActivityItem } from '@/modules/activity/activityApi';
import { useEducationWorkspace } from './workspace';

const props = defineProps<{
  modelValue: ActivityConfig;
  activityCode?: string;
  disabled?: boolean;
  assignment?: boolean;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: ActivityConfig] }>();
const { t } = useEducationI18n();
const workspace = useEducationWorkspace();

const logic = computed(() => props.activityCode === 'platform-logic');
const assessment = computed(() => props.activityCode === 'platform-assessment');
const publishedAssessments = ref<ActivityItem[]>([]);

watch(
  [() => props.activityCode, () => props.assignment],
  async ([code, isAssign]) => {
    if (code === 'platform-assessment' && isAssign && publishedAssessments.value.length === 0) {
      try {
        const res = await activityApi.listActivities(workspace.organizationId, {
          pluginCode: 'platform-assessment',
          status: 'PUBLISHED',
        });
        publishedAssessments.value = res.items;
        const first = res.items[0];
        if (!props.modelValue.assessmentId && first) {
          emit('update:modelValue', { ...props.modelValue, assessmentId: first.id });
        }
      } catch {
        // ignore
      }
    }
  },
  { immediate: true },
);

const assessmentOptions = computed(() => [
  { value: '', label: t('education.selectAssessmentPlaceholder') },
  ...publishedAssessments.value.map((item) => ({
    value: item.id,
    label: `${item.title} (${item.questionsCount} ${actT('questionsCount')})`,
  })),
]);
const timeLimitOptions = computed(() =>
  [300, 600, 900, 1800, 2700, 3600].map((seconds) => ({
    value: String(seconds),
    label: `${seconds / 60} ${actT('minutes')}`,
  })),
);
const languageOptions = computed(() => [
  { value: 'ru', label: 'RU' },
  { value: 'en', label: 'EN' },
]);
const difficultyOptions = computed(() => [
  { value: '1', label: `1 · ${actT('difficulty1')}` },
  { value: '2', label: `2 · ${actT('difficulty2')}` },
  { value: '3', label: `3 · ${actT('difficulty3')}` },
]);
const typingModeOptions = computed(() =>
  ['words', 'sentences', 'numbers', 'code', 'accuracy'].map((mode) => ({
    value: mode,
    label: t(`education.typingMode_${mode}`),
  })),
);
const durationOptions = computed(() =>
  [15, 30, 60].map((seconds) => ({
    value: String(seconds),
    label: `${seconds} ${t('education.seconds')}`,
  })),
);
const roundOptions = computed(() =>
  [5, 10].map((rounds) => ({ value: String(rounds), label: String(rounds) })),
);

function setValue(key: keyof ActivityConfig, value: string | string[] | number | boolean): void {
  const normalized = Array.isArray(value) ? (value[0] ?? '') : value;
  emit('update:modelValue', { ...props.modelValue, [key]: normalized });
}
function setNumber(key: keyof ActivityConfig, value: string | string[] | number): void {
  setValue(key, Number(Array.isArray(value) ? (value[0] ?? '') : value));
}
</script>

<template>
  <fieldset
    class="edu-config-fields"
    :disabled="disabled"
  >
    <legend class="visually-hidden">{{ actT('exerciseSettings') }}</legend>

    <!-- Assessment Specific Settings -->
    <template v-if="assessment">
      <AppDropdown
        :disabled="disabled"
        v-if="assignment"
        id="activity-config-assessment"
        :model-value="modelValue.assessmentId || ''"
        :label="t('education.selectAssessment')"
        :options="assessmentOptions"
        show-label
        @update:model-value="setValue('assessmentId', $event)"
      />

      <AssessmentPolicyFields
        id-prefix="activity-config"
        :passing-score-percent="modelValue.passingScorePercent ?? 60"
        :passing-score-step="5"
        :reveal-answers-policy="modelValue.revealAnswersPolicy ?? 'after_grading'"
        :shuffle-questions="Boolean(modelValue.shuffleQuestions)"
        :shuffle-options="Boolean(modelValue.shuffleOptions)"
        :disabled="disabled"
        @update:passing-score-percent="setValue('passingScorePercent', $event)"
        @update:reveal-answers-policy="setValue('revealAnswersPolicy', $event)"
        @update:shuffle-questions="setValue('shuffleQuestions', $event)"
        @update:shuffle-options="setValue('shuffleOptions', $event)"
      >
        <AppDropdown
          :disabled="disabled"
          id="activity-config-time-limit"
          :model-value="String(modelValue.timeLimitSeconds ?? 1800)"
          :label="actT('assessmentTimeLimit')"
          :options="timeLimitOptions"
          show-label
          @update:model-value="setNumber('timeLimitSeconds', $event)"
        />
      </AssessmentPolicyFields>

      <AppInput
        :disabled="disabled"
        v-if="assignment"
        id="activity-config-assessment-attempts"
        :model-value="modelValue.maxAttempts ?? 1"
        :label="t('education.homeworkMaxAttempts')"
        type="number"
        stepper
        min="1"
        max="20"
        @update:model-value="setNumber('maxAttempts', $event)"
      />
    </template>

    <!-- Standard Trainers Settings (Typing / Logic / Math) -->
    <template v-else>
      <AppDropdown
        :disabled="disabled"
        id="activity-config-language"
        :model-value="modelValue.language"
        :label="t('education.language')"
        :options="languageOptions"
        show-label
        @update:model-value="setValue('language', $event)"
      />

      <AppDropdown
        :disabled="disabled"
        id="activity-config-difficulty"
        :model-value="String(modelValue.difficulty ?? 1)"
        :label="actT('difficulty')"
        :options="difficultyOptions"
        show-label
        @update:model-value="setNumber('difficulty', $event)"
      />

      <template v-if="!logic">
        <AppDropdown
          :disabled="disabled"
          id="activity-config-typing-mode"
          :model-value="modelValue.mode ?? 'words'"
          :label="t('education.typingMode')"
          :options="typingModeOptions"
          show-label
          @update:model-value="setValue('mode', $event)"
        />

        <AppDropdown
          :disabled="disabled"
          id="activity-config-duration"
          :model-value="String(modelValue.timeLimitSeconds ?? 30)"
          :label="t('education.duration')"
          :options="durationOptions"
          show-label
          @update:model-value="setNumber('timeLimitSeconds', $event)"
        />

        <template v-if="assignment">
          <AppInput
            :disabled="disabled"
            id="activity-config-min-accuracy"
            :model-value="modelValue.minAccuracy ?? 0"
            :label="t('education.minAccuracy')"
            type="number"
            stepper
            min="0"
            max="100"
            step="1"
            @update:model-value="setNumber('minAccuracy', $event)"
          />
          <AppInput
            :disabled="disabled"
            id="activity-config-target-wpm"
            :model-value="modelValue.targetWpm ?? 0"
            :label="t('education.targetWpm')"
            type="number"
            stepper
            min="0"
            max="500"
            @update:model-value="setNumber('targetWpm', $event)"
          />
        </template>
      </template>

      <AppDropdown
        :disabled="disabled"
        v-else
        id="activity-config-rounds"
        :model-value="String(modelValue.rounds ?? 5)"
        :label="t('education.rounds')"
        :options="roundOptions"
        show-label
        @update:model-value="setNumber('rounds', $event)"
      />

      <AppInput
        :disabled="disabled"
        v-if="assignment"
        id="activity-config-attempts"
        :model-value="modelValue.maxAttempts ?? 5"
        :label="t('education.homeworkMaxAttempts')"
        type="number"
        stepper
        min="1"
        max="20"
        @update:model-value="setNumber('maxAttempts', $event)"
      />
    </template>
  </fieldset>
</template>

<style scoped>
.edu-config-fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr));
  gap: var(--space-12);
  min-width: 0;
  padding: 0;
  margin: 0 0 var(--space-12);
  border: 0;
}
</style>
