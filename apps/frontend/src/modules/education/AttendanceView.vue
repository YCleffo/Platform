<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { personLabel } from '@/shared/formatting/person';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { computed, ref, watch } from 'vue';
import { useTableLayout } from '@/shared/ui/data/useTableLayout';
import { lessonColumnLabels } from './lessonColumnLabels';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppTableToolbar from '@/shared/ui/data/AppTableToolbar.vue';
import { useRoute, useRouter } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppSearchEmptyAction from '@/shared/ui/feedback/AppSearchEmptyAction.vue';
import { matchesTableSearch, tableSearchTerms } from '@/shared/ui/data/tableSearch';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import {
  addCalendarDays,
  calendarWeek,
  formatCalendarDate,
  formatZonedTime,
  isoToZonedDateTime,
} from '@/shared/formatting/calendar';
import type { Lesson, Participant } from './educationTypes';
import { educationApi } from './api';
import { validDate } from '@/shared/formatting/temporal';
import { useEducationWorkspace } from './workspace';
import { useEducationFeedback, useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import { attendanceStatuses, attendanceStatusKey, useAttendanceMarking } from './attendance';
import EducationAttendanceCell from './EducationAttendanceCell.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
const { stateError } = useEducationFeedback();

const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const { measure, compact } = useTableLayout();
const id = computed(() => String(route.params.id));
function routeDate(): string {
  return typeof route.query.date === 'string' && validDate(route.query.date)
    ? route.query.date
    : workspace.header!.date;
}
const selected = ref(routeDate());
const selectedLesson = ref('');
const studentSearch = ref('');
const terms = computed(() => tableSearchTerms(studentSearch.value, locale.value));
watch(
  () => route.query.date,
  () => {
    selected.value = routeDate();
  },
);
watch(selected, (value) => {
  if (validDate(value) && value !== routeDate()) {
    void router.replace({ query: { ...route.query, date: value } });
  }
});
const week = computed(() =>
  calendarWeek(validDate(selected.value) ? selected.value : workspace.header!.date),
);
const offset = ref(0);
const scopeKey = computed(() => `${id.value}:${week.value[0]}:${offset.value}`);
watch(
  [id, () => week.value[0]],
  () => {
    offset.value = 0;
  },
  { flush: 'sync' },
);
watch(
  [id, () => workspace.revision],
  () => {
    selectedLesson.value = '';
    studentSearch.value = '';
  },
  { flush: 'sync' },
);
const weekRange = computed(
  () =>
    `${formatCalendarDate(week.value[0]!, locale.value, { dateStyle: 'medium' })} – ${formatCalendarDate(week.value[6]!, locale.value, { dateStyle: 'medium' })}`,
);
function moveWeek(days: number): void {
  selected.value = addCalendarDays(week.value[0]!, days);
}
function resetWeek(): void {
  selected.value = workspace.header!.date;
}
const {
  data: response,
  loading,
  error,
  refresh,
} = useEducationResource(
  async (org, signal) => {
    const currentId = id.value;
    const key = scopeKey.value;
    const page = await educationApi.groupAttendance(
      org,
      currentId,
      week.value[0]!,
      week.value[6]!,
      offset.value,
      signal,
    );
    return { key, page };
  },
  [scopeKey],
);
const data = computed(() => (response.value?.key === scopeKey.value ? response.value : null));
const lessonLabels = computed(() =>
  lessonColumnLabels(
    data.value?.page.items.map(({ lesson }) => lesson) ?? [],
    locale.value,
    workspace.header!.timezone,
  ),
);
const roster = computed(() =>
  [
    ...new Map(
      (data.value?.page.items ?? []).flatMap((column) =>
        column.people.map((p) => [p.id, { id: p.id, name: p.name }] as const),
      ),
    ).values(),
  ].sort((a, b) => a.name.localeCompare(b.name, locale.value) || a.id.localeCompare(b.id)),
);
const people = computed(
  () =>
    new Map(
      data.value?.page.items.map(
        (column) =>
          [column.lesson.id, new Map(column.people.map((person) => [person.id, person]))] as const,
      ) ?? [],
    ),
);
const lessonOptions = computed(() =>
  (data.value?.page.items ?? []).map(({ lesson }) => ({
    value: lesson.id,
    label: `${date(lesson.startsAt)} · ${lessonTime(lesson.startsAt)} · ${lesson.title}`,
  })),
);
function lessonDay(lesson: Lesson): string {
  return isoToZonedDateTime(lesson.startsAt, workspace.header!.timezone).slice(0, 10);
}
const selectedColumn = computed(() => {
  const entries = data.value?.page.items ?? [];
  return (
    entries.find(
      (entry) =>
        entry.lesson.id === selectedLesson.value && lessonDay(entry.lesson) === selected.value,
    ) ?? entries.find((entry) => lessonDay(entry.lesson) === selected.value)
  );
});
function selectLesson(value: string | string[]): void {
  const column = data.value?.page.items.find((entry) => entry.lesson.id === value);
  if (!column) return;
  selectedLesson.value = column.lesson.id;
  selected.value = lessonDay(column.lesson);
}
const compactRoster = computed(() =>
  [...(selectedColumn.value?.people ?? [])].sort(
    (a, b) => a.name.localeCompare(b.name, locale.value) || a.id.localeCompare(b.id),
  ),
);
const matchesStudent = (person: { name: string }) =>
  matchesTableSearch(terms.value, [person.name], locale.value);
const matchingRoster = computed(() => roster.value.filter(matchesStudent));
const matchingCompactRoster = computed(() => compactRoster.value.filter(matchesStudent));
const compactColumns = computed<AppDataTableColumn<Participant>[]>(() => [
  {
    key: 'name',
    label: t('education.students'),
    mobile: 'primary',
    value: (row) => personLabel(row.name),
  },
  { key: 'status', label: t('education.attendance'), showMobileLabel: false },
]);
function update(lessonId: string, studentId: string, participant: Participant | undefined): void {
  const current = data.value;
  if (!current) return;
  response.value = {
    ...current,
    page: {
      ...current.page,
      items: current.page.items.map((column) =>
        column.lesson.id === lessonId
          ? {
              ...column,
              people: column.people.flatMap((person) =>
                person.id !== studentId ? [person] : participant ? [participant] : [],
              ),
            }
          : column,
      ),
    },
  };
}
const marking = useAttendanceMarking(
  () => scopeKey.value,
  () => data.value?.page.items.map((entry) => entry.lesson) ?? [],
  update,
);
function date(instant: string): string {
  return formatCalendarDate(
    isoToZonedDateTime(instant, workspace.header!.timezone).slice(0, 10),
    locale.value,
    { day: 'numeric', month: 'short' },
  );
}
function lessonTime(instant: string): string {
  return formatZonedTime(instant, locale.value, workspace.header!.timezone);
}
function mark(lessonId: string, studentId: string, value?: string): void {
  const lesson = data.value?.page.items.find((entry) => entry.lesson.id === lessonId)?.lesson;
  const person = people.value.get(lessonId)?.get(studentId);
  if (lesson && person) {
    if (value === undefined) void marking.reconcile(lesson, person);
    else void marking.save(lesson, person, value);
  }
}
function attendanceRowMenu(person: Participant): readonly ContextMenuItem[] {
  const lesson = selectedColumn.value?.lesson;
  if (!lesson || !person.status || marking.reason(lesson)) return [];
  const state = marking.cell(lesson.id, person.id);
  return attendanceStatuses.map((status) => ({
    id: status,
    label: t(attendanceStatusKey(status)),
    icon: { pending: 'clock', present: 'check-circle', absent: 'close' }[status],
    checkType: 'radio',
    checked: (state?.pending ?? person.status) === status,
    disabled: state?.busy || state?.uncertain,
  }));
}
function markFromRow(item: MenuItem, person: Participant): void {
  const lesson = selectedColumn.value?.lesson;
  if (lesson && attendanceStatuses.some((status) => status === item.id)) {
    mark(lesson.id, person.id, item.id);
  }
}
</script>
<template>
  <AppPageSection
    :ref="measure"
    padding="compact"
  >
    <AppToolbar :label="t('education.attendance')">
      <template #filters>
        <div class="edu-week-nav">
          <AppInput
            id="attendance-week"
            v-model="selected"
            type="date"
            :label="compact ? t('education.date') : t('education.week')"
          />
          <div class="edu-week-nav__actions">
            <AppButton
              icon="chevron-left"
              :label="t('education.previousWeek')"
              variant="secondary"
              @click="moveWeek(-7)"
            />
            <AppButton
              variant="secondary"
              @click="resetWeek"
            >
              {{ t('education.today') }}
            </AppButton>
            <AppButton
              icon="chevron-right"
              :label="t('education.nextWeek')"
              variant="secondary"
              @click="moveWeek(7)"
            />
          </div>
        </div>
        <AppDropdown
          v-if="compact && lessonOptions.length"
          id="attendance-lesson"
          :model-value="selectedColumn?.lesson.id ?? ''"
          :label="t('education.attendanceLesson')"
          :options="lessonOptions"
          show-label
          @update:model-value="selectLesson"
        />
        <AppSearchField
          v-if="studentSearch || (compact ? compactRoster.length : roster.length)"
          header-search="local"
          id="attendance-student-search"
          v-model="studentSearch"
          :label="t('education.students')"
          :placeholder="$t('nav.search')"
        />
      </template>
    </AppToolbar>
    <AppContentState
      :loading="loading && !data"
      v-bind="stateError(error)"
      :loading-variant="compact ? 'list' : 'table'"
      retry
      @retry="refresh"
    />
    <AppTableToolbar
      :compact="compact"
      v-if="data"
      :pagination="{
        offset,
        limit: data.page.limit,
        total: null,
        nextOffset: data.page.nextOffset,
        label: t('education.attendance'),
        loading,
      }"
      @update:offset="offset = $event"
    />
    <AppContentState
      v-if="data && !data.page.items.length"
      :empty="t('education.noAttendanceLessons')"
    />
    <AppContentState
      v-else-if="data && !compact && data.page.items.length && !roster.length"
      :empty="t('education.noGroupStudents')"
    />
    <template v-if="compact && data?.page.items.length">
      <AppDataTable
        v-if="selectedColumn"
        :columns="compactColumns"
        :rows="matchingCompactRoster"
        row-key="id"
        :label="t('education.attendance')"
        :empty="t('education.noParticipants')"
        :search-active="terms.length > 0"
        :search-empty="$t('menus.noResults')"
        :row-menu="attendanceRowMenu"
        @row-command="markFromRow"
        @clear-search="studentSearch = ''"
        mobile-layout="list"
      >
        <template #cell-name="{ row }">
          <RouterLink
            :to="`/students/${row.id}`"
            class="app-compact-link"
          >
            {{ personLabel(row.name) }}
          </RouterLink>
        </template>
        <template #cell-status="{ row }">
          <EducationAttendanceCell
            :id="`attendance-${selectedColumn.lesson.id}-${row.id}`"
            :label="`${personLabel(row.name)} · ${t('education.attendance')}`"
            :status="row.status"
            :reason="marking.reason(selectedColumn.lesson)"
            :state="marking.cell(selectedColumn.lesson.id, row.id)"
            @change="mark(selectedColumn.lesson.id, row.id, $event)"
            @reconcile="mark(selectedColumn.lesson.id, row.id)"
          />
        </template>
      </AppDataTable>
      <AppContentState
        v-else
        :empty="t('education.noLessons')"
      />
    </template>
    <AppEmptyState
      v-else-if="!compact && data?.page.items.length && roster.length && !matchingRoster.length"
      :title="$t('menus.noResults')"
    >
      <AppSearchEmptyAction @clear="studentSearch = ''" />
    </AppEmptyState>
    <AppDataTable
      v-else-if="!compact && data?.page.items.length && matchingRoster.length"
      table-class="edu-attendance-matrix"
      :label="t('education.attendance')"
      sticky-first-column
    >
      <template #structure>
        <caption class="visually-hidden">{{ t('education.attendance') }} · {{ weekRange }}</caption>
        <thead>
          <tr>
            <th
              scope="col"
              class="edu-attendance-matrix__person"
            >
              {{ t('education.student') }}
            </th>
            <th
              v-for="column in data.page.items"
              :key="column.lesson.id"
              scope="col"
            >
              <RouterLink
                :to="`/lessons/${column.lesson.id}/participants`"
                class="app-compact-link"
                v-tooltip="true"
                :aria-label="
                  [
                    formatCalendarDate(lessonDay(column.lesson), locale, { dateStyle: 'long' }),
                    lessonTime(column.lesson.startsAt),
                    column.lesson.title,
                  ].join(' · ')
                "
              >
                {{ lessonLabels.get(column.lesson.id) }}
              </RouterLink>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="student in matchingRoster"
            :key="student.id"
          >
            <th
              scope="row"
              class="edu-attendance-matrix__person"
            >
              <RouterLink
                :to="`/students/${student.id}`"
                class="app-compact-link"
              >
                {{ personLabel(student.name) }}
              </RouterLink>
            </th>
            <td
              v-for="column in data.page.items"
              :key="column.lesson.id"
            >
              <EducationAttendanceCell
                :id="`attendance-${column.lesson.id}-${student.id}`"
                :label="`${personLabel(student.name)} · ${date(column.lesson.startsAt)} · ${lessonTime(column.lesson.startsAt)} · ${column.lesson.title}`"
                :status="people.get(column.lesson.id)?.get(student.id)?.status"
                :reason="marking.reason(column.lesson)"
                :state="marking.cell(column.lesson.id, student.id)"
                @change="mark(column.lesson.id, student.id, $event)"
                @reconcile="mark(column.lesson.id, student.id)"
              />
            </td>
          </tr>
        </tbody>
      </template>
    </AppDataTable>
  </AppPageSection>
</template>
<style scoped>
.edu-attendance-matrix :is(th, td):not(.edu-attendance-matrix__person) {
  min-inline-size: 11.25rem;
  max-inline-size: 18rem;
}

.edu-attendance-matrix__person {
  vertical-align: top;
  white-space: normal;
  overflow-wrap: break-word;
}

.edu-attendance-matrix__person {
  min-inline-size: 11.25rem;
  max-inline-size: 16rem;
}

.edu-week-nav {
  display: grid;
  flex: 1 1 26rem;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: end;
  gap: var(--space-8);
  min-width: 0;
}

.edu-week-nav__actions {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8);
}

@container (max-width: 40rem) {
  .edu-week-nav {
    grid-template-columns: minmax(0, 1fr);
    flex-basis: 100%;
  }
}
</style>
