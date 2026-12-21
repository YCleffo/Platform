<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import { isoToZonedDateTime, zonedDateTimeToIso } from '@/shared/formatting/calendar';
import type { Group } from './educationTypes';
import { educationApi } from './api';
import EducationGroupPicker from './EducationGroupPicker.vue';
import { curriculumLessonOptions, curriculumSnapshotLabel } from './curriculum';
import { useEducationWorkspace } from './workspace';
import { useEducationFeedback, useEducationMutation, useEducationResource } from './resources';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { useEducationI18n } from './i18n';
const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const { issue } = useEducationFeedback();
const id = computed(() => String(route.params.id ?? ''));
const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => {
    const lesson = await educationApi.lesson(org, id.value, signal);
    return { lesson };
  },
  [id],
);
const title = ref('');
const groupId = ref('');
const selectedGroup = ref<Group | null>(null);
const curriculumLessonId = ref('');
const startsAt = ref('');
const endsAt = ref('');
const location = ref('');
const localError = ref('');
const snapshot = () =>
  JSON.stringify([
    title.value,
    groupId.value,
    curriculumLessonId.value,
    startsAt.value,
    endsAt.value,
    location.value,
  ]);
const baseline = ref<string | null>(null);
const dirty = computed(() => baseline.value !== null && baseline.value !== snapshot());
let loaded = false;
watch(
  [id, () => workspace.revision],
  () => {
    loaded = false;
    baseline.value = null;
    selectedGroup.value = null;
    groupId.value = '';
  },
  { flush: 'sync' },
);
watch(
  groupId,
  (group) => {
    const lesson = data.value?.lesson;
    curriculumLessonId.value = lesson?.groupId === group ? (lesson.curriculumLessonId ?? '') : '';
  },
  { flush: 'sync' },
);
watch(
  data,
  (value) => {
    if (!value || loaded) return;
    loaded = true;
    title.value = value.lesson.title;
    groupId.value = value.lesson.groupId;
    curriculumLessonId.value = value.lesson.curriculumLessonId ?? '';
    startsAt.value = isoToZonedDateTime(value.lesson.startsAt, workspace.header!.timezone);
    endsAt.value = isoToZonedDateTime(value.lesson.endsAt, workspace.header!.timezone);
    location.value = value.lesson.location;
    baseline.value = snapshot();
  },
  { immediate: true },
);
const curriculum = useOrganizationResource(
  () => workspace.organizationId,
  async (org, signal) => {
    const group = groupId.value;
    if (!group) return null;
    const programs = await educationApi.groupPrograms(org, group, signal);
    return curriculumLessonOptions(programs.items);
  },
  [groupId],
);
const curriculumOptions = computed(() => {
  const current = data.value?.lesson;
  const options = [...(curriculum.data.value ?? [])];
  const linkedId = current?.curriculumLessonId;
  if (
    current?.groupId === groupId.value &&
    linkedId &&
    !options.some((option) => option.value === linkedId)
  ) {
    options.unshift({
      value: linkedId,
      label: curriculumSnapshotLabel(current.curriculumSnapshot) || t('education.curriculumLesson'),
    });
  }
  return [{ value: '', label: t('education.noCurriculumLesson') }, ...options];
});
const locked = computed(() => !!data.value && data.value.lesson.status !== 'scheduled');
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
const actionMessage = computed(() => {
  if (localError.value) return localError.value;
  if (!actionError.value) return null;
  return uncertain.value ? t('education.uncertain') : issue(actionError.value);
});
async function submit(): Promise<void> {
  const lesson = data.value?.lesson;
  if (!lesson || locked.value || !selectedGroup.value) return;
  localError.value = '';
  let start = '';
  let end = '';
  try {
    start = zonedDateTimeToIso(startsAt.value, workspace.header!.timezone);
    end = zonedDateTimeToIso(endsAt.value, workspace.header!.timezone);
    if (Date.parse(end) <= Date.parse(start)) throw new RangeError();
  } catch {
    localError.value = t('education.invalidTime');
    return;
  }
  await mutation.run(
    () =>
      educationApi.updateLesson(workspace.organizationId, id.value, {
        title: title.value,
        groupId: groupId.value,
        startsAt: start,
        endsAt: end,
        location: location.value,
        ...(groupId.value !== lesson.groupId ||
        curriculumLessonId.value !== (lesson.curriculumLessonId ?? '')
          ? { curriculumLessonId: curriculumLessonId.value || null }
          : {}),
      }),
    async () => {
      baseline.value = snapshot();
      await workspace.refreshHeader();
      await router.push(`/lessons/${id.value}`);
    },
  );
}
</script>
<template>
  <AppFormPage
    class="edu-page-title"
    :title="t('education.editLesson')"
    :back-to="`/lessons/${id}`"
    :loading="loading"
    :error="error ? issue(error) : null"
    :action-error="actionMessage"
    :unsaved="dirty && !locked"
    guard-unsaved
    :submitting="busy || uncertain"
    :show-actions="!locked"
    :submit-disabled="!selectedGroup"
    :show-cancel="false"
    :submit-label="t(busy ? 'education.loading' : 'education.save')"
    @submit="submit"
    @retry="refresh"
  >
    <template #header-actions>
      <AppButton
        v-if="uncertain"
        :to="`/lessons/${id}`"
        variant="soft"
      >
        {{ t('education.checkList') }}
      </AppButton>
    </template>
    <p
      v-if="locked"
      class="app-notice"
    >
      {{ t('education.lessonLocked') }}
    </p>
    <template v-if="data && !locked">
      <AppInput
        id="education-edit-title"
        v-model="title"
        :label="t('education.name')"
        :maxlength="160"
        required
        :disabled="busy || uncertain"
      />
      <EducationGroupPicker
        id="education-edit-group"
        v-model="groupId"
        :label="t('education.group')"
        :same-owner-as="data.lesson.groupId"
        :disabled="busy || uncertain"
        @update:selection="selectedGroup = $event"
      />
      <AppDropdown
        v-if="groupId"
        id="education-edit-curriculum-lesson"
        v-model="curriculumLessonId"
        :label="t('education.curriculumLesson')"
        show-label
        :options="curriculumOptions"
        :disabled="busy || uncertain || curriculum.loading.value"
      />
      <AppErrorState
        v-if="curriculum.error.value"
        :message="issue(curriculum.error.value)"
      >
        <AppButton
          leading-icon="restart"
          variant="secondary"
          @click="curriculum.refresh"
        >
          {{ t('education.retry') }}
        </AppButton>
      </AppErrorState>
      <p class="app-secondary-text">
        {{ t('education.timezone') }}: {{ workspace.header!.timezone }}
      </p>
      <AppInput
        id="education-edit-starts-at"
        v-model="startsAt"
        type="datetime-local"
        :label="t('education.startsAt')"
        required
        :disabled="busy || uncertain"
      />
      <AppInput
        id="education-edit-ends-at"
        v-model="endsAt"
        type="datetime-local"
        :label="t('education.endsAt')"
        required
        :disabled="busy || uncertain"
      />
      <AppInput
        id="education-edit-location"
        v-model="location"
        :label="t('education.location')"
        :maxlength="240"
        :disabled="busy || uncertain"
      />
    </template>
  </AppFormPage>
</template>
