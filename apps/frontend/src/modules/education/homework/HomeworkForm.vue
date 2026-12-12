<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { computed, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { calendarWeek, isoToZonedDateTime, zonedDateTimeToIso } from '@/shared/formatting/calendar';
import { educationApi, type Group } from '../api';
import EducationGroupPicker from '../EducationGroupPicker.vue';
import { useEducationWorkspace } from '../workspace';
import { useEducationI18n } from '../i18n';
import { useEducationError } from '../resources';
import EducationState from '../EducationState.vue';
import ActivityConfigFields from '../ActivityConfigFields.vue';
import { defaultActivityConfig } from '../activityTypes';
import {
  homeworkApi,
  type HomeworkAssignment,
  type HomeworkDetail,
  type HomeworkInput,
} from './api';
import { useOrganizationMutation, useOrganizationResource } from '../organizationResource';
const props = defineProps<{ assignment?: HomeworkAssignment }>();
const emit = defineEmits<{ saved: [detail: HomeworkDetail]; cancel: [] }>();
const workspace = useEducationWorkspace(),
  route = useRoute();
const { t } = useEducationI18n(),
  issue = useEducationError();
const studentOffset = ref(0);
const pickedGroup = ref<Group | null>(null);
const lessonDate = ref(workspace.header?.date ?? new Date().toISOString().slice(0, 10));
const queryLessonId =
  typeof route.query.lessonId === 'string'
    ? route.query.lessonId
    : typeof route.query.lesson === 'string'
      ? route.query.lesson
      : null;
const initial = (): HomeworkInput => ({
  title: '',
  description: '',
  instructions: '',
  type: 'text',
  groupId: typeof route.query.groupId === 'string' ? route.query.groupId : null,
  studentIds: typeof route.query.studentId === 'string' ? [route.query.studentId] : [],
  lessonId: queryLessonId,
  dueAt: null,
  allowLate: false,
  activityCode: null,
  activityConfig: { timeLimitSeconds: 30, language: 'ru' },
  maxAttempts: 3,
  attemptPolicy: 'best',
});
const form = reactive<HomeworkInput>(initial());
if (queryLessonId && !props.assignment && workspace.organizationId) {
  void educationApi
    .lesson(workspace.organizationId, queryLessonId)
    .then((lesson) => {
      if (lesson) {
        if (!form.groupId) form.groupId = lesson.groupId;
        if (!form.title) form.title = lesson.title;
      }
    })
    .catch(() => {});
}
const dueLocal = ref('');
const localError = ref('');
function localDate(value: string | null): string {
  return value ? isoToZonedDateTime(value, workspace.header?.timezone ?? 'UTC') : '';
}
watch(
  () => props.assignment,
  (assignment) => {
    const values = initial();
    if (assignment)
      for (const key of Object.keys(values) as (keyof HomeworkInput)[])
        Object.assign(values, { [key]: assignment[key] ?? values[key] });
    Object.assign(form, {
      ...values,
      studentIds: [...values.studentIds],
      activityConfig: { ...values.activityConfig },
    });
    dueLocal.value = localDate(assignment?.dueAt ?? null);
  },
  { immediate: true },
);
const groupChoice = computed({
  get: () => form.groupId ?? '',
  set: (value: string | string[]) => {
    form.groupId = String(value) || null;
  },
});
const groupUnresolved = computed(() => !!form.groupId && pickedGroup.value?.id !== form.groupId);
const lessonChoice = computed({
  get: () => form.lessonId ?? '',
  set: (value: string | string[]) => {
    form.lessonId = String(value) || null;
  },
});
const gameChoice = computed({
  get: () => form.activityCode ?? 'platform-typing',
  set: (value: string | string[]) => {
    form.activityCode = String(value);
    form.activityConfig = defaultActivityConfig(String(value));
  },
});
watch(
  () => form.type,
  (value) => {
    if (value === 'typing') {
      form.activityCode = 'platform-typing';
      form.activityConfig = defaultActivityConfig('platform-typing');
    }
  },
);
const {
  data: choices,
  loading,
  error,
  refresh,
} = useOrganizationResource(
  () => workspace.organizationId,
  async (org, signal) => {
    const week = calendarWeek(lessonDate.value);
    const [students, schedule] = await Promise.all([
      form.groupId
        ? educationApi.groupStudents(org, form.groupId, studentOffset.value, signal)
        : educationApi.students(org, studentOffset.value, signal),
      educationApi.schedule(org, week[0]!, week[6]!, signal),
    ]);
    return {
      students,
      lessons: schedule.lessons.filter(
        (lesson) => !form.groupId || lesson.groupId === form.groupId,
      ),
    };
  },
  [studentOffset, () => form.groupId, lessonDate],
);
watch(
  () => form.groupId,
  () => {
    studentOffset.value = 0;
  },
);
const {
  busy,
  error: actionError,
  uncertain,
  run,
} = useOrganizationMutation(
  () => workspace.organizationId,
  () => props.assignment?.id ?? 'new',
);
const activity = computed(() => form.type === 'typing' || form.type === 'activity');
async function save(): Promise<void> {
  localError.value = '';
  let deadline: string | null = null;
  try {
    deadline = dueLocal.value
      ? zonedDateTimeToIso(dueLocal.value, workspace.header?.timezone ?? 'UTC')
      : null;
  } catch {
    localError.value = t('education.homeworkInvalid');
    return;
  }
  if (
    !form.title.trim() ||
    !form.instructions.trim() ||
    (!form.groupId && !form.studentIds.length) ||
    groupUnresolved.value ||
    !Number.isInteger(Number(form.maxAttempts)) ||
    form.maxAttempts < 1 ||
    form.maxAttempts > 20
  ) {
    localError.value = t('education.homeworkInvalid');
    return;
  }
  const values: HomeworkInput = {
    ...form,
    title: form.title.trim(),
    dueAt: deadline,
    maxAttempts: Number(form.maxAttempts),
    activityCode: activity.value
      ? form.type === 'typing'
        ? 'platform-typing'
        : (form.activityCode ?? 'platform-typing')
      : null,
    activityConfig: {
      ...form.activityConfig,
      ...(form.activityConfig.minAccuracy !== undefined
        ? { minAccuracy: Number(form.activityConfig.minAccuracy) }
        : {}),
      ...(form.activityConfig.targetWpm !== undefined
        ? { targetWpm: Number(form.activityConfig.targetWpm) }
        : {}),
      maxAttempts: Number(form.maxAttempts),
    },
  };
  const mutable = {
    title: values.title,
    description: values.description,
    instructions: values.instructions,
    dueAt: values.dueAt,
    allowLate: values.allowLate,
    maxAttempts: values.maxAttempts,
  };
  await run(
    () =>
      props.assignment
        ? homeworkApi.update(workspace.organizationId, props.assignment.id, {
            ...(props.assignment.status === 'DRAFT' ? values : mutable),
            version: props.assignment.version,
          })
        : homeworkApi.create(workspace.organizationId, values),
    (result) => emit('saved', result),
  );
}
</script>
<template>
  <AppFormPage
    :title="assignment ? undefined : t('education.createHomework')"
    :back-to="assignment ? undefined : '/homework'"
    :width="assignment ? 'full' : 'standard'"
    :action-error="
      uncertain
        ? t('education.homeworkUncertain')
        : localError || (actionError ? issue(actionError) : null)
    "
    :submitting="busy"
    :submit-disabled="uncertain || groupUnresolved"
    :submit-label="t('education.save')"
    :cancel-label="t('education.back')"
    @submit="save"
    @cancel="emit('cancel')"
  >
    <AppInput
      id="homework-title"
      v-model="form.title"
      :label="t('education.homeworkTitle')"
      required
      maxlength="160"
      :disabled="busy"
    />
    <AppInput
      id="homework-description"
      v-model="form.description"
      :label="t('common.description')"
      multiline
      :rows="3"
      maxlength="8000"
      :disabled="busy"
    />
    <AppInput
      id="homework-instructions"
      v-model="form.instructions"
      :label="t('common.instructions')"
      multiline
      :rows="6"
      required
      maxlength="20000"
      :disabled="busy"
    />
    <AppDropdown
      v-model="form.type"
      :label="t('education.homeworkType')"
      show-label
      :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      :options="
        (['text', 'files', 'typing', 'activity'] as const).map((value) => ({
          value,
          label: t(`education.homework${value[0]!.toUpperCase()}${value.slice(1)}`),
        }))
      "
    />
    <p class="app-secondary-text">{{ t('education.homeworkRecipientHint') }}</p>
    <EducationGroupPicker
      id="education-homework-group"
      v-model="groupChoice"
      :label="t('education.group')"
      :active-only="!assignment || assignment.status === 'DRAFT'"
      :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      clearable
      @update:selection="pickedGroup = $event"
    />
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <template v-if="choices">
      <AppDropdown
        v-model="form.studentIds"
        multiple
        searchable
        :label="t('education.students')"
        show-label
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
        :options="
          choices.students.items.map((student) => ({
            value: student.id,
            label: student.name ?? student.id,
          }))
        "
      />
      <p
        v-if="form.studentIds.length"
        class="app-secondary-text"
      >
        {{ t('education.homeworkRecipients') }}: {{ form.studentIds.length }}
      </p>
      <div class="app-inline-actions">
        <AppButton
          v-if="studentOffset"
          variant="secondary"
          @click="studentOffset = Math.max(0, studentOffset - 50)"
        >
          {{ t('education.back') }}
        </AppButton>
        <AppButton
          v-if="choices.students.nextOffset !== null"
          variant="secondary"
          @click="studentOffset = choices.students.nextOffset!"
        >
          {{ t('education.loadMore') }} · {{ t('education.students') }}
        </AppButton>
      </div>
      <AppInput
        id="homework-lesson-date"
        v-model="lessonDate"
        type="date"
        :label="t('education.date')"
      />
      <AppDropdown
        v-model="lessonChoice"
        :label="t('education.lesson')"
        show-label
        clearable
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
        :options="[
          { value: '', label: t('education.noCurriculumLesson') },
          ...choices.lessons.map((lesson) => ({
            value: lesson.id,
            label: `${lesson.title} · ${lesson.startsAt.slice(0, 10)}`,
          })),
        ]"
      />
    </template>
    <AppInput
      id="homework-due"
      v-model="dueLocal"
      type="datetime-local"
      :label="t('education.homeworkDue')"
      :disabled="busy"
    />
    <AppCheckbox
      id="homework-allow-late"
      v-model="form.allowLate"
      :label="t('education.homeworkLateAllowed')"
      :disabled="busy"
    />
    <fieldset
      v-if="activity"
      class="app-field-stack"
    >
      <legend>{{ actT('exerciseSettings') }}</legend>
      <AppDropdown
        v-if="form.type === 'activity'"
        v-model="gameChoice"
        :label="t('education.activity')"
        show-label
        :options="[
          { value: 'platform-typing', label: 'Platform Typing' },
          { value: 'platform-logic', label: 'Platform Logic' },
          { value: 'platform-math-sprint', label: 'Platform Math Sprint' },
          { value: 'platform-quiz', label: 'Platform Quiz' },
          { value: 'platform-assessment', label: 'Platform Assessment Studio' },
        ]"
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      />
      <ActivityConfigFields
        v-model="form.activityConfig"
        :activity-code="form.activityCode ?? 'platform-typing'"
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      />
      <AppInput
        id="homework-min-accuracy"
        v-model="form.activityConfig.minAccuracy"
        type="number"
        stepper
        min="0"
        max="100"
        :label="t('education.minAccuracy')"
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      />
      <AppInput
        v-if="gameChoice === 'platform-typing'"
        id="homework-target-wpm"
        v-model="form.activityConfig.targetWpm"
        type="number"
        stepper
        min="0"
        max="500"
        :label="t('education.targetWpm')"
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      />
      <AppInput
        id="homework-attempts"
        v-model="form.maxAttempts"
        type="number"
        stepper
        min="1"
        max="20"
        :label="t('education.homeworkMaxAttempts')"
        :disabled="busy"
      />
      <AppDropdown
        v-model="form.attemptPolicy"
        :label="t('education.homeworkAttemptPolicy')"
        show-label
        :options="
          (['first', 'latest', 'best'] as const).map((value) => ({
            value,
            label: t(`education.homework${value[0]!.toUpperCase()}${value.slice(1)}`),
          }))
        "
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      />
    </fieldset>
  </AppFormPage>
</template>
