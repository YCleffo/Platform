<script setup lang="ts">
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppTableToolbar from '@/shared/ui/data/AppTableToolbar.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import { formatCalendarDate, formatZonedTime, zonedDay } from '@/shared/formatting/calendar';
import { downloadBlob } from '@/shared/browser/download';
import { educationApi, type JournalEntry, type JournalStudentResult } from './api';
import { useEducationWorkspace } from './workspace';
import { formatPercent } from '@/shared/formatting/number';
import { useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import { resultStatusKey, resultStatusTone, summarizeJournal } from './journal';
import EducationState from './EducationState.vue';
import HomeworkSummary from './homework/HomeworkSummary.vue';
const props = defineProps<{ groupName: string }>();
const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const compact = useMediaQuery('(max-width: 767px)');
const id = computed(() => String(route.params.id ?? ''));
const queryString = (key: string): string =>
  typeof route.query[key] === 'string' ? (route.query[key] as string) : '';
const queryView = (): 'table' | 'cards' => (queryString('view') === 'table' ? 'table' : 'cards');
const offset = ref(Math.max(0, Number(queryString('offset')) || 0));
const from = ref(queryString('from'));
const to = ref(queryString('to'));
const studentId = ref(queryString('studentId'));
const programId = ref(queryString('programId'));
const resultStatus = ref(queryString('resultStatus'));
const viewMode = ref(queryView());
const showMatrix = computed(() => !compact.value && viewMode.value === 'table');
const periodInvalid = computed(() => !!from.value && !!to.value && from.value > to.value);
const filters = computed(() => ({
  offset: offset.value,
  ...(from.value && to.value && !periodInvalid.value ? { from: from.value, to: to.value } : {}),
  ...(studentId.value ? { studentId: studentId.value } : {}),
  ...(programId.value ? { programId: programId.value } : {}),
  ...(resultStatus.value ? { resultStatus: resultStatus.value } : {}),
}));
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.journal(org, id.value, filters.value, signal),
  [id, filters],
);
const choices = useEducationResource(
  async (org, signal) => {
    const [roster, programs] = await Promise.all([
      educationApi.groupStudents(org, id.value, 0, signal),
      educationApi.groupPrograms(org, id.value, signal),
    ]);
    return { roster, programs: programs.items };
  },
  [id],
);
watch(
  () => [from.value, to.value, studentId.value, programId.value, resultStatus.value],
  () => {
    const nextFrom = from.value || '';
    const nextTo = to.value || '';
    const nextStudent = studentId.value || '';
    if (
      nextFrom === queryString('from') &&
      nextTo === queryString('to') &&
      nextStudent === queryString('studentId') &&
      programId.value === queryString('programId') &&
      resultStatus.value === queryString('resultStatus')
    )
      return;
    offset.value = 0;
    void router.replace({
      query: {
        ...route.query,
        ...(nextFrom ? { from: nextFrom } : { from: undefined }),
        ...(nextTo ? { to: nextTo } : { to: undefined }),
        ...(nextStudent ? { studentId: nextStudent } : { studentId: undefined }),
        programId: programId.value || undefined,
        resultStatus: resultStatus.value || undefined,
        offset: undefined,
      },
    });
  },
);
watch(
  () => [
    route.query.from,
    route.query.to,
    route.query.studentId,
    route.query.programId,
    route.query.resultStatus,
    route.query.view,
    route.query.offset,
  ],
  () => {
    const nextFrom = queryString('from');
    const nextTo = queryString('to');
    const nextStudent = queryString('studentId');
    if (from.value !== nextFrom) from.value = nextFrom;
    if (to.value !== nextTo) to.value = nextTo;
    if (studentId.value !== nextStudent) studentId.value = nextStudent;
    programId.value = queryString('programId');
    resultStatus.value = queryString('resultStatus');
    viewMode.value = queryView();
    offset.value = Math.max(0, Number(queryString('offset')) || 0);
  },
);
function time(value: string): string {
  return formatZonedTime(value, locale.value, workspace.header!.timezone);
}
function date(value: string): string {
  return formatCalendarDate(zonedDay(value, workspace.header!.timezone), locale.value, {
    dateStyle: 'long',
  });
}
function statusLabel(status: string): string {
  return t(`education.${resultStatusKey(status)}`);
}

