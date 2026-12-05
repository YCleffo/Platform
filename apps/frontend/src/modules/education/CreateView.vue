<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppFormShell from '@/shared/ui/surfaces/AppFormShell.vue';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import { validDate } from '@/shared/formatting/temporal';
import { zonedDateTimeToIso } from '@/shared/formatting/calendar';
import { educationApi, type Page, type Group, type PersonChoice } from './api';
import { curriculumLessonOptions } from './curriculum';
import { useEducationWorkspace } from './workspace';
import { useEducationMutation, useEducationResource, useEducationError } from './resources';
import { useHomeworkResource } from './homework/resources';
import { useEducationI18n } from './i18n';
import { educationFileAccept, educationFileLimit } from './fileTransfer';
import EducationState from './EducationState.vue';
const props = defineProps<{
  kind: 'lesson' | 'event' | 'group' | 'student' | 'material';
}>();
const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const issue = useEducationError();
const titles = {
  lesson: 'createLesson',
  event: 'createEvent',
  group: 'createGroup',
  student: 'addStudent',
  material: 'uploadMaterials',
};
const title = computed(() => t(`education.${titles[props.kind]}`));
const name = ref('');
const initialGroupId = typeof route.query.group === 'string' ? route.query.group : '';
const groupId = ref(initialGroupId);
const personId = ref('');
const studentMode = ref(
  typeof route.query.mode === 'string' && ['new', 'existing'].includes(route.query.mode)
    ? route.query.mode
    : 'new',
);
const givenName = ref('');
const familyName = ref('');
const middleName = ref('');
const birthDate = ref('');
const curriculumLessonId = ref('');
const location = ref('');
const eventKind = ref('meeting');
const file = ref<File | null>(null);
const selectedDate =
  typeof route.query.date === 'string' && validDate(route.query.date)
    ? route.query.date
    : workspace.header!.date;
