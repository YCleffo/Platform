<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { actT, activityCount, typingPracticeModeLabel } from '@/modules/activity/activityI18n';
import { computed, onScopeDispose, ref, watch } from 'vue';
import { ApiError } from '@/shared/api/errors';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AssessmentPolicyFields from '@/modules/activity/components/AssessmentPolicyFields.vue';
import { useEducationI18n } from './i18n';
import type { ActivityConfig } from './activityTypes';
import { activityApi, type ActivityItem } from '@/modules/activity/activityApi';
import { useEducationWorkspace } from './workspace';
import { useEducationFeedback, useEducationResource } from './resources';
const { stateError } = useEducationFeedback();

const props = defineProps<{
  modelValue: ActivityConfig;
  activityCode?: string;
  disabled?: boolean;
  assignment?: boolean;
  externalAttemptLimit?: boolean;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: ActivityConfig] }>();
const { t } = useEducationI18n();
const workspace = useEducationWorkspace();

const math = computed(() => props.activityCode === 'platform-math-sprint');
const logic = computed(() => props.activityCode === 'platform-logic');
const assessment = computed(() => props.activityCode === 'platform-assessment');
const codeTyping = computed(
  () =>
    props.activityCode === 'platform-typing' &&
    ['python', 'js'].includes(props.modelValue.mode ?? ''),
);
const searchInput = ref('');
const search = ref('');
const offset = ref(0);
const limit = 25;
let searchTimer: ReturnType<typeof setTimeout> | undefined;
const enabled = () => assessment.value && props.assignment === true;
const selectedId = () => props.modelValue.assessmentId;
function applySearch(): void {
  clearTimeout(searchTimer);
  search.value = searchInput.value.trim();
}
watch(searchInput, () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(applySearch, 250);
});
onScopeDispose(() => clearTimeout(searchTimer));
const published = useEducationResource(
  (org, signal) =>
    activityApi.listActivities(
      org,
      {
        pluginCode: 'platform-assessment',
        status: 'PUBLISHED',
        q: search.value.trim(),
        offset: offset.value,
        limit,
      },
      signal,
    ),
  [search, offset],
  enabled,
);
const selected = useEducationResource(
  async (org, signal) => {
    const id = selectedId();
    if (!id) return null;
    try {
      const item =
        published.data.value?.items.find((row) => row.id === id) ??
        (await activityApi.getActivity(org, id, signal));
      return {
        id,
        item:
          item.pluginCode === 'platform-assessment' && item.status === 'PUBLISHED' ? item : null,
      };
    } catch (caught) {
      if (caught instanceof ApiError && [403, 404].includes(caught.status))
        return { id, item: null };
      throw caught;
    }
  },
  [selectedId],
  enabled,
);

watch([search, () => workspace.revision], () => (offset.value = 0), { flush: 'sync' });

watch(published.data, (page) => {
  const first = page?.items[0];
  if (enabled() && !search.value && !offset.value && !selectedId() && first) {
    emit('update:modelValue', { ...props.modelValue, assessmentId: first.id });
  }
});

const publishedAssessments = computed<ActivityItem[]>(() => {
  const items = published.data.value?.items ?? [];
  const chosen = selected.data.value?.item;
  return chosen && chosen.id === selectedId() && !items.some((item) => item.id === chosen.id)
    ? [chosen, ...items]
    : items;
});
const assessmentOptions = computed(() => [
  { value: '', label: t('education.selectAssessmentPlaceholder') },
  ...publishedAssessments.value.map((item) => ({
    value: item.id,
    label: `${item.title} (${activityCount('questions', item.questionsCount)})`,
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
  ['words', 'sentences', 'numbers', 'code', 'accuracy', 'keys', 'python', 'js'].map((mode) => ({
    value: mode,
    label: typingPracticeModeLabel(mode),
  })),
);
const durationOptions = computed(() =>
  (math.value ? [30, 60, 90, 120] : [15, 30, 60]).map((seconds) => ({
    value: String(seconds),
    label: `${seconds} ${t('education.seconds')}`,
  })),
);
const roundOptions = computed(() =>
  [5, 10].map((rounds) => ({ value: String(rounds), label: String(rounds) })),
);

function setValue(key: keyof ActivityConfig, value: string | string[] | number | boolean): void {
  const normalized = Array.isArray(value) ? (value[0] ?? '') : value;
  emit('update:modelValue', {
    ...props.modelValue,
    [key]: normalized,
    ...(key === 'mode' && (normalized === 'python' || normalized === 'js')
      ? { language: 'en' }
      : {}),
  });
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
      <div
        v-if="assignment"
        class="app-field-stack"
      >
        <AppSearchField
          id="activity-config-assessment-search"
          v-model="searchInput"
          :label="t('education.search')"
          :disabled="disabled"
          :loading="published.loading.value"
          @keydown.enter.prevent
          @clear="applySearch"
          @submit="applySearch"
        />
        <AppDropdown
          id="activity-config-assessment"
          :disabled="disabled || published.loading.value"
          :model-value="modelValue.assessmentId || ''"
          :label="t('education.selectAssessment')"
          :options="assessmentOptions"
          :searchable="false"
          show-label
          @update:model-value="setValue('assessmentId', $event)"
        />
        <AppContentState
          v-if="published.error.value"
          v-bind="stateError(published.error.value)"
          retry
          @retry="published.refresh"
        />
        <AppContentState
          v-else-if="selected.error.value"
          v-bind="stateError(selected.error.value)"
          retry
          @retry="selected.refresh"
        />
        <p
          v-else-if="selected.data.value?.id === selectedId() && selected.data.value?.item === null"
          class="app-secondary-text"
          role="status"
        >
          {{ t('education.learningAssignmentUnavailable') }}
        </p>
        <p
          v-else-if="published.data.value?.items.length === 0"
          class="app-secondary-text"
          role="status"
        >
          {{ t(search ? 'education.noSearchResults' : 'education.noAssessments') }}
        </p>
        <AppPagination
          :offset="offset"
          :limit="limit"
          :next-offset="published.data.value?.nextOffset"
          :loading="published.loading.value"
          :label="t('education.selectAssessment')"
          @update:offset="offset = $event"
        />
      </div>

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
    </template>

    <!-- Standard Trainers Settings (Typing / Logic / Math) -->
    <template v-else>
      <AppDropdown
        :disabled="disabled || codeTyping"
        id="activity-config-language"
        :model-value="codeTyping ? 'en' : (modelValue.language ?? 'ru')"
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
          v-if="!math"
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
        v-if="assignment && !math"
        :disabled="disabled"
        id="activity-config-min-accuracy"
        :model-value="modelValue.minAccuracy"
        :label="t('education.minAccuracy')"
        type="number"
        stepper
        min="0"
        max="100"
        @update:model-value="setNumber('minAccuracy', $event)"
      />
      <AppInput
        v-if="assignment && !logic && !math"
        :disabled="disabled"
        id="activity-config-target-wpm"
        :model-value="modelValue.targetWpm"
        :label="t('education.targetWpm')"
        type="number"
        stepper
        min="0"
        max="500"
        @update:model-value="setNumber('targetWpm', $event)"
      />
    </template>
    <AppInput
      v-if="assignment && !externalAttemptLimit"
      :disabled="disabled"
      id="activity-config-attempts"
      :model-value="modelValue.maxAttempts ?? (assessment ? 1 : 5)"
      :label="t('education.homeworkMaxAttempts')"
      type="number"
      stepper
      min="1"
      max="20"
      @update:model-value="setNumber('maxAttempts', $event)"
    />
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
