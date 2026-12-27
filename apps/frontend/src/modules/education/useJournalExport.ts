import { onScopeDispose, ref, shallowRef, watch } from 'vue';
import { downloadBlob } from '@/shared/browser/download';
import { buildCsv } from '@/shared/formatting/csv';
import { formatPercent } from '@/shared/formatting/number';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { educationApi } from './api';
import type { JournalEntry, JournalStudentResult } from './educationTypes';
import { useEducationI18n } from './i18n';
import { journalRoster, summarizeStudents } from './journal';
import { useEducationWorkspace } from './workspace';

type JournalFilters = NonNullable<Parameters<typeof educationApi.journal>[2]>;

/** Saves the whole selected period: the page on screen holds only a part of it. */
export function useJournalExport(options: {
  groupId: () => string;
  groupName: () => string;
  filters: () => JournalFilters;
  date: (instant: string) => string;
  statusLabel: (status: string) => string;
  attendanceLabel: (status: JournalStudentResult['attendance']) => string;
}) {
  const workspace = useEducationWorkspace();
  const { t, locale } = useEducationI18n();
  const exporting = ref(false);
  const loaded = ref(0);
  const error = shallowRef<unknown>(null);
  let controller: AbortController | null = null;

  function cancel(): void {
    controller?.abort();
    controller = null;
    exporting.value = false;
    error.value = null;
  }
  watch([options.groupId, () => workspace.organizationId, coreAdminSessionEpoch], cancel, {
    flush: 'sync',
  });
  onScopeDispose(cancel);

  async function loadPeriod(signal: AbortSignal): Promise<JournalEntry[]> {
    const organization = workspace.organizationId;
    const group = options.groupId();
    const filters = options.filters();
    // A lesson completed meanwhile moves the pages and repeats a lesson that is already loaded.
    const lessons = new Map<string, JournalEntry>();
    let offset: number | null = 0;
    while (offset !== null) {
      const page: Awaited<ReturnType<typeof educationApi.journal>> = await educationApi.journal(
        organization,
        group,
        { ...filters, offset },
        signal,
        true,
      );
      if (signal.aborted) break;
      for (const lesson of page.items) lessons.set(lesson.id, lesson);
      loaded.value = lessons.size;
      offset = page.nextOffset !== null && page.nextOffset > offset ? page.nextOffset : null;
    }
    return [...lessons.values()].reverse();
  }

  function rows(lessons: JournalEntry[]) {
    const stats = summarizeStudents(lessons);
    const results = new Map(
      lessons.map((lesson) => [
        lesson.id,
        new Map(lesson.results.map((result) => [result.studentId, result])),
      ]),
    );
    return [
      [
        t('education.students'),
        ...lessons.map(
          (lesson) => `${options.date(lesson.startsAt)} (${lesson.report?.topic || lesson.title})`,
        ),
        t('education.mastered'),
        t('education.attendanceRate'),
        t('education.absences'),
      ],
      ...journalRoster(lessons, locale.value).map((student) => {
        const summary = stats.get(student.id)!;
        return [
          student.name ?? student.id,
          ...lessons.map((lesson) => {
            const result = results.get(lesson.id)!.get(student.id);
            return result
              ? `${options.statusLabel(result.status)} · ${options.attendanceLabel(result.attendance)}`
              : '—';
          }),
          summary.mastered,
          formatPercent(summary.percent, locale.value),
          summary.absences,
        ];
      }),
    ];
  }

  async function run(): Promise<void> {
    if (exporting.value) return;
    const current = new AbortController();
    controller = current;
    exporting.value = true;
    loaded.value = 0;
    error.value = null;
    try {
      const lessons = await loadPeriod(current.signal);
      if (current.signal.aborted) return;
      downloadBlob(
        new Blob([buildCsv(rows(lessons))], { type: 'text/csv;charset=utf-8' }),
        `${options.groupName() || 'group'}-gradebook.csv`,
      );
    } catch (failure) {
      if (!current.signal.aborted) error.value = failure;
    } finally {
      if (controller === current) {
        controller = null;
        exporting.value = false;
      }
    }
  }

  return { exporting, loaded, error, run, cancel };
}
