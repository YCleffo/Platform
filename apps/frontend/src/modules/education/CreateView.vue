<script setup lang="ts">
import { useScheduleInterval } from './useScheduleInterval';
import { personLabel } from '@/shared/formatting/person';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { ApiError } from '@/shared/api/errors';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import { zonedDay } from '@/shared/formatting/calendar';
import { calendarPeriod, calendarQuery, eventLocation } from './educationCalendar';
import type { Group } from './educationTypes';
import { educationApi } from './api';
import EducationGroupPicker from './EducationGroupPicker.vue';
import { curriculumLessonOptions } from './curriculum';
import { useEducationWorkspace } from './workspace';
import { useEducationMutation, useEducationResource, useEducationFeedback } from './resources';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { useEducationI18n } from './i18n';
import { educationFileAccept, educationFileLimit } from './fileTransfer';
const props = defineProps<{
  kind: 'lesson' | 'event' | 'group' | 'student' | 'material';
}>();
const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const auth = useAdminAuthStore();
const { t } = useEducationI18n();
const { issue, stateError, actionFailure } = useEducationFeedback();
const titles = {
  lesson: 'createLesson',
  event: 'createEvent',
  group: 'createGroup',
  student: 'addStudent',
  material: 'uploadMaterials',
};
const existingStudentId = computed(() =>
  props.kind === 'student' && typeof route.query.student === 'string' ? route.query.student : '',
);
const title = computed(() =>
  t(existingStudentId.value ? 'education.addToAnotherGroup' : `education.${titles[props.kind]}`),
);
const existingStudent = useEducationResource(
  (org, signal) =>
    existingStudentId.value
      ? educationApi.student(org, existingStudentId.value, signal)
      : Promise.resolve(null),
  [existingStudentId],
);
const canCreateStudent = computed(() => auth.can('education.students.create'));
const name = ref('');
let groupRequest: { id: string; name: string } | null = null;
const initialGroupId = typeof route.query.group === 'string' ? route.query.group : '';
const groupId = ref(initialGroupId);
const selectedGroup = ref<Group | null>(null);
const personId = ref('');
const studentMode = ref<'new' | 'existing'>(
  !canCreateStudent.value || existingStudentId.value
    ? 'existing'
    : typeof route.query.mode === 'string' && ['new', 'existing'].includes(route.query.mode)
      ? (route.query.mode as 'new' | 'existing')
      : 'new',
);
const studentModeTabs = computed<AppTabItem[]>(() => [
  ...(canCreateStudent.value ? [{ value: 'new', label: t('education.newStudent') }] : []),
  { value: 'existing', label: t('education.existingStudent') },
]);
const givenName = ref('');
const familyName = ref('');
const middleName = ref('');
const birthDate = ref('');
const curriculumLessonId = ref('');
const location = ref('');
const eventKind = ref('meeting');
const file = ref<File | null>(null);
const initialPeriod = calendarPeriod(route.query, workspace.header!.date);
const selectedDate = initialPeriod.date;
const startsAt = ref(`${selectedDate}T10:00`);
const endsAt = ref(`${selectedDate}T11:00`);
const { interval, startField, endField, startError, endError } = useScheduleInterval(
  startsAt,
  endsAt,
  () => workspace.header?.timezone,
);
const snapshot = () =>
  JSON.stringify([
    name.value,
    groupId.value,
    personId.value,
    givenName.value,
    familyName.value,
    middleName.value,
    birthDate.value,
    curriculumLessonId.value,
    location.value,
    eventKind.value,
    startsAt.value,
    endsAt.value,
    file.value && [file.value.name, file.value.size, file.value.lastModified],
  ]);