const sortedLessons = computed(() => {
  if (!data.value) return [];
  return [...data.value.items].reverse();
});

const resultColumns = computed<AppDataTableColumn<JournalStudentResult>[]>(() => [
  { key: 'name', label: t('education.students'), mobile: 'primary' },
  { key: 'status', label: t('education.results') },
  { key: 'attendance', label: t('education.attendance') },
]);
const resultOpen = ref(false);
const selectedResult = ref<{ lesson: JournalEntry; result: JournalStudentResult } | null>(null);
function openResult(lesson: JournalEntry, studentId: string): void {
  const result = studentLessonResult(lesson.results, studentId);
  if (!result) return;
  selectedResult.value = { lesson, result };
  resultOpen.value = true;
}
const selectedResultInfo = computed(() => {
  const selected = selectedResult.value;
  if (!selected) return [];
  const published = selected.lesson.status === 'completed' && selected.result.status !== 'pending';
  return [
    { label: t('education.results'), value: statusLabel(selected.result.status) },
    { label: t('education.attendance'), value: attendanceLabel(selected.result.attendance) },
    {
      label: t('education.journalPublication'),
      value: t(published ? 'education.journalPublished' : 'education.journalUnpublished'),
    },
  ];
});
watch(
  [id, () => workspace.revision],
  () => {
    resultOpen.value = false;
    selectedResult.value = null;
  },
  { flush: 'sync' },
);

function studentLessonResult(results: JournalStudentResult[], sId: string) {
  return results.find((r) => r.studentId === sId);
}

const resultRows = computed(() => sortedLessons.value.flatMap((entry) => entry.results));
const historicalRoster = computed(() =>
  [
    ...new Map(
      resultRows.value.map(
        (entry) => [entry.studentId, { id: entry.studentId, name: entry.name }] as const,
      ),
    ).values(),
  ].sort((a, b) => a.name.localeCompare(b.name, locale.value)),
);
const studentChoices = computed(() => {
  const visible = new Map(
    (choices.data.value?.roster.items ?? []).map((student) => [
      student.id,
      student.name ?? student.id,
    ]),
  );
  for (const student of historicalRoster.value) visible.set(student.id, student.name);
  return [...visible].map(([value, label]) => ({ value, label }));
});
const programChoices = computed(() =>
  [
    ...new Map(
      (choices.data.value?.programs ?? []).map(
        (program) => [program.programId, program.name] as const,
      ),
    ).entries(),
  ].map(([value, label]) => ({ value, label })),
);
const statsByStudent = computed(() => {
  const byStudent = new Map<string, JournalStudentResult[]>();
  for (const row of resultRows.value) {
    const rows = byStudent.get(row.studentId);
    if (rows) rows.push(row);
    else byStudent.set(row.studentId, [row]);
  }
  return new Map([...byStudent].map(([id, rows]) => [id, summarizeJournal(rows)]));
});
function studentStats(id: string) {
  return statsByStudent.value.get(id) ?? summarizeJournal([]);
}
function percent(value: number | null): string {
  return formatPercent(value, locale.value);
}
function attendanceLabel(status: JournalStudentResult['attendance']): string {
  return status === undefined
    ? '—'
    : t(status === 'absent' ? 'education.absentStatus' : `education.${status}`);
}

const quarterPresets = computed(() => {
  const [year, month] = workspace.header!.date.split('-').map(Number);
  const baseYear = month! >= 8 ? year! : year! - 1;
  const nextYear = baseYear + 1;
  return {
    all: ['', ''],
    q1: [`${baseYear}-09-01`, `${baseYear}-10-31`],
    q2: [`${baseYear}-11-01`, `${baseYear}-12-31`],
    q3: [`${nextYear}-01-10`, `${nextYear}-03-25`],
    q4: [`${nextYear}-04-01`, `${nextYear}-05-31`],
    sem1: [`${baseYear}-09-01`, `${baseYear}-12-31`],
    sem2: [`${nextYear}-01-10`, `${nextYear}-05-31`],
  } as const;
});
const activeQuarter = computed(
  () =>
    Object.entries(quarterPresets.value).find(
      ([, [start, end]]) => start === from.value && end === to.value,
    )?.[0] ?? 'custom',
);
const studentFilterMode = computed(() => {
  const value = queryString('studentFocus');
  return value === 'needs_support' || value === 'low_attendance' ? value : 'all';
});