const startsAt = ref(`${selectedDate}T10:00`);
const endsAt = ref(`${selectedDate}T11:00`);
const localError = ref('');
const choices = useEducationResource(async (org, signal) => {
  const [groups, selectedGroup, candidates] = await Promise.all([
    ['lesson', 'student'].includes(props.kind) ? educationApi.groups(org, 0, signal) : null,
    ['lesson', 'student'].includes(props.kind) && initialGroupId
      ? educationApi.group(org, initialGroupId, signal).catch(() => null)
      : null,
    props.kind === 'student' ? educationApi.candidates(org, 0, signal) : null,
  ]);
  return { groups, selectedGroup, candidates };
});
const curriculum = useHomeworkResource(
  () => workspace.organizationId,
  async (org, signal) => {
    const group = groupId.value;
    if (props.kind !== 'lesson' || !group) return null;
    const programs = await educationApi.groupPrograms(org, group, signal);
    return curriculumLessonOptions(programs.items);
  },
  [groupId],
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
const { data, loading, error, refresh } = choices;
const groupOptions = computed(() => {
  const items = (data.value?.groups?.items ?? []).filter((item) => !item.archivedAt);
  const selected = data.value?.selectedGroup;
  return selected && !selected.archivedAt && !items.some((item) => item.id === selected.id)
    ? [selected, ...items]
    : items;
});
watch(
  () => data.value?.groups,
  (page) => {
    if (!page || initialGroupId === '' || data.value?.selectedGroup !== null) return;
    if (!page.items.some((item) => item.id === initialGroupId && !item.archivedAt))
      groupId.value = '';
  },
  { immediate: true },
);
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
const formError = computed(() => {
  if (localError.value) return localError.value;
  if (!actionError.value) return '';
  return uncertain.value ? t('education.uncertain') : issue(actionError.value);
});
const listPath = computed(() =>
  props.kind === 'group'
    ? '/people?tab=groups'
    : props.kind === 'student'
      ? '/people'
      : props.kind === 'material'
        ? '/materials'
        : `/calendar?date=${selectedDate}`,
);
const moreBusy = ref(false);
const moreError = ref<unknown>(null);
async function more(kind: 'groups' | 'candidates'): Promise<void> {
  const previous = data.value?.[kind];
  if (!previous || previous.nextOffset === null || moreBusy.value) return;
  const version = workspace.revision;
  moreBusy.value = true;
  moreError.value = null;
  try {
    const next: Page<Group> | Page<PersonChoice> =
      kind === 'groups'
        ? await educationApi.groups(workspace.organizationId, previous.nextOffset)
        : await educationApi.candidates(workspace.organizationId, previous.nextOffset);
    if (version === workspace.revision && data.value)
      data.value = {
        ...data.value,
        [kind]: { ...next, items: [...previous.items, ...next.items] },
      };
  } catch (caught) {
    if (version === workspace.revision) moreError.value = caught;
  } finally {
    if (version === workspace.revision) moreBusy.value = false;
  }
}
async function submit(): Promise<void> {
  localError.value = '';
  const org = workspace.organizationId;
  let start = '';
  let end = '';
  if (props.kind === 'lesson' || props.kind === 'event') {
    try {
      start = zonedDateTimeToIso(startsAt.value, workspace.header!.timezone);
      end = zonedDateTimeToIso(endsAt.value, workspace.header!.timezone);
      if (Date.parse(end) <= Date.parse(start)) throw new RangeError();
    } catch {
      localError.value = t('education.invalidTime');
      return;
    }
  }
  if (props.kind === 'material' && (!file.value || file.value.size > educationFileLimit)) {
    localError.value = t('education.fileHint');
    return;
  }
  await mutation.run(
    async () => {
      switch (props.kind) {
        case 'group':
          return educationApi.createGroup(org, name.value);
        case 'student':
          return studentMode.value === 'new'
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
      if (props.kind === 'group') await router.push(`/groups/${result.id}`);
      else if (props.kind === 'student')
        await router.push(groupId.value ? `/groups/${groupId.value}` : `/students/${result.id}`);
      else if (props.kind === 'lesson') await router.push(`/lessons/${result.id}`);
      else if (props.kind === 'material' && typeof route.query.lesson === 'string')
        await router.push(`/lessons/${route.query.lesson}/materials`);
      else await router.push(listPath.value);
      await workspace.refreshHeader();
    },
  );
}
</script>
<template>
  <section>
    <header class="edu-page-title edu-page-title--back">
      <RouterLink
        :to="listPath"
        class="edu-link"
      >
        {{ t('education.back') }}
      </RouterLink>
    </header>
    <AppFormShell
      :title="title"
      :subtitle="t('education.createHint')"
      :error="formError"
    >
      <EducationState
        :loading="loading"
        :error="error"
        @retry="refresh"
      />
      <template v-if="data && !loading && !error">
        <AppEmptyState
          v-if="data.groups && !data.groups.items.length"
          :title="t('education.noGroups')"
        >
          <AppButton
            to="/groups/new"
            variant="soft"
          >
            {{ t('education.createGroup') }}
          </AppButton>
        </AppEmptyState>
        <AppCard
          v-else
          class="edu-form"
          @submit.prevent="submit"
          as="form"
        >
          <AppInput
            v-if="kind !== 'student' && kind !== 'material'"
            id="education-create-title"
            v-model="name"
            :label="t('education.name')"
            :maxlength="160"
            required
            :disabled="busy || uncertain"
          />
          <template v-if="kind === 'student'">
            <div
              class="edu-segmented"
              role="group"
              :aria-label="t('education.addStudent')"
            >
              <AppButton
                type="button"
                :variant="studentMode === 'new' ? 'primary' : 'ghost'"
                :aria-pressed="studentMode === 'new'"
                size="s"
                @click="studentMode = 'new'"
              >
                {{ t('education.newStudent') }}
              </AppButton>
              <AppButton
                type="button"
                :variant="studentMode === 'existing' ? 'primary' : 'ghost'"
                :aria-pressed="studentMode === 'existing'"
                size="s"
                @click="studentMode = 'existing'"
              >
                {{ t('education.existingStudent') }}
              </AppButton>
            </div>
            <template v-if="studentMode === 'new'">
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
            </template>
          </template>
          <div v-if="data.groups">
            <AppDropdown
              id="education-create-group"
              v-model="groupId"
              :label="t('education.group')"
              show-label
              :placeholder="t('education.chooseGroup')"
              :options="groupOptions.map((item) => ({ value: item.id, label: item.name }))"
              :disabled="busy || uncertain"
            />
            <button
              v-if="data.groups.nextOffset !== null"
              type="button"
              class="edu-link"
              :disabled="moreBusy"
              @click="more('groups')"
            >
              {{ t('education.loadMore') }}
            </button>
          </div>
          <div v-if="data.candidates && studentMode === 'existing'">
            <EducationState
              v-if="!data.candidates.items.length"
              :empty="t('education.noCandidates')"
            />
            <AppDropdown
              id="education-create-person"
              v-model="personId"
              :label="t('education.choosePerson')"
              show-label
              :options="data.candidates.items.map((item) => ({ value: item.id, label: item.name }))"
              :disabled="busy || uncertain"
            />
            <button
              v-if="data.candidates.nextOffset !== null"
              type="button"
              class="edu-link"
              :disabled="moreBusy"
              @click="more('candidates')"
            >
              {{ t('education.loadMore') }}
            </button>
          </div>
          <AppDropdown
            v-if="kind === 'lesson' && groupId"
            id="education-curriculum-lesson"
            v-model="curriculumLessonId"
            :label="t('education.curriculumLesson')"
            show-label
            :options="curriculumOptions"
            :disabled="busy || uncertain || curriculum.loading.value"
          />
          <EducationState
            v-if="kind === 'lesson' && curriculum.error.value"
            :error="curriculum.error.value"
            @retry="curriculum.refresh"
          />
          <template v-if="kind === 'lesson' || kind === 'event'">
            <p class="edu-subtle">
              {{ t('education.timezone') }}: {{ workspace.header!.timezone }}
            </p>
            <AppInput
              id="education-starts-at"
              v-model="startsAt"
              type="datetime-local"
              :label="t('education.startsAt')"
              required
              :disabled="busy || uncertain"
            />
            <AppInput
              id="education-ends-at"
              v-model="endsAt"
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
            class="edu-error"
          >
            {{ issue(moreError) }}
          </p>
          <div class="edu-form-actions">
            <AppButton
              type="submit"
              :loading="busy"
              :disabled="uncertain"
              variant="primary"
            >
              {{ t('education.save') }}
            </AppButton>
            <AppButton
              v-if="uncertain"
              :to="listPath"
              variant="soft"
            >
              {{ t('education.checkList') }}
            </AppButton>
          </div>
        </AppCard>
      </template>
    </AppFormShell>
  </section>
</template>