const baseline = ref(snapshot());
const dirty = computed(() => baseline.value !== snapshot());
const localError = ref('');
const choices = useEducationResource(
  (org, signal) =>
    props.kind === 'student' && studentMode.value === 'existing' && !existingStudentId.value
      ? educationApi.candidates(org, 0, signal)
      : Promise.resolve(null),
  [studentMode],
);
const curriculum = useOrganizationResource(
  () => workspace.organizationId,
  async (org, signal) => {
    const group = selectedGroup.value?.id;
    if (props.kind !== 'lesson' || !group) return null;
    const programs = await educationApi.groupPrograms(org, group, signal);
    return curriculumLessonOptions(programs.items);
  },
  [selectedGroup],
);
const curriculumOptions = computed(() => [
  { value: '', label: t('education.noCurriculumLesson') },
  ...(curriculum.data.value ?? []),
]);
watch(
  groupId,
  () => {
    curriculumLessonId.value = '';
  },
  { flush: 'sync' },
);
const needsGroup = computed(() => props.kind === 'student' || props.kind === 'lesson');
const submitDisabled = computed(
  () =>
    (needsGroup.value && !selectedGroup.value) ||
    (props.kind === 'group' && !name.value.trim()) ||
    (props.kind === 'student' &&
      (existingStudentId.value
        ? existingStudent.data.value?.id !== existingStudentId.value
        : studentMode.value === 'existing' && !personId.value)),
);
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
const formError = computed(() => {
  if (localError.value) return localError.value;
  if (!actionError.value) return '';
  if (props.kind === 'group' && uncertain.value) return '';
  return uncertain.value ? t('education.uncertain') : issue(actionError.value);
});
async function reconcileGroup(): Promise<void> {
  if (!groupRequest || !uncertain.value || busy.value) return;
  const org = workspace.organizationId;
  const revision = workspace.revision;
  const request = groupRequest;
  busy.value = true;
  try {
    const group = await educationApi.group(org, request.id);
    if (revision === workspace.revision) {
      baseline.value = snapshot();
      await router.replace(`/groups/${group.id}`);
    }
  } catch (caught) {
    if (revision !== workspace.revision) return;
    if (caught instanceof ApiError && caught.status === 404) {
      // Keep the creation ID if the first request is still finishing on the server.
      uncertain.value = false;
      actionError.value = null;
    } else actionError.value = caught;
  } finally {
    if (revision === workspace.revision) busy.value = false;
  }
}
const listPath = computed(() => {
  if (existingStudentId.value) {
    return typeof route.query.fromGroup === 'string'
      ? { name: 'education-group', params: { id: route.query.fromGroup } }
      : { name: 'education-student', params: { id: existingStudentId.value } };
  }
  return props.kind === 'group'
    ? '/people?tab=groups'
    : props.kind === 'student'
      ? '/people'
      : props.kind === 'material'
        ? '/materials'
        : { path: '/calendar', query: calendarQuery(initialPeriod) };
});
const moreBusy = ref(false);
const moreError = ref<unknown>(null);
async function moreCandidates(): Promise<void> {
  const previous = choices.data.value;
  if (!previous || previous.nextOffset === null || moreBusy.value) return;
  const version = workspace.revision;
  moreBusy.value = true;
  moreError.value = null;
  try {
    const next = await educationApi.candidates(workspace.organizationId, previous.nextOffset);
    if (version === workspace.revision && choices.data.value === previous)
      choices.data.value = { ...next, items: [...previous.items, ...next.items] };
  } catch (caught) {
    if (version === workspace.revision) moreError.value = caught;
  } finally {
    if (version === workspace.revision) moreBusy.value = false;
  }
}
async function submit(): Promise<void> {
  if (submitDisabled.value) return;
  localError.value = '';
  const org = workspace.organizationId;
  let start = '';
  let end = '';
  if (props.kind === 'lesson' || props.kind === 'event') {
    const time = interval();
    if (!time) return;
    ({ start, end } = time);
  }
  if (props.kind === 'material' && (!file.value || file.value.size > educationFileLimit)) {
    localError.value = t('education.fileHint');
    return;
  }
  await mutation.run(
    async () => {
      switch (props.kind) {
        case 'group': {
          const requested = name.value.trim();
          if (groupRequest?.name !== requested)
            groupRequest = { id: crypto.randomUUID(), name: requested };
          return educationApi.createGroup(org, groupRequest.name, groupRequest.id);
        }
        case 'student':
          if (existingStudentId.value)
            return educationApi.enrollStudent(org, existingStudentId.value, groupId.value);
          return studentMode.value === 'new' && canCreateStudent.value
            ? educationApi.createStudent(org, {
                givenName: givenName.value,
                familyName: familyName.value,
                ...(middleName.value ? { middleName: middleName.value } : {}),
                ...(birthDate.value ? { birthDate: birthDate.value } : {}),
                groupId: groupId.value,
              })
            : educationApi.enroll(org, personId.value, groupId.value);
        case 'lesson':
          return educationApi.createLesson(org, {
            title: name.value,
            groupId: groupId.value,
            startsAt: start,
            endsAt: end,
            location: location.value,
            curriculumLessonId: curriculumLessonId.value || null,
          });
        case 'event':
          return educationApi.createEvent(org, {
            title: name.value,
            kind: eventKind.value,
            startsAt: start,
            endsAt: end,
            location: location.value,
          });
        case 'material':
          return educationApi.upload(
            org,
            file.value!,
            typeof route.query.lesson === 'string' ? route.query.lesson : undefined,
          );
      }
    },
    async (result) => {
      baseline.value = snapshot();
      if (props.kind === 'group') await router.push(`/groups/${result.id}`);
      else if (props.kind === 'student')
        await router.push(
          existingStudentId.value ? `/students/${result.id}` : `/groups/${groupId.value}`,
        );
      else if (props.kind === 'lesson') await router.push(`/lessons/${result.id}`);
      else if (props.kind === 'event')
        await router.push(
          eventLocation(initialPeriod, zonedDay(start, workspace.header!.timezone), result.id),
        );
      else if (props.kind === 'material' && typeof route.query.lesson === 'string')
        await router.push(`/lessons/${route.query.lesson}/materials`);
      else await router.push(listPath.value);
      await workspace.refreshHeader();
    },
  );
}
</script>
<template>
  <AppFormPage
    :title="title"
    :back-to="listPath"
    :cancel-to="listPath"
    :unsaved="dirty"
    guard-unsaved
    :action-error="formError || null"
    :submitting="busy"
    :submit-label="t('education.save')"
    :submit-disabled="submitDisabled || uncertain"
    @submit="submit"
  >
    <div class="app-field-stack">
      <AppInput
        v-if="kind !== 'student' && kind !== 'material'"
        id="education-create-title"
        v-model="name"
        :label="t('education.name')"
        :maxlength="160"
        required
        :disabled="busy || uncertain"
      />
      <AppErrorState
        inline
        v-if="kind === 'group' && uncertain"
        v-bind="actionFailure(actionError, uncertain)"
        @retry="reconcileGroup"
      />
      <template v-if="existingStudentId">
        <AppContentState
          :loading="existingStudent.loading.value"
          v-bind="stateError(existingStudent.error.value)"
          retry
          @retry="existingStudent.refresh"
        />
        <p
          v-if="existingStudent.data.value"
          class="app-multiline"
        >
          <strong>{{ personLabel(existingStudent.data.value.name) }}</strong>
        </p>
        <p class="app-secondary-text">{{ t('education.addToAnotherGroupHint') }}</p>
      </template>
      <template v-else-if="kind === 'student'">
        <AppTabs
          :model-value="studentMode"
          :items="studentModeTabs"
          :label="t('education.addStudent')"
          size="s"
          @update:model-value="(value) => (studentMode = value as 'new' | 'existing')"
        >
          <template #panel="{ value }">
            <div
              v-if="value === 'new'"
              class="app-field-stack"
            >
              <AppInput
                id="student-family-name"
                v-model="familyName"
                :label="t('education.familyName')"
                :maxlength="160"
                required
                :disabled="busy || uncertain"
              />
              <AppInput
                id="student-given-name"
                v-model="givenName"
                :label="t('education.givenName')"
                :maxlength="160"
                required
                :disabled="busy || uncertain"
              />
              <AppInput
                id="student-middle-name"
                v-model="middleName"
                :label="t('education.middleName')"
                :maxlength="160"
                :disabled="busy || uncertain"
              />
              <AppInput
                id="student-birth-date"
                v-model="birthDate"
                type="date"
                :label="t('education.birthDate')"
                :disabled="busy || uncertain"
              />
            </div>
            <div v-else>
              <AppContentState
                v-if="choices.loading.value || choices.error.value"
                :loading="choices.loading.value"
                v-bind="stateError(choices.error.value)"
                retry
                @retry="choices.refresh"
              />
              <AppContentState
                v-else-if="!choices.data.value?.items.length"
                :empty="t('education.noCandidates')"
              />
              <AppDropdown
                id="education-create-person"
                v-model="personId"
                :label="t('education.choosePerson')"
                show-label
                :options="
                  choices.data.value?.items.map((item) => ({
                    value: item.id,
                    label: personLabel(item.name),
                  })) ?? []
                "
                :disabled="busy || uncertain"
              />
              <AppButton
                v-if="choices.data.value && choices.data.value.nextOffset !== null"
                type="button"
                variant="secondary"
                :loading="moreBusy"
                @click="moreCandidates"
              >
                {{ t('education.loadMore') }}
              </AppButton>
            </div>
          </template>
        </AppTabs>
      </template>
      <EducationGroupPicker
        v-if="needsGroup && (!existingStudentId || existingStudent.data.value)"
        id="education-create-group"
        v-model="groupId"
        :label="t('education.group')"
        :disabled="busy || uncertain"
        :student-id="existingStudentId || undefined"
        @update:selection="selectedGroup = $event"
      />
      <AppDropdown
        v-if="kind === 'lesson' && groupId"
        id="education-curriculum-lesson"
        v-model="curriculumLessonId"
        :label="t('education.curriculumLesson')"
        show-label
        :options="curriculumOptions"
        :disabled="busy || uncertain || curriculum.loading.value"
      />
      <AppContentState
        v-if="kind === 'lesson' && curriculum.error.value"
        v-bind="stateError(curriculum.error.value)"
        retry
        @retry="curriculum.refresh"
      />
      <template v-if="kind === 'lesson' || kind === 'event'">
        <p class="app-secondary-text">
          {{ t('education.timezone') }}: {{ workspace.header!.timezone }}
        </p>
        <AppInput
          id="education-starts-at"
          v-model="startsAt"
          ref="startField"
          :error="startError"
          type="datetime-local"
          :label="t('education.startsAt')"
          required
          :disabled="busy || uncertain"
        />
        <AppInput
          id="education-ends-at"
          v-model="endsAt"
          ref="endField"
          :error="endError"
          type="datetime-local"
          :label="t('education.endsAt')"
          required
          :disabled="busy || uncertain"
        />
        <AppInput
          id="education-location"
          v-model="location"
          :label="t('education.location')"
          :maxlength="240"
          :disabled="busy || uncertain"
        />
      </template>
      <AppDropdown
        v-if="kind === 'event'"
        id="education-event-kind"
        v-model="eventKind"
        :label="t('education.kind')"
        show-label
        :options="
          ['meeting', 'birthday', 'other'].map((value) => ({
            value,
            label: t(`education.${value}`),
          }))
        "
        :disabled="busy || uncertain"
      />
      <AppFileDropzone
        v-if="kind === 'material'"
        v-model="file"
        :accept="educationFileAccept"
        :label="t('education.file')"
        :hint="t('education.fileHint')"
        :disabled="busy || uncertain"
        :busy="busy"
      />
      <p
        v-if="moreError"
        role="alert"
        class="app-feedback-error"
      >
        {{ issue(moreError) }}
      </p>
      <div
        v-if="uncertain"
        class="app-inline-actions"
      >
        <AppButton
          :to="listPath"
          variant="soft"
        >
          {{ t('education.checkList') }}
        </AppButton>
      </div>
    </div>
  </AppFormPage>
</template>