const quarterTabs = computed<AppTabItem[]>(() => [
  { value: 'all', label: t('education.filterAll') },
  { value: 'q1', label: t('education.quarter1') },
  { value: 'q2', label: t('education.quarter2') },
  { value: 'q3', label: t('education.quarter3') },
  { value: 'q4', label: t('education.quarter4') },
  { value: 'sem1', label: t('education.semester1') },
  { value: 'sem2', label: t('education.semester2') },
  ...(activeQuarter.value === 'custom' ? [{ value: 'custom', label: t('education.period') }] : []),
]);
const viewTabs = computed<AppTabItem[]>(() => [
  { value: 'table', label: t('education.journalTable') },
  { value: 'cards', label: t('education.journalCards') },
]);
const studentFilterTabs = computed<AppTabItem[]>(() => [
  { value: 'all', label: t('education.filterAll') },
  { value: 'needs_support', label: t('education.filterNeedsSupport') },
  { value: 'low_attendance', label: t('education.filterLowAttendance') },
]);
function onQuarter(value: string): void {
  const presets = quarterPresets.value;
  if (!Object.hasOwn(presets, value)) return;
  [from.value, to.value] = presets[value as keyof typeof presets];
}
function onViewMode(value: string): void {
  viewMode.value = value === 'table' ? 'table' : 'cards';
}
function onStudentFilter(value: string): void {
  if (!['all', 'needs_support', 'low_attendance'].includes(value)) return;
  void router.replace({
    query: { ...route.query, studentFocus: value === 'all' ? undefined : value },
  });
}

watch(viewMode, (value) => {
  if (queryView() === value) return;
  void router.replace({
    query: {
      ...route.query,
      ...(value === 'table' ? { view: 'table' } : { view: undefined }),
    },
  });
});

function resetFilters(): void {
  void router.replace({
    query: {
      ...route.query,
      from: undefined,
      to: undefined,
      studentId: undefined,
      studentFocus: undefined,
      programId: undefined,
      resultStatus: undefined,
      offset: undefined,
    },
  });
}

const filteredRoster = computed(() => {
  if (studentFilterMode.value === 'all') return historicalRoster.value;
  return historicalRoster.value.filter((student) => {
    const stats = studentStats(student.id);
    if (studentFilterMode.value === 'needs_support') {
      return stats.needsSupport > 0;
    }
    if (studentFilterMode.value === 'low_attendance') {
      return stats.percent !== null && stats.percent < 80;
    }
    return true;
  });
});

const lessonSummary = computed(
  () => new Map(sortedLessons.value.map((lesson) => [lesson.id, summarizeJournal(lesson.results)])),
);
const visibleStats = computed(() => summarizeJournal(resultRows.value));
function goToPage(next: number): void {
  void router.replace({ query: { ...route.query, offset: next ? String(next) : undefined } });
}

