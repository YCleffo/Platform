<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { personLabel } from '@/shared/formatting/person';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from './status';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { useTableLayout } from '@/shared/ui/data/useTableLayout';
import { lessonColumnLabels } from './lessonColumnLabels';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useJournalFilters } from './useJournalFilters';
import EducationStudentPicker from './EducationStudentPicker.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppTableToolbar from '@/shared/ui/data/AppTableToolbar.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import { formatCalendarDate, formatZonedTime, zonedDay } from '@/shared/formatting/calendar';
import type { JournalEntry, JournalStudentResult } from './educationTypes';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { formatPercent } from '@/shared/formatting/number';
import { useEducationFeedback, useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import {
  journalRoster,
  resultStatusKey,
  resultStatusTone,
  summarizeJournal,
  summarizeStudents,
} from './journal';
import { useJournalExport } from './useJournalExport';
import HomeworkSummary from './homework/HomeworkSummary.vue';
const { stateError, actionFailure } = useEducationFeedback();

const props = defineProps<{ groupName: string }>();
const route = useRoute();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const { measure, compact } = useTableLayout();
const id = computed(() => String(route.params.id ?? ''));
const {
  from,
  to,
  offset,
  studentId,
  programId,
  resultStatus,
  periodInvalid,
  filters,
  viewMode,
  activeQuarter,
  quarterTabs,
  studentFilterTabs,
  viewTabs,
  studentFilterMode,
  hasFilters,
  resetFilters,
  onStudentFilter,
  onQuarter,
  onViewMode,
  goToPage,
} = useJournalFilters();
const showMatrix = computed(() => !compact.value && viewMode.value === 'table');
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.journal(org, id.value, filters.value, signal),
  [id, filters],
);
const programs = useEducationResource(
  (org, signal) => educationApi.groupPrograms(org, id.value, signal),
  [id],
);
function time(value: string): string {
  return formatZonedTime(value, locale.value, workspace.header!.timezone);
}
function date(value: string): string {
  return formatCalendarDate(zonedDay(value, workspace.header!.timezone), locale.value, {
    dateStyle: 'long',
  });
}
function lessonSchedule(entry: JournalEntry): string {
  const day = formatCalendarDate(
    zonedDay(entry.startsAt, workspace.header!.timezone),
    locale.value,
  );
  return `${day} · ${time(entry.startsAt)}–${time(entry.endsAt)}`;
}
function statusLabel(status: string): string {
  return t(`education.${resultStatusKey(status)}`);
}

const sortedLessons = computed(() => {
  if (!data.value) return [];
  return [...data.value.items].reverse();
});

const lessonLabels = computed(() =>
  lessonColumnLabels(sortedLessons.value, locale.value, workspace.header!.timezone),
);
function lessonDetails(lesson: JournalEntry): string {
  return [date(lesson.startsAt), time(lesson.startsAt), lesson.report?.topic || lesson.title].join(
    ' · ',
  );
}

