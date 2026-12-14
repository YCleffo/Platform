import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { useWorkspacePreference } from '@/shared/composables/useWorkspacePreference';
import { useEducationWorkspace } from './workspace';
import { useEducationI18n } from './i18n';

export function useJournalFilters() {
  const route = useRoute();
  const router = useRouter();
  const workspace = useEducationWorkspace();
  const { t } = useEducationI18n();
  const queryString = (key: string): string =>
    typeof route.query[key] === 'string' ? (route.query[key] as string) : '';
  const { value: savedView } = useWorkspacePreference<'table' | 'cards'>(
    () => 'collections.education.journal.view',
    (value) => value === 'table' ? value : 'cards',
    () => workspace.organizationId || undefined,
  );
  const offset = ref(Math.max(0, Number(queryString('offset')) || 0));
  const from = ref(queryString('from'));
  const to = ref(queryString('to'));
  const studentId = ref(queryString('studentId'));
  const programId = ref(queryString('programId'));
  const resultStatus = ref(queryString('resultStatus'));
  const viewMode = computed(() => {
    const view = queryString('view');
    return view === 'table' || view === 'cards' ? view : savedView.value;
  });
  const periodInvalid = computed(() => !!from.value && !!to.value && from.value > to.value);
  const filters = computed(() => ({
    offset: offset.value,
    ...(from.value && to.value && !periodInvalid.value ? { from: from.value, to: to.value } : {}),
    ...(studentId.value ? { studentId: studentId.value } : {}),
    ...(programId.value ? { programId: programId.value } : {}),
    ...(resultStatus.value ? { resultStatus: resultStatus.value } : {}),
  }));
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
      offset.value = Math.max(0, Number(queryString('offset')) || 0);
    },
  );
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
    ...(activeQuarter.value === 'custom'
      ? [{ value: 'custom', label: t('education.period') }]
      : []),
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
    if (value !== 'table' && value !== 'cards') return;
    savedView.value = value;
    void router.replace({ query: { ...route.query, view: value } });
  }
  function onStudentFilter(value: string): void {
    if (!['all', 'needs_support', 'low_attendance'].includes(value)) return;
    void router.replace({
      query: { ...route.query, studentFocus: value === 'all' ? undefined : value },
    });
  }

  const hasFilters = computed(() =>
    Boolean(
      from.value ||
      to.value ||
      studentId.value ||
      programId.value ||
      resultStatus.value ||
      studentFilterMode.value !== 'all',
    ),
  );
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

  function goToPage(next: number): void {
    void router.replace({ query: { ...route.query, offset: next ? String(next) : undefined } });
  }

  return {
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
  };
}
