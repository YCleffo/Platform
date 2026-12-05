<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import { formatCalendarDate, formatZonedTime } from '@/shared/formatting/calendar';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import {
  computeLessonSummaryMap,
  computeOverallGroupStats,
  computeStudentJournalStats,
  resultStatusKey,
  resultStatusToScore,
  resultStatusTone,
} from './journal';
import EducationState from './EducationState.vue';
import HomeworkSummary from './homework/HomeworkSummary.vue';
const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const id = computed(() => String(route.params.id ?? ''));
const queryString = (key: string): string =>
  typeof route.query[key] === 'string' ? (route.query[key] as string) : '';
const offset = ref(0);
const from = ref(queryString('from'));
const to = ref(queryString('to'));
const studentId = ref(queryString('studentId'));
const viewMode = ref<'table' | 'cards'>(queryString('view') === 'table' ? 'table' : 'cards');
const periodInvalid = computed(() => !!from.value && !!to.value && from.value > to.value);
const filters = computed(() => ({
  offset: offset.value,
  ...(from.value && to.value ? { from: from.value, to: to.value } : {}),
  ...(studentId.value ? { studentId: studentId.value } : {}),
}));
const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => {
    const [group, roster, journal] = await Promise.all([
      educationApi.group(org, id.value, signal),
      educationApi.groupStudents(org, id.value, 0, signal),
      educationApi.journal(org, id.value, filters.value, signal),
    ]);
    return { group, roster, journal };
  },
  [id, filters],
);
watch(
  () => [from.value, to.value, studentId.value],
  () => {
    offset.value = 0;
    const nextFrom = from.value || '';
    const nextTo = to.value || '';
    const nextStudent = studentId.value || '';
    if (
      nextFrom === queryString('from') &&
      nextTo === queryString('to') &&
      nextStudent === queryString('studentId')
    )
      return;
    void router.replace({
      query: {
        ...route.query,
        ...(nextFrom ? { from: nextFrom } : { from: undefined }),
        ...(nextTo ? { to: nextTo } : { to: undefined }),
        ...(nextStudent ? { studentId: nextStudent } : { studentId: undefined }),
        ...(offset.value ? { offset: String(offset.value) } : { offset: undefined }),
      },
    });
  },
);
watch(
  () => [route.query.from, route.query.to, route.query.studentId, route.query.view],
  () => {
    const nextFrom = queryString('from');
    const nextTo = queryString('to');
    const nextStudent = queryString('studentId');
    const nextView = queryString('view');
    if (from.value !== nextFrom) from.value = nextFrom;
    if (to.value !== nextTo) to.value = nextTo;
    if (studentId.value !== nextStudent) studentId.value = nextStudent;
    if (nextView === 'table' || nextView === 'cards') viewMode.value = nextView;
  },
);
function time(value: string): string {
  return formatZonedTime(value, locale.value, workspace.header!.timezone);
}
function date(value: string): string {
  return formatCalendarDate(
    new Intl.DateTimeFormat('en-CA', {
      timeZone: workspace.header!.timezone,
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).format(new Date(value)),
    locale.value,
    { dateStyle: 'long' },
  );
}
function statusLabel(status: string): string {
  return t(`education.${resultStatusKey(status)}`);
}

const sortedLessons = computed(() => {
  if (!data.value) return [];
  return [...data.value.journal.items].reverse();
});

function studentLessonResult(
  results: Array<{ studentId: string; status: string; comment?: string | null; name: string }>,
  sId: string,
) {
  return results.find((r) => r.studentId === sId);
}

const gradeScore = resultStatusToScore;

function studentGradeStats(sId: string) {
  return computeStudentJournalStats(data.value?.journal.items ?? [], sId);
}

const activeQuarter = ref<'all' | 'q1' | 'q2' | 'q3' | 'q4' | 'sem1' | 'sem2'>('all');

function setQuarterPreset(preset: 'all' | 'q1' | 'q2' | 'q3' | 'q4' | 'sem1' | 'sem2'): void {
  activeQuarter.value = preset;
  const now = new Date();
  const currentYear = now.getFullYear();
  const baseYear = now.getMonth() >= 7 ? currentYear : currentYear - 1;
  const nextYear = baseYear + 1;

  if (preset === 'q1') {
    from.value = `${baseYear}-09-01`;
    to.value = `${baseYear}-10-31`;
  } else if (preset === 'q2') {
    from.value = `${baseYear}-11-01`;
    to.value = `${baseYear}-12-31`;
  } else if (preset === 'q3') {
    from.value = `${nextYear}-01-10`;
    to.value = `${nextYear}-03-25`;
  } else if (preset === 'q4') {
    from.value = `${nextYear}-04-01`;
    to.value = `${nextYear}-05-31`;
  } else if (preset === 'sem1') {
    from.value = `${baseYear}-09-01`;
    to.value = `${baseYear}-12-31`;
  } else if (preset === 'sem2') {
    from.value = `${nextYear}-01-10`;
    to.value = `${nextYear}-05-31`;
  } else {
    from.value = '';
    to.value = '';
  }
}

const studentFilterMode = ref<'all' | 'needs_support' | 'low_attendance'>('all');

watch(viewMode, (value) => {
  if (queryString('view') === value) return;
  void router.replace({
    query: {
      ...route.query,
      ...(value === 'table' ? { view: 'table' } : { view: undefined }),
    },
  });
});

function resetFilters(): void {
  activeQuarter.value = 'all';
  studentFilterMode.value = 'all';
  from.value = '';
  to.value = '';
  studentId.value = '';
  offset.value = 0;
}

const filteredRoster = computed(() => {
  if (!data.value) return [];
  if (studentFilterMode.value === 'all') return data.value.roster.items;
  return data.value.roster.items.filter((student) => {
    const stats = studentGradeStats(student.id);
    if (studentFilterMode.value === 'needs_support') {
      return stats.avgGrade !== null && stats.avgGrade < 3.8;
    }
    if (studentFilterMode.value === 'low_attendance') {
      return stats.percent < 80;
    }
    return true;
  });
});

const lessonSummaryMap = computed(() => computeLessonSummaryMap(data.value?.journal.items ?? []));

const overallGroupStats = computed(() =>
  computeOverallGroupStats(
    data.value?.journal.items ?? [],
    (data.value?.roster.items ?? []).map((s) => s.id),
  ),
);

function exportGradebookCsv(): void {
  if (!data.value) return;
  const headers = [
    t('education.students'),
    ...sortedLessons.value.map((l) => `${date(l.startsAt)} (${l.report?.topic || l.title})`),
    t('education.averageGrade'),
    t('education.attendanceRate'),
    t('education.absences'),
  ];
  const rows = data.value.roster.items.map((student) => {
    const stats = studentGradeStats(student.id);
    const lessonCols = sortedLessons.value.map((lesson) => {
      const res = studentLessonResult(lesson.results, student.id);
      if (!res) return '—';
      const score = gradeScore(res.status);
      return score !== null ? `${score} (${statusLabel(res.status)})` : statusLabel(res.status);
    });
    return [
      student.name ?? student.id,
      ...lessonCols,
      stats.avgFormatted,
      `${stats.percent}%`,
      String(stats.absences),
    ];
  });

  const csvContent =
    '\uFEFF' +
    [headers, ...rows]
      .map((r) => r.map((c) => `"${String(c).replace(/"/g, '""')}"`).join(';'))
      .join('\r\n');
  const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
  const link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.setAttribute('download', `${data.value.group.name || 'group'}-gradebook.csv`);
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
}
</script>
<template>
  <section>
    <header class="edu-page-title">
      <div>
        <h1>{{ data?.group.name ?? t('education.journal') }} · {{ t('education.journal') }}</h1>
        <p class="edu-page-description">{{ t('education.journalDescription') }}</p>
        <RouterLink
          :to="`/groups/${id}`"
          class="edu-link"
        >
          {{ t('education.group') }}
        </RouterLink>
      </div>
      <div
        v-if="data"
        class="edu-page-title__actions"
      >
        <AppButton
          icon="download"
          :label="t('education.exportCsv')"
          size="s"
          variant="secondary"
          @click="exportGradebookCsv"
        />
      </div>
    </header>
    <HomeworkSummary
      :group-id="id"
      :student-id="studentId || undefined"
    />
    <EducationState
      :loading="loading && !data"
      :error="error"
      :variant="viewMode === 'table' ? 'table' : 'list'"
      @retry="refresh"
    />
    <AppCard
      v-if="data"
      class="edu-journal__filters"
      @submit.prevent="refresh"
      as="form"
    >
      <div
        class="edu-journal__presets"
        role="group"
        :aria-label="t('education.journal')"
      >
        <AppButton
          type="button"
          :variant="activeQuarter === 'all' && !from && !to ? 'primary' : 'soft'"
          :aria-pressed="activeQuarter === 'all' && !from && !to"
          @click="setQuarterPreset('all')"
        >
          {{ t('education.filterAll') }}
        </AppButton>
        <AppButton
          type="button"
          :variant="activeQuarter === 'q1' ? 'primary' : 'soft'"
          :aria-pressed="activeQuarter === 'q1'"
          @click="setQuarterPreset('q1')"
        >
          {{ t('education.quarter1') }}
        </AppButton>
        <AppButton
          type="button"
          :variant="activeQuarter === 'q2' ? 'primary' : 'soft'"
          :aria-pressed="activeQuarter === 'q2'"
          @click="setQuarterPreset('q2')"
        >
          {{ t('education.quarter2') }}
        </AppButton>
        <AppButton
          type="button"
          :variant="activeQuarter === 'q3' ? 'primary' : 'soft'"
          :aria-pressed="activeQuarter === 'q3'"
          @click="setQuarterPreset('q3')"
        >
          {{ t('education.quarter3') }}
        </AppButton>
        <AppButton
          type="button"
          :variant="activeQuarter === 'q4' ? 'primary' : 'soft'"
          :aria-pressed="activeQuarter === 'q4'"
          @click="setQuarterPreset('q4')"
        >
          {{ t('education.quarter4') }}
        </AppButton>
        <AppButton
          type="button"
          :variant="activeQuarter === 'sem1' ? 'primary' : 'soft'"
          :aria-pressed="activeQuarter === 'sem1'"
          @click="setQuarterPreset('sem1')"
        >
          {{ t('education.semester1') }}
        </AppButton>
        <AppButton
          type="button"
          :variant="activeQuarter === 'sem2' ? 'primary' : 'soft'"
          :aria-pressed="activeQuarter === 'sem2'"
          @click="setQuarterPreset('sem2')"
        >
          {{ t('education.semester2') }}
        </AppButton>
      </div>

      <div class="edu-filter-bar__fields">
        <AppDateRangeField
          id="education-journal"
          v-model:from="from"
          v-model:to="to"
          :from-label="t('education.periodFrom')"
          :to-label="t('education.periodTo')"
          :invalid="periodInvalid"
        />
        <AppDropdown
          id="education-journal-student"
          v-model="studentId"
          :label="t('education.students')"
          show-label
          :options="[
            { value: '', label: t('education.allStudents') },
            ...data.roster.items.map((student) => ({
              value: student.id,
              label: student.name ?? student.id,
            })),
          ]"
        />
        <AppButton
          type="submit"
          :disabled="periodInvalid"
          variant="soft"
        >
          {{ t('education.refresh') }}
        </AppButton>
        <AppButton
          v-if="from || to || studentId"
          type="button"
          variant="ghost"
          icon="close"
          :label="t('education.resetFilters')"
          @click="resetFilters"
        />
      </div>
    </AppCard>
    <template v-if="data">
      <div
        v-if="data.journal.items.length"
        class="edu-journal__viewbar"
      >
        <div
          class="edu-journal__viewtools"
          role="group"
          :aria-label="t('education.journal')"
        >
          <AppButton
            type="button"
            :variant="viewMode === 'table' ? 'primary' : 'soft'"
            :aria-pressed="viewMode === 'table'"
            @click="viewMode = 'table'"
          >
            {{ t('education.journalTable') }}
          </AppButton>
          <AppButton
            type="button"
            :variant="viewMode === 'cards' ? 'primary' : 'soft'"
            :aria-pressed="viewMode === 'cards'"
            @click="viewMode = 'cards'"
          >
            {{ t('education.journalCards') }}
          </AppButton>

          <template v-if="viewMode === 'table'">
            <AppButton
              type="button"
              :variant="studentFilterMode === 'all' ? 'primary' : 'soft'"
              :aria-pressed="studentFilterMode === 'all'"
              @click="studentFilterMode = 'all'"
            >
              {{ t('education.filterAll') }}
            </AppButton>
            <AppButton
              type="button"
              :variant="studentFilterMode === 'needs_support' ? 'primary' : 'soft'"
              :aria-pressed="studentFilterMode === 'needs_support'"
              @click="studentFilterMode = 'needs_support'"
            >
              {{ t('education.filterNeedsSupport') }}
            </AppButton>
            <AppButton
              type="button"
              :variant="studentFilterMode === 'low_attendance' ? 'primary' : 'soft'"
              :aria-pressed="studentFilterMode === 'low_attendance'"
              @click="studentFilterMode = 'low_attendance'"
            >
              {{ t('education.filterLowAttendance') }}
            </AppButton>
          </template>
        </div>
      </div>

      <EducationState
        v-if="!data.journal.items.length"
        :empty="from || to ? t('education.noJournalPeriod') : t('education.noJournal')"
      />

      <!-- Tabular Grid Mode -->
      <div
        v-else-if="viewMode === 'table'"
        class="edu-journal__matrix-wrapper edu-table-wrap"
        tabindex="0"
        :aria-label="t('education.journalTable')"
      >
        <table class="edu-journal__matrix edu-table">
          <caption class="edu-sr-only">
            {{ data.group.name }} · {{ t('education.journalDescription') }}
          </caption>
          <thead>
            <tr>
              <th
                scope="col"
                class="edu-journal__th-student edu-table__sticky"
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
                class="edu-table__center"
              >
                {{ t('education.averageGrade') }}
              </th>
              <th
                scope="col"
                class="edu-table__center"
              >
                {{ t('education.attendanceRate') }}
              </th>
              <th
                scope="col"
                class="edu-table__center"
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
              <td class="edu-journal__td-student edu-table__sticky">
                <strong>{{ student.name ?? student.id }}</strong>
              </td>
              <td
                v-for="entry in sortedLessons"
                :key="entry.id"
                class="edu-journal__score-cell edu-table__center"
              >
                <template v-if="studentLessonResult(entry.results, student.id)">
                  <RouterLink
                    :to="`/lessons/${entry.id}/results`"
                    class="edu-journal__score-link"
                    v-tooltip="true"
                    :aria-label="`${statusLabel(studentLessonResult(entry.results, student.id)!.status)}${studentLessonResult(entry.results, student.id)!.comment ? ': ' + studentLessonResult(entry.results, student.id)!.comment : ''}`"
                  >
                    <EducationStatusBadge
                      :status="
                        resultStatusTone(studentLessonResult(entry.results, student.id)!.status)
                      "
                    >
                      <strong class="edu-journal__score-val">
                        <AppIcon
                          v-if="
                            gradeScore(studentLessonResult(entry.results, student.id)!.status) ==
                            null
                          "
                          name="check"
                          :size="16"
                        />
                        <template v-else>
                          {{ gradeScore(studentLessonResult(entry.results, student.id)!.status) }}
                        </template>
                      </strong>
                    </EducationStatusBadge>
                  </RouterLink>
                </template>
                <span
                  v-else
                  class="edu-subtle"
                >
                  —
                </span>
                <template
                  v-for="homework in entry.homeworkResults"
                  :key="homework.submissionId"
                >
                  <div v-if="homework.studentId === student.id">
                    <RouterLink
                      :to="`/homework/submissions/${homework.submissionId}`"
                      class="edu-link"
                    >
                      {{ homework.title }}
                    </RouterLink>
                  </div>
                </template>
              </td>
              <td class="edu-table__center">
                <EducationStatusBadge
                  v-if="studentGradeStats(student.id).avgGrade !== null"
                  :status="studentGradeStats(student.id).gradeClass"
                >
                  {{ studentGradeStats(student.id).avgFormatted }}
                </EducationStatusBadge>
                <span
                  v-else
                  class="edu-subtle"
                >
                  —
                </span>
              </td>
              <td class="edu-table__center">
                <span class="edu-subtle edu-table__nowrap">
                  {{ studentGradeStats(student.id).attended }}/{{
                    studentGradeStats(student.id).total
                  }}
                  ({{ studentGradeStats(student.id).percent }}%)
                </span>
              </td>
              <td class="edu-table__center">
                <span
                  class="edu-subtle edu-journal__absences"
                  :class="{
                    'edu-journal__absences--alert': studentGradeStats(student.id).absences > 0,
                  }"
                >
                  {{ studentGradeStats(student.id).absences }}
                </span>
              </td>
            </tr>
          </tbody>
          <tfoot>
            <tr>
              <th
                scope="row"
                class="edu-journal__th-student edu-table__sticky"
              >
                {{ t('education.groupSummary') }}
              </th>
              <td
                v-for="entry in sortedLessons"
                :key="entry.id"
                class="edu-journal__score-cell edu-table__center"
              >
                <div class="edu-journal__summary-cell">
                  <span>Ø {{ lessonSummaryMap[entry.id]?.avg ?? '—' }}</span>
                  <span class="edu-subtle">
                    {{ lessonSummaryMap[entry.id]?.attendancePercent ?? 0 }}%
                  </span>
                </div>
              </td>
              <td class="edu-table__center">
                <EducationStatusBadge status="now">
                  Ø {{ overallGroupStats.avgGrade }}
                </EducationStatusBadge>
              </td>
              <td class="edu-table__center">
                <strong class="edu-subtle">{{ overallGroupStats.attendancePercent }}%</strong>
              </td>
              <td class="edu-table__center">
                <span class="edu-subtle">
                  {{ overallGroupStats.totalAbsences }}
                </span>
              </td>
            </tr>
          </tfoot>
        </table>

        <!-- Grade Legend -->
        <div class="edu-journal__legend">
          <span>{{ t('education.legendMastered') }}</span>
          <span>{{ t('education.legendDeveloping') }}</span>
          <span>{{ t('education.legendNeedsSupport') }}</span>
          <span>{{ t('education.legendPending') }}</span>
        </div>
      </div>
      <p
        v-if="viewMode === 'table'"
        class="edu-table-scroll-hint"
      >
        {{ t('education.tableScrollHint') }}
      </p>

      <!-- Classic Cards/List Mode -->
      <ul
        v-else
        class="edu-list"
      >
        <li
          v-for="entry in data.journal.items"
          :key="entry.id"
          class="edu-list__item edu-journal__entry"
        >
          <div class="edu-list__main">
            <strong>{{ date(entry.startsAt) }} · {{ entry.title }}</strong>
            <p class="edu-subtle">
              {{ time(entry.startsAt) }} – {{ time(entry.endsAt) }}
              <template v-if="entry.report">· {{ entry.report.topic }}</template>
            </p>
            <p v-if="entry.report">
              {{ entry.report.summary }}
            </p>
            <p
              v-if="entry.report?.teacherComment"
              class="edu-subtle"
            >
              {{ t('education.teacherComment') }}: {{ entry.report.teacherComment }}
            </p>
            <ul class="edu-journal__results">
              <li
                v-for="result in entry.results"
                :key="result.studentId"
              >
                <span>{{ result.name }}:</span>
                <EducationStatusBadge
                  :status="result.status === 'needs_support' ? 'cancelled' : result.status"
                >
                  {{ statusLabel(result.status) }}
                </EducationStatusBadge>
                <span
                  v-if="result.comment"
                  class="edu-subtle"
                >
                  {{ result.comment }}
                </span>
              </li>
            </ul>
            <div v-if="entry.homeworkResults?.length">
              <h3>{{ t('education.homeworkJournalResults') }}</h3>
              <ul class="edu-journal__results">
                <li
                  v-for="homework in entry.homeworkResults"
                  :key="homework.submissionId"
                >
                  <span>{{ homework.name }}</span>
                  <RouterLink
                    :to="`/homework/submissions/${homework.submissionId}`"
                    class="edu-link"
                  >
                    {{ homework.title }}
                  </RouterLink>
                  <EducationStatusBadge
                    :status="
                      homework.resultStatus ? resultStatusTone(homework.resultStatus) : undefined
                    "
                  >
                    {{
                      homework.resultStatus
                        ? statusLabel(homework.resultStatus)
                        : t('education.homeworkAccepted')
                    }}
                  </EducationStatusBadge>
                  <span
                    v-if="homework.comment"
                    class="edu-subtle"
                  >
                    {{ homework.comment }}
                  </span>
                </li>
              </ul>
            </div>
          </div>
          <AppButton
            :to="`/lessons/${entry.id}/results`"
            variant="soft"
          >
            {{ t('education.openLesson') }}
          </AppButton>
        </li>
      </ul>
      <div class="edu-form-actions">
        <AppButton
          v-if="offset"
          type="button"
          @click="offset = Math.max(0, offset - 50)"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
        <AppButton
          v-if="data.journal.nextOffset !== null"
          type="button"
          @click="offset = data.journal.nextOffset ?? 0"
          variant="soft"
        >
          {{ t('education.loadMore') }}
        </AppButton>
      </div>
    </template>
  </section>
</template>