const resultColumns = computed<AppDataTableColumn<JournalStudentResult>[]>(() => [
  {
    key: 'name',
    label: t('education.students'),
    mobile: 'primary',
    value: (row) => personLabel(row.name),
  },
  { key: 'status', label: t('education.results'), mobile: 'summary' },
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
function resultDetails(lesson: JournalEntry, result: JournalStudentResult) {
  const published = lesson.status === 'completed' && result.status !== 'pending';
  return [
    { label: t('education.attendance'), value: attendanceLabel(result.attendance) },
    {
      label: t('education.journalPublication'),
      value: t(published ? 'education.journalPublished' : 'education.journalUnpublished'),
    },
  ];
}
function resultTarget(lesson: JournalEntry, result: JournalStudentResult) {
  return { path: `/lessons/${lesson.id}/results`, hash: `#result-student-${result.studentId}` };
}
const selectedResultInfo = computed(() => {
  const selected = selectedResult.value;
  if (!selected) return [];
  return [
    { label: t('education.results'), value: statusLabel(selected.result.status) },
    ...resultDetails(selected.lesson, selected.result),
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
const historicalRoster = computed(() => journalRoster(sortedLessons.value, locale.value));
const programChoices = computed(() =>
  [
    ...new Map(
      (programs.data.value?.items ?? []).map(
        (program) => [program.programId, program.name] as const,
      ),
    ).entries(),
  ].map(([value, label]) => ({ value, label })),
);
const statsByStudent = computed(() => summarizeStudents(sortedLessons.value));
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

const showFilters = computed(() =>
  Boolean(data.value?.items.length || hasFilters.value || offset.value),
);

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
const gradebook = useJournalExport({
  groupId: () => id.value,
  groupName: () => props.groupName,
  filters: () => filters.value,
  date,
  statusLabel,
  attendanceLabel,
});
</script>
<template>
  <AppPage
    :ref="measure"
    embedded
  >
    <AppToolbar
      v-if="showFilters"
      inline-filters
      equal-filters
      :label="t('education.journal')"
    >
      <template #filters>
        <EducationStudentPicker
          id="education-journal-student"
          v-model="studentId"
          :label="t('education.students')"
          :group-id="id"
          :all-label="t('education.allStudents')"
          :historical="historicalRoster"
        />
      </template>
      <template
        v-if="data?.items.length"
        #actions
      >
        <AppButton
          icon="download"
          touch-target="compact"
          :label="t('education.exportCsv')"
          variant="secondary"
          :loading="gradebook.exporting.value"
          :disabled="periodInvalid"
          @click="gradebook.run"
        />
      </template>
    </AppToolbar>
    <AppToolbar
      v-if="gradebook.exporting.value"
      :label="t('education.exportCsv')"
    >
      <template #start>
        <span role="status">
          {{ t('education.exportCsvProgress', { count: gradebook.loaded.value }) }}
        </span>
      </template>
      <template #actions>
        <AppButton
          variant="ghost"
          @click="gradebook.cancel"
        >
          {{ t('education.cancel') }}
        </AppButton>
      </template>
    </AppToolbar>
    <AppErrorState
      v-if="gradebook.error.value"
      inline
      v-bind="actionFailure(gradebook.error.value)"
    />
    <AppDisclosure
      v-if="showFilters"
      :label="t('education.journalFilters')"
    >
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
              v-if="hasFilters"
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
    <AppContentState
      :loading="loading && !data"
      v-bind="stateError(error)"
      :loading-variant="showMatrix ? 'table' : 'list'"
      retry
      @retry="refresh"
    />
    <AppContentState
      v-if="programs.error.value"
      v-bind="stateError(programs.error.value)"
      retry
      @retry="programs.refresh"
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
        :compact="compact"
        :pagination="{ offset, limit: 50, total: null, nextOffset: data.nextOffset, loading }"
        @update:offset="goToPage"
      />
      <AppContentState
        v-if="!data.items.length"
        :empty="t('education.noJournal')"
        :search-empty="
          hasFilters
            ? t(from || to ? 'education.noJournalPeriod' : 'education.noSearchResults')
            : null
        "
        :allow-global-search="false"
        @clear-search="resetFilters"
      >
        <template #empty-action>
          <AppButton
            icon="restart"
            :label="t('education.refresh')"
            :loading="loading"
            show-label
            variant="secondary"
            @click="refresh"
          />
        </template>
      </AppContentState>

      <AppDataTable
        v-else-if="showMatrix"
        table-class="edu-journal-matrix"
        :label="t('education.journalTable')"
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
                {{ t('education.student') }}
              </th>
              <th
                v-for="entry in sortedLessons"
                :key="entry.id"
                scope="col"
              >
                <RouterLink
                  :to="`/lessons/${entry.id}/results`"
                  class="edu-journal__col-header"
                  v-tooltip="true"
                  :aria-label="lessonDetails(entry)"
                >
                  {{ lessonLabels.get(entry.id) }}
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
                :aria-label="t('education.attendanceRate')"
              >
                {{ t('education.attendanceShort') }}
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
                <strong>{{ personLabel(student.name) }}</strong>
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
                    :aria-label="
                      t('education.journalResultDetails', { student: personLabel(student.name) })
                    "
                    @click="openResult(entry, student.id)"
                  >
                    <AppBadge
                      size="s"
                      :variant="
                        educationStatusVariant(
                          resultStatusTone(studentLessonResult(entry.results, student.id)!.status),
                        )
                      "
                    >
                      {{ statusLabel(studentLessonResult(entry.results, student.id)!.status) }}
                    </AppBadge>
                  </AppButton>
                  <p class="app-secondary-text">
                    {{
                      attendanceLabel(studentLessonResult(entry.results, student.id)!.attendance)
                    }}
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
                :aria-label="t('education.journalPageSummary')"
              >
                {{ t('education.total') }}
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
        :summary="lessonSchedule(entry)"
        padding="compact"
      >
        <template #actions>
          <AppButton
            :to="`/lessons/${entry.id}/results`"
            icon="arrow-right"
            :label="t('education.openLesson')"
            variant="ghost"
            size="s"
          />
        </template>
        <AppDataTable
          :columns="resultColumns"
          :rows="entry.results"
          row-key="studentId"
          :label="t('education.results')"
          :empty="t('education.noLessonResults')"
          mobile-layout="accordion"
          embedded
        >
          <template #cell-status="{ row }">
            <AppBadge
              size="s"
              :variant="educationStatusVariant(resultStatusTone(row.status))"
            >
              {{ statusLabel(row.status) }}
            </AppBadge>
          </template>
          <template #row-details="{ row }">
            <AppMetadataList :items="resultDetails(entry, row)" />
            <p v-if="row.comment">{{ row.comment }}</p>
            <AppButton
              :to="resultTarget(entry, row)"
              size="s"
              variant="secondary"
            >
              {{ t('education.openLesson') }}
            </AppButton>
          </template>
          <template #cell-attendance="{ row }">
            {{ attendanceLabel(row.attendance) }}
          </template>
          <template #actions="{ row }">
            <AppButton
              icon="eye"
              :label="t('education.journalResultDetails', { student: personLabel(row.name) })"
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
                <p class="app-secondary-text">{{ personLabel(homework.name) }}</p>
                <p v-if="homework.comment">{{ homework.comment }}</p>
              </div>
              <AppBadge
                size="s"
                :variant="
                  educationStatusVariant(
                    homework.resultStatus ? resultStatusTone(homework.resultStatus) : undefined,
                  )
                "
              >
                {{
                  homework.resultStatus
                    ? statusLabel(homework.resultStatus)
                    : t('education.homeworkAccepted')
                }}
              </AppBadge>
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
      :title="
        t('education.journalResultDetails', { student: personLabel(selectedResult?.result.name) })
      "
      :description="selectedResult ? selectedResult.lesson.title : undefined"
      size="s"
    >
      <AppMetadataList :items="selectedResultInfo" />
      <p v-if="selectedResult?.result.comment">{{ selectedResult.result.comment }}</p>
      <template #footer>
        <AppButton
          v-if="selectedResult"
          :to="resultTarget(selectedResult.lesson, selectedResult.result)"
          variant="secondary"
        >
          {{ t('education.openLesson') }}
        </AppButton>
      </template>
    </AppDialog>
  </AppPage>
</template>
<style scoped>
.edu-journal-matrix__person {
  overflow-wrap: break-word;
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
  justify-content: center;
  white-space: nowrap;
  font-weight: var(--type-body-medium-emphasis-weight);
  text-decoration: none;
  color: inherit;
  transition: var(--theme-transition);
}
.edu-journal__col-header:hover {
  color: var(--accent-text);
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