function exportGradebookCsv(): void {
  if (!data.value) return;
  const headers = [
    t('education.students'),
    ...sortedLessons.value.map((l) => `${date(l.startsAt)} (${l.report?.topic || l.title})`),
    t('education.mastered'),
    t('education.attendanceRate'),
    t('education.absences'),
  ];
  const rows = historicalRoster.value.map((student) => {
    const stats = studentStats(student.id);
    const lessonCols = sortedLessons.value.map((lesson) => {
      const res = studentLessonResult(lesson.results, student.id);
      if (!res) return '—';
      return `${statusLabel(res.status)} · ${attendanceLabel(res.attendance)}`;
    });
    return [
      student.name ?? student.id,
      ...lessonCols,
      String(stats.mastered),
      percent(stats.percent),
      String(stats.absences),
    ];
  });

  const csvContent =
    '\uFEFF' +
    [headers, ...rows]
      .map((r) => r.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(';'))
      .join('\r\n');
  const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
  downloadBlob(blob, `${props.groupName || 'group'}-gradebook.csv`);
}
</script>
<template>
  <AppToolbar :label="t('education.journal')">
    <template #filters>
      <AppDropdown
        id="education-journal-student"
        v-model="studentId"
        :label="t('education.students')"
        show-label
        :options="[{ value: '', label: t('education.allStudents') }, ...studentChoices]"
      />
    </template>
    <template
      v-if="data?.items.length"
      #actions
    >
      <AppButton
        icon="download"
        :label="t('education.exportCsv')"
        variant="secondary"
        @click="exportGradebookCsv"
      />
    </template>
  </AppToolbar>
  <AppDisclosure :label="t('education.journalFilters')">
    <AppFormPage
      width="full"
      :show-actions="false"
      :submit-disabled="periodInvalid"
      @submit="refresh"
    >
      <AppDropdown
        v-if="compact"
        id="education-journal-preset"
        :model-value="activeQuarter"
        :options="quarterTabs.map(({ value, label }) => ({ value, label }))"
        :label="t('education.date')"
        show-label
        @update:model-value="(value) => onQuarter(String(value))"
      />
      <AppTabs
        v-else
        :model-value="activeQuarter"
        :items="quarterTabs"
        :label="t('education.date')"
        size="s"
        @update:model-value="onQuarter"
      />
      <AppToolbar :label="t('education.journalFilters')">
        <template #filters>
          <AppDateRangeField
            id="education-journal"
            v-model:from="from"
            v-model:to="to"
            :from-label="t('education.periodFrom')"
            :to-label="t('education.periodTo')"
            :invalid="periodInvalid"
          />
          <AppDropdown
            v-model="programId"
            :label="t('education.program')"
            :options="[{ value: '', label: t('education.filterAll') }, ...programChoices]"
            show-label
          />
          <AppDropdown
            v-model="resultStatus"
            :label="t('education.results')"
            :options="[
              { value: '', label: t('education.filterAll') },
              ...['pending', 'mastered', 'developing', 'needs_support'].map((value) => ({
                value,
                label: statusLabel(value),
              })),
            ]"
            show-label
          />
        </template>
        <template #actions>
          <AppButton
            leading-icon="restart"
            type="submit"
            :disabled="periodInvalid"
            variant="secondary"
          >
            {{ t('education.refresh') }}
          </AppButton>
          <AppButton
            v-if="
              from || to || studentId || programId || resultStatus || studentFilterMode !== 'all'
            "
            type="button"
            variant="ghost"
            @click="resetFilters"
          >
            {{ t('education.resetFilters') }}
          </AppButton>
        </template>
      </AppToolbar>
    </AppFormPage>
  </AppDisclosure>
  <EducationState
    :loading="loading && !data"
    :error="error"
    :variant="showMatrix ? 'table' : 'list'"
    @retry="refresh"
  />
  <EducationState
    v-if="choices.error.value"
    :error="choices.error.value"
    @retry="choices.refresh"
  />
  <template v-if="data">
    <AppToolbar
      v-if="!compact && data.items.length"
      :label="t('education.journal')"
    >
      <template #start>
        <AppTabs
          :model-value="viewMode"
          :items="viewTabs"
          :label="t('education.journal')"
          size="s"
          @update:model-value="onViewMode"
        />
      </template>
      <template
        v-if="showMatrix"
        #actions
      >
        <AppTabs
          :model-value="studentFilterMode"
          :items="studentFilterTabs"
          :label="t('education.students')"
          size="s"
          @update:model-value="onStudentFilter"
        />
      </template>
    </AppToolbar>

    <AppTableToolbar
      :pagination="{ offset, limit: 50, total: null, nextOffset: data.nextOffset, loading }"
      @update:offset="goToPage"
    />
    <EducationState
      v-if="!data.items.length"
      :empty="from || to ? t('education.noJournalPeriod') : t('education.noJournal')"
    />

    <AppDataTable
      v-else-if="showMatrix"
      table-class="edu-journal-matrix"
      :label="t('education.journalTable')"
      max-height="min(65dvh, 42rem)"
      sticky-header
      sticky-first-column
    >
      <template #structure>
        <caption class="visually-hidden">
          {{ t('education.journalDescription') }}
        </caption>
        <thead>
          <tr>
            <th
              scope="col"
              class="edu-journal-matrix__person"
            >
              {{ t('education.students') }}
            </th>
            <th
              v-for="entry in sortedLessons"
              :key="entry.id"
              scope="col"
            >
              <RouterLink
                :to="`/lessons/${entry.id}/results`"
                class="edu-journal__col-header"
              >
                <span class="edu-journal__col-date">{{ date(entry.startsAt) }}</span>
                <span
                  class="edu-journal__col-topic"
                  :title="entry.report?.topic || entry.title"
                >
                  {{ entry.report?.topic || entry.title }}
                </span>
              </RouterLink>
            </th>
            <th
              scope="col"
              class="edu-journal-matrix__number"
            >
              {{ t('education.mastered') }}
            </th>
            <th
              scope="col"
              class="edu-journal-matrix__number"
            >
              {{ t('education.attendanceRate') }}
            </th>
            <th
              scope="col"
              class="edu-journal-matrix__number"
            >
              {{ t('education.absences') }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="student in filteredRoster"
            :key="student.id"
          >
            <th
              scope="row"
              class="edu-journal-matrix__person"
            >
              <strong>{{ student.name ?? student.id }}</strong>
            </th>
            <td
              v-for="entry in sortedLessons"
              :key="entry.id"
              class="edu-journal-matrix__number"
            >
              <template v-if="studentLessonResult(entry.results, student.id)">
                <AppButton
                  size="s"
                  variant="ghost"
                  :aria-label="t('education.journalResultDetails', { student: student.name })"
                  @click="openResult(entry, student.id)"
                >
                  <EducationStatusBadge
                    :status="
                      resultStatusTone(studentLessonResult(entry.results, student.id)!.status)
                    "
                  >
                    {{ statusLabel(studentLessonResult(entry.results, student.id)!.status) }}
                  </EducationStatusBadge>
                </AppButton>
                <p class="app-secondary-text">
                  {{ attendanceLabel(studentLessonResult(entry.results, student.id)!.attendance) }}
                </p>
              </template>
              <span
                v-else
                class="app-secondary-text"
              >
                {{ t('education.noParticipation') }}
              </span>
              <template
                v-for="homework in entry.homeworkResults"
                :key="homework.submissionId"
              >
                <div v-if="homework.studentId === student.id">
                  <RouterLink
                    :to="`/homework/submissions/${homework.submissionId}`"
                    class="app-compact-link"
                  >
                    {{ homework.title }}
                  </RouterLink>
                </div>
              </template>
            </td>
            <td class="edu-journal-matrix__number">
              {{ studentStats(student.id).mastered }}
            </td>
            <td class="edu-journal-matrix__number">
              <span class="app-secondary-text">
                {{ percent(studentStats(student.id).percent) }}
              </span>
            </td>
            <td class="edu-journal-matrix__number">
              <span
                class="app-secondary-text edu-journal__absences"
                :class="{
                  'edu-journal__absences--alert': studentStats(student.id).absences > 0,
                }"
              >
                {{ studentStats(student.id).absences }}
              </span>
            </td>
          </tr>
        </tbody>
        <tfoot>
          <tr>
            <th
              scope="row"
              class="edu-journal-matrix__person"
            >
              {{ t('education.journalPageSummary') }}
            </th>
            <td
              v-for="entry in sortedLessons"
              :key="entry.id"
              class="edu-journal-matrix__number"
            >
              <div class="edu-journal__summary-cell">
                <span class="app-secondary-text">
                  {{ percent(lessonSummary.get(entry.id)?.percent ?? null) }}
                </span>
              </div>
            </td>
            <td class="edu-journal-matrix__number">
              {{ visibleStats.mastered }}
            </td>
            <td class="edu-journal-matrix__number">
              <span class="app-secondary-text">{{ percent(visibleStats.percent) }}</span>
            </td>
            <td class="edu-journal-matrix__number">
              <span class="app-secondary-text">
                {{ visibleStats.absences }}
              </span>
            </td>
          </tr>
        </tfoot>
      </template>
    </AppDataTable>

    <AppPageSection
      v-for="entry in showMatrix ? [] : data.items"
      :key="entry.id"
      :title="entry.title"
      padding="compact"
    >
      <template #actions>
        <AppButton
          :to="`/lessons/${entry.id}/results`"
          variant="secondary"
        >
          {{ t('education.openLesson') }}
        </AppButton>
      </template>
      <p class="app-secondary-text">
        {{ date(entry.startsAt) }} · {{ time(entry.startsAt) }} – {{ time(entry.endsAt) }}
      </p>
      <AppDataTable
        :columns="resultColumns"
        :rows="entry.results"
        row-key="studentId"
        :label="t('education.results')"
        :empty="t('education.noLessonResults')"
        mobile-layout="list"
      >
        <template #cell-status="{ row }">
          <EducationStatusBadge :status="resultStatusTone(row.status)">
            {{ statusLabel(row.status) }}
          </EducationStatusBadge>
        </template>
        <template #cell-attendance="{ row }">
          {{ attendanceLabel(row.attendance) }}
        </template>
        <template #actions="{ row }">
          <AppButton
            icon="eye"
            :label="t('education.journalResultDetails', { student: row.name })"
            variant="ghost"
            size="s"
            @click="openResult(entry, row.studentId)"
          />
        </template>
      </AppDataTable>
      <AppDisclosure
        v-if="entry.report"
        :label="t('education.lessonReport')"
      >
        <AppMetadataList
          :items="[
            { label: t('education.reportTopic'), value: entry.report.topic },
            { label: t('education.reportSummary'), value: entry.report.summary, full: true },
            ...(entry.report.teacherComment
              ? [
                  {
                    label: t('education.teacherComment'),
                    value: entry.report.teacherComment,
                    full: true,
                  },
                ]
              : []),
          ]"
        />
      </AppDisclosure>
      <AppDisclosure
        v-if="entry.homeworkResults?.length"
        :label="t('education.homeworkJournalResults')"
      >
        <AppItemList flush>
          <li
            v-for="homework in entry.homeworkResults"
            :key="homework.submissionId"
            class="app-item-list__row"
          >
            <div class="app-item-list__main">
              <RouterLink
                :to="`/homework/submissions/${homework.submissionId}`"
                class="app-compact-link"
              >
                {{ homework.title }}
              </RouterLink>
              <p class="app-secondary-text">{{ homework.name }}</p>
              <p v-if="homework.comment">{{ homework.comment }}</p>
            </div>
            <EducationStatusBadge
              :status="homework.resultStatus ? resultStatusTone(homework.resultStatus) : undefined"
            >
              {{
                homework.resultStatus
                  ? statusLabel(homework.resultStatus)
                  : t('education.homeworkAccepted')
              }}
            </EducationStatusBadge>
          </li>
        </AppItemList>
      </AppDisclosure>
    </AppPageSection>
  </template>
  <HomeworkSummary
    :group-id="id"
    :student-id="studentId || undefined"
    compact
  />
  <AppDialog
    v-model="resultOpen"
    :title="t('education.journalResultDetails', { student: selectedResult?.result.name ?? '' })"
    :description="selectedResult ? selectedResult.lesson.title : undefined"
    size="s"
  >
    <AppMetadataList :items="selectedResultInfo" />
    <p v-if="selectedResult?.result.comment">{{ selectedResult.result.comment }}</p>
    <template #footer>
      <AppButton
        v-if="selectedResult"
        :to="{
          path: `/lessons/${selectedResult.lesson.id}/results`,
          hash: `#result-student-${selectedResult.result.studentId}`,
        }"
        variant="secondary"
      >
        {{ t('education.openLesson') }}
      </AppButton>
    </template>
  </AppDialog>
</template>
<style scoped>
.edu-journal-matrix th {
  white-space: normal;
  overflow-wrap: anywhere;
}

.edu-journal-matrix__person {
  min-inline-size: 11.25rem;
  max-inline-size: 16rem;
}

.edu-journal-matrix p {
  margin: 0;
}

.edu-journal-matrix .edu-journal-matrix__number {
  text-align: center;
  font-variant-numeric: tabular-nums;
}

.edu-journal__col-header {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
  text-decoration: none;
  color: inherit;
  transition: var(--theme-transition);
}
.edu-journal__col-header:hover {
  color: var(--accent);
}
.edu-journal__col-date {
  font-weight: var(--type-body-medium-emphasis-weight);
  color: var(--text-1);
}
.edu-journal__col-topic {
  display: block;
  max-width: 220px;
  white-space: normal;
  overflow-wrap: anywhere;
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  color: var(--text-2);
}
.edu-journal__summary-cell {
  display: grid;
  gap: var(--space-2);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
}
.edu-journal__absences {
  font-variant-numeric: tabular-nums;
}
.edu-journal__absences--alert {
  color: var(--danger-text);
  font-weight: var(--type-body-small-emphasis-weight);
}
</style>
