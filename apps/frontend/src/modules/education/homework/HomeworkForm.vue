<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { formatDate } from '@/shared/formatting/date';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { actT } from '@/modules/activity/activityI18n';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { computed, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import {
  calendarWeek,
  zonedDay,
  isoToZonedDateTime,
  zonedDateTimeToIso,
} from '@/shared/formatting/calendar';
import type { Group } from '../educationTypes';
import { educationApi } from '../api';
import EducationGroupPicker from '../EducationGroupPicker.vue';
import EducationStudentPicker from '../EducationStudentPicker.vue';
import { useEducationWorkspace } from '../workspace';
import { useEducationI18n } from '../i18n';
import { useEducationFeedback } from '../resources';
import ActivityConfigFields from '../ActivityConfigFields.vue';
import { defaultActivityConfig, homeworkActivities, homeworkActivityCode } from '../activityTypes';
import { useTeacherActivityCatalog } from '../activityCatalog';
import {
  homeworkApi,
  type HomeworkAssignment,
  type HomeworkDetail,
  type HomeworkInput,
} from './api';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
const props = defineProps<{ assignment?: HomeworkAssignment }>();
const emit = defineEmits<{ saved: [detail: HomeworkDetail]; cancel: [] }>();
const workspace = useEducationWorkspace(),
  route = useRoute();
const { t, locale } = useEducationI18n(),
  { issue, stateError } = useEducationFeedback();
const catalog = useTeacherActivityCatalog();
const pickedGroup = ref<Group | null>(null);
const timezone = computed(() => workspace.header?.timezone ?? workspace.context?.timezone ?? 'UTC');
const lessonDate = ref(
  workspace.header?.date ?? zonedDay(new Date().toISOString(), timezone.value),
);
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
  groupId:
    !props.assignment && typeof route.query.groupId === 'string' ? route.query.groupId : null,
  studentIds:
    !props.assignment && typeof route.query.studentId === 'string' ? [route.query.studentId] : [],
  lessonId: props.assignment ? null : queryLessonId,
  dueAt: null,
  allowLate: false,
  activityCode: null,
  activityConfig: { timeLimitSeconds: 30, language: 'ru' },
  maxAttempts: 3,
  attemptPolicy: 'best',
});
const form = reactive<HomeworkInput>(initial());
const dueLocal = ref('');
const baseline = ref<HomeworkInput>(initial());
const baselineDue = ref('');
function resetBaseline() {
  baseline.value = JSON.parse(JSON.stringify(form)) as HomeworkInput;
  baselineDue.value = dueLocal.value;
}
function cancel() {
  resetBaseline();
  emit('cancel');
}
const dirty = computed(
  () =>
    JSON.stringify(form) !== JSON.stringify(baseline.value) || dueLocal.value !== baselineDue.value,
);
const localError = ref('');
function localDate(value: string | null): string {
  return value ? isoToZonedDateTime(value, timezone.value) : '';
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
    resetBaseline();
  },
  { immediate: true },
);
const groupChoice = computed({
  get: () => form.groupId ?? '',
  set: (value: string | string[]) => {
    const groupId = String(value) || null;
    if (form.groupId !== groupId) {
      form.studentIds = [];
      form.lessonId = null;
    }
    form.groupId = groupId;
  },
});
const groupUnresolved = computed(() => !!form.groupId && pickedGroup.value?.id !== form.groupId);
const lessonChoice = computed({
  get: () => form.lessonId ?? '',
  set: (value: string | string[]) => {
    form.lessonId = String(value) || null;
  },
});
const activity = computed(() => form.type === 'typing' || form.type === 'activity');
const activityCode = computed(() => homeworkActivityCode(form));
const activityAvailable = computed(() => !activity.value || catalog.has(activityCode.value ?? ''));
const games = computed(() => homeworkActivities.filter(({ code }) => catalog.has(code)));
const typeOptions = computed(() =>
  (['text', 'files', 'typing', 'activity'] as const)
    .map((value) => ({
      value,
      label: t(`education.homework${value[0]!.toUpperCase()}${value.slice(1)}`),
      disabled:
        (value === 'typing' && !catalog.has('platform-typing')) ||
        (value === 'activity' && !games.value.length),
    }))
    .filter((option) => !option.disabled || option.value === form.type),
);
const gameOptions = computed(() =>
  homeworkActivities
    .filter(({ code }) => catalog.has(code) || code === form.activityCode)
    .map(({ code, label }) => ({ value: code, label: t(label), disabled: !catalog.has(code) })),
);
function chooseGame(code: string): void {
  if (!catalog.has(code)) return;
  form.activityCode = code;
  form.activityConfig = defaultActivityConfig(code);
}
const gameChoice = computed({
  get: () => form.activityCode ?? '',
  set: (value: string | string[]) => chooseGame(String(value)),
});
const typeChoice = computed({
  get: () => form.type,
  set: (value: string | string[]) => {
    const option = typeOptions.value.find((item) => item.value === value);
    if (!option || option.disabled || option.value === form.type) return;
    form.type = option.value;
    if (option.value === 'typing') chooseGame('platform-typing');
    else if (option.value === 'activity' && !catalog.has(form.activityCode ?? '')) {
      const code = games.value[0]?.code;
      if (code) chooseGame(code);
    }
  },
});
const editable = computed(() => !props.assignment || props.assignment.status === 'DRAFT');
const linkedLessonId = computed(() => {
  const id = props.assignment ? props.assignment.lessonId : queryLessonId;
  return id && form.lessonId === id ? id : '';
});
const {
  data: linkedLesson,
  loading: linkLoading,
  error: linkError,
  refresh: retryLink,
} = useOrganizationResource(
  () => (linkedLessonId.value ? workspace.organizationId : ''),
  (org, signal) => educationApi.lesson(org, linkedLessonId.value, signal),
  [linkedLessonId],
);
watch(
  linkedLesson,
  (lesson) => {
    if (!lesson || lesson.id !== linkedLessonId.value) return;
    lessonDate.value = zonedDay(lesson.startsAt, timezone.value);
    if (props.assignment || (form.groupId && form.groupId !== lesson.groupId)) return;
    if (!form.groupId) {
      form.groupId = lesson.groupId;
      baseline.value.groupId = lesson.groupId;
    }
    if (!form.title) {
      form.title = lesson.title;
      baseline.value.title = lesson.title;
    }
  },
  { flush: 'sync' },
);
const invalidLink = computed(
  () =>
    !!linkedLessonId.value &&
    !linkLoading.value &&
    (!linkedLesson.value ||
      linkedLesson.value.id !== linkedLessonId.value ||
      linkedLesson.value.groupId !== form.groupId),
);
const {
  data: schedule,
  loading,
  error,
  refresh,
} = useOrganizationResource(
  () =>
    form.groupId && lessonDate.value && !linkLoading.value && !invalidLink.value
      ? workspace.organizationId
      : '',
  (org, signal) => {
    const week = calendarWeek(lessonDate.value);
    return educationApi.schedule(org, week[0]!, week[6]!, signal);
  },
  [lessonDate],
);
const lessons = computed(() => {
  const items = (schedule.value?.lessons ?? []).filter((item) => item.groupId === form.groupId);
  const linked = linkedLesson.value;
  if (linked && !invalidLink.value && !items.some((item) => item.id === linked.id))
    items.unshift(linked);
  return items;
});
const lessonUnresolved = computed(
  () =>
    editable.value &&
    !!form.lessonId &&
    !lessons.value.some((lesson) => lesson.id === form.lessonId),
);
function changeLessonDate(value: string | number) {
  const next = String(value);
  if (next === lessonDate.value) return;
  form.lessonId = null;
  lessonDate.value = next;
}
const {
  busy,
  error: actionError,
  uncertain,
  run,
} = useOrganizationMutation(
  () => workspace.organizationId,
  () => props.assignment?.id ?? 'new',
);
async function save(): Promise<void> {
  localError.value = '';
  if (!activityAvailable.value) return;
  let deadline: string | null = null;
  try {
    deadline = dueLocal.value ? zonedDateTimeToIso(dueLocal.value, timezone.value) : null;
  } catch {
    localError.value = t('education.homeworkInvalid');
    return;
  }
  if (
    !form.title.trim() ||
    !form.instructions.trim() ||
    (!form.groupId && !form.studentIds.length) ||
    groupUnresolved.value ||
    lessonUnresolved.value ||
    (activity.value &&
      gameChoice.value === 'platform-assessment' &&
      !form.activityConfig.assessmentId) ||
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
    activityCode: activityCode.value,
    activityConfig: {
      ...form.activityConfig,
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
    (result) => {
      resetBaseline();
      emit('saved', result);
    },
  );
}
</script>
<template>
  <AppFormPage
    :title="assignment ? undefined : t('education.createHomework')"
    :back-to="assignment ? undefined : '/homework'"
    :width="assignment ? 'full' : 'standard'"
    :unsaved="dirty"
    guard-unsaved
    :action-error="
      uncertain
        ? t('education.homeworkUncertain')
        : localError || (actionError ? issue(actionError) : null)
    "
    :submitting="busy"
    :submit-disabled="uncertain || groupUnresolved || lessonUnresolved || !activityAvailable"
    :submit-label="t('education.save')"
    :cancel-label="t('education.back')"
    @submit="save"
    @cancel="cancel"
  >
    <AppInput
      id="homework-title"
      :autofocus="!assignment"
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
      v-model="typeChoice"
      :label="t('education.homeworkType')"
      show-label
      :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      :options="typeOptions"
    />
    <AppContentState
      v-if="catalog.error.value || (!catalog.items.value && catalog.loading.value)"
      :loading="catalog.loading.value"
      v-bind="stateError(catalog.error.value)"
      compact
      retry
      @retry="catalog.refresh"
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
    <EducationStudentPicker
      v-model="form.studentIds"
      multiple
      :group-id="form.groupId"
      :label="t('education.students')"
      :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
    />
    <p
      v-if="form.studentIds.length"
      class="app-secondary-text"
    >
      {{ t('education.homeworkRecipients') }}: {{ form.studentIds.length }}
    </p>
    <AppContentState
      :loading="linkLoading"
      v-bind="stateError(linkError)"
      retry
      @retry="retryLink"
    />
    <template v-if="invalidLink">
      <AppContentState
        v-if="!linkError"
        :error="t('education.homeworkWrongLessonGroup')"
      />
      <AppButton
        v-if="editable"
        variant="secondary"
        :disabled="busy"
        @click="form.lessonId = null"
      >
        {{ t('education.homeworkUnlinkLesson') }}
      </AppButton>
    </template>
    <template v-else-if="form.groupId && !linkLoading">
      <AppInput
        id="homework-lesson-date"
        :model-value="lessonDate"
        :disabled="busy || !editable"
        type="date"
        :label="t('education.date')"
        @update:model-value="changeLessonDate"
      />
      <AppContentState
        :loading="loading"
        v-bind="stateError(error)"
        retry
        @retry="refresh"
      />
      <AppDropdown
        v-if="schedule || lessons.length"
        id="homework-lesson"
        v-model="lessonChoice"
        :label="t('education.lesson')"
        show-label
        clearable
        :disabled="busy || !editable"
        :options="[
          { value: '', label: t('education.homeworkWithoutLesson') },
          ...lessons.map((lesson) => ({
            value: lesson.id,
            label: `${lesson.title} · ${formatDate(lesson.startsAt, locale, timezone)}`,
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
        :options="gameOptions"
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      />
      <ActivityConfigFields
        v-if="activityAvailable"
        v-model="form.activityConfig"
        assignment
        external-attempt-limit
        :activity-code="activityCode ?? undefined"
        :disabled="busy || (!!assignment && assignment.status !== 'DRAFT')"
      />
      <p
        v-else-if="catalog.items.value"
        role="status"
      >
        {{ actT('activityUnavailable') }}
      </p>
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
