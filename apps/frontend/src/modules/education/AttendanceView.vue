<script setup lang="ts">
import { useTemplateRef } from 'vue';
import { useHorizontalOverflow } from '@/shared/composables/useHorizontalOverflow';
import GroupNavigation from './GroupNavigation.vue';

const tableOverflows = useHorizontalOverflow(useTemplateRef<HTMLElement>('tableRegion'));
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import {
  addCalendarDays,
  calendarWeek,
  formatCalendarDate,
  isoToZonedDateTime,
} from '@/shared/formatting/calendar';
import { educationApi, type Participant } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationResource, useEducationMutation } from './resources';
import { useEducationI18n } from './i18n';
import { lessonStarted } from './status';
import EducationState from './EducationState.vue';
import EducationActionError from './EducationActionError.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
const route = useRoute();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const attendanceOptions = computed(() => [
  { value: 'pending', label: t('education.pending') },
  { value: 'present', label: t('education.present') },
  { value: 'absent', label: t('education.absentStatus') },
]);
const id = computed(() => String(route.params.id));
const selected = ref(workspace.header!.date);
const week = computed(() => calendarWeek(selected.value));
const weekRange = computed(
  () =>
    `${formatCalendarDate(week.value[0]!, locale.value, { dateStyle: 'medium' })} – ${formatCalendarDate(week.value[6]!, locale.value, { dateStyle: 'medium' })}`,
);
function moveWeek(days: number): void {
  selected.value = addCalendarDays(selected.value, days);
}
function resetWeek(): void {
  selected.value = workspace.header!.date;
}
const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => {
    const [group, schedule] = await Promise.all([
      educationApi.group(org, id.value, signal),
      educationApi.schedule(org, week.value[0]!, week.value[6]!, signal),
    ]);
    const lessons = await Promise.all(
      schedule.lessons
        .filter((lesson) => lesson.groupId === id.value)
        .map(async (lesson) => ({
          lesson,
          participants: (await educationApi.participants(org, lesson.id, signal)).items,
        })),
    );
    return {
      group,
      lessons: lessons.sort((a, b) => a.lesson.startsAt.localeCompare(b.lesson.startsAt)),
    };
  },
  [id, week],
);
const roster = computed(() =>
  [
    ...new Map(
      (data.value?.lessons ?? []).flatMap((column) =>
        column.participants.map((p) => [p.id, { id: p.id, name: p.name }] as const),
      ),
    ).values(),
  ].sort((a, b) => a.name.localeCompare(b.name)),
);
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
function date(instant: string): string {
  return formatCalendarDate(
    isoToZonedDateTime(instant, workspace.header!.timezone).slice(0, 10),
    locale.value,
    { day: 'numeric', month: 'short' },
  );
}
function status(lessonId: string, studentId: string): Participant['status'] | undefined {
  return data.value?.lessons
    .find((c) => c.lesson.id === lessonId)
    ?.participants.find((p) => p.id === studentId)?.status;
}
async function save(lessonId: string, studentId: string, value: string): Promise<void> {
  if (busy.value || uncertain.value || !data.value) return;
  const previous = status(lessonId, studentId);
  if (!previous) return;
  const snapshot = data.value;
  const patch = (next: Participant['status']) => {
    if (data.value)
      data.value = {
        ...data.value,
        lessons: data.value.lessons.map((c) =>
          c.lesson.id === lessonId
            ? {
                ...c,
                participants: c.participants.map((p) =>
                  p.id === studentId ? { ...p, status: next } : p,
                ),
              }
            : c,
        ),
      };
  };
  patch(value as Participant['status']);
  await mutation.run(
    () => educationApi.attendance(workspace.organizationId, lessonId, studentId, value),
    () => refresh(),
  );
  if (actionError.value && data.value?.group.id === snapshot.group.id) patch(previous);
}
async function reconcile(): Promise<void> {
  await refresh();
  if (!error.value) {
    uncertain.value = false;
    actionError.value = null;
  }
}
</script>
<template>
  <AppPage width="full">
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="`${data?.group.name ?? t('education.attendance')} · ${t('education.attendance')}`"
        :back-to="`/groups/${id}`"
      >
        <template #actions>
          <AppButton
            :to="`/groups/${id}/journal`"
            variant="soft"
          >
            {{ t('education.openJournal') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <template #navigation>
      <GroupNavigation
        :group-id="id"
        active="attendance"
      />
    </template>
    <AppToolbar>
      <template #filters>
        <div class="edu-week-nav">
          <AppIconButton
            :label="t('education.previousWeek')"
            variant="secondary"
            @click="moveWeek(-7)"
          >
            <AppIcon
              name="chevron-left"
              :size="18"
            />
          </AppIconButton>
          <AppInput
            id="attendance-week"
            v-model="selected"
            type="date"
            :label="t('education.week')"
          />
          <AppIconButton
            :label="t('education.nextWeek')"
            variant="secondary"
            @click="moveWeek(7)"
          >
            <AppIcon
              name="chevron-right"
              :size="18"
            />
          </AppIconButton>
        </div>
        <AppButton
          type="button"
          variant="soft"
          @click="resetWeek"
        >
          {{ t('education.currentWeek') }}
        </AppButton>
      </template>
      <template #summary>
        <p class="edu-filter-summary">{{ weekRange }}</p>
      </template>
    </AppToolbar>
    <EducationState
      :loading="loading && !data"
      :error="error"
      variant="table"
      @retry="refresh"
    />
    <EducationActionError
      :error="actionError"
      :uncertain="uncertain"
      @retry="reconcile"
    />
    <EducationState
      v-if="data && !data.lessons.length"
      :empty="t('education.noJournalPeriod')"
    />
    <EducationState
      v-else-if="data && data.lessons.length && !roster.length"
      :empty="t('education.noGroupStudents')"
    />
    <template v-if="data?.lessons.length && roster.length">
      <div
        ref="tableRegion"
        class="edu-attendance-scroll edu-table-wrap"
        role="region"
        :tabindex="tableOverflows ? 0 : undefined"
        :aria-label="t('education.attendance')"
      >
        <table class="edu-table edu-attendance-table">
          <caption class="edu-sr-only">{{ t('education.attendance') }} · {{ weekRange }}</caption>
          <thead>
            <tr>
              <th
                scope="col"
                class="edu-table__sticky"
              >
                {{ t('education.students') }}
              </th>
              <th
                v-for="column in data.lessons"
                :key="column.lesson.id"
                scope="col"
              >
                <RouterLink
                  :to="`/lessons/${column.lesson.id}/participants`"
                  class="edu-link"
                >
                  {{ date(column.lesson.startsAt) }}
                </RouterLink>
                <p>{{ column.lesson.title }}</p>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="student in roster"
              :key="student.id"
            >
              <th
                scope="row"
                class="edu-table__sticky"
              >
                <RouterLink
                  :to="`/students/${student.id}`"
                  class="edu-link"
                >
                  {{ student.name }}
                </RouterLink>
              </th>
              <td
                v-for="column in data.lessons"
                :key="column.lesson.id"
              >
                <AppDropdown
                  v-if="status(column.lesson.id, student.id)"
                  :id="`attendance-${column.lesson.id}-${student.id}`"
                  :label="`${student.name} · ${date(column.lesson.startsAt)} · ${column.lesson.title}`"
                  :model-value="status(column.lesson.id, student.id) ?? 'pending'"
                  :options="attendanceOptions"
                  :disabled="
                    busy ||
                    uncertain ||
                    column.lesson.status === 'cancelled' ||
                    !lessonStarted(column.lesson, workspace.header!.now)
                  "
                  size="s"
                  @update:model-value="save(column.lesson.id, student.id, String($event))"
                />
                <template v-else>
                  <span aria-hidden="true">—</span>
                  <span class="visually-hidden">{{ t('education.noParticipation') }}</span>
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p
        v-if="tableOverflows"
        class="edu-table-scroll-hint"
      >
        {{ t('education.tableScrollHint') }}
      </p>
    </template>
  </AppPage>
</template>
<style scoped>
.edu-attendance-table :is(th, td) {
  min-width: 180px;
}

.edu-attendance-table tbody th {
  min-width: 220px;
  max-width: 280px;
}

.edu-attendance-table thead th {
  vertical-align: top;
}
</style>
