import { onMounted, onScopeDispose, reactive, ref, watch } from 'vue';
import { ApiError } from '@/shared/api/errors';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import type { Lesson, Participant } from './educationTypes';
import { educationApi } from './api';
import { lessonStarted } from './status';
import { useEducationWorkspace } from './workspace';

export type AttendanceStatus = Participant['status'];

export const attendanceStatuses = ['pending', 'present', 'absent'] as const;

export function attendanceStatusKey(status: AttendanceStatus): string {
  return `education.${status === 'absent' ? 'absentStatus' : status}`;
}

interface Cell {
  pending?: AttendanceStatus;
  busy: boolean;
  uncertain: boolean;
  error: unknown;
}

/** Attendance uses one server clock and one write/reconciliation path on both screens. */
export function useAttendanceMarking(
  context: () => string,
  lessons: () => readonly Lesson[],
  update: (lessonId: string, studentId: string, person: Participant | undefined) => void,
) {
  const workspace = useEducationWorkspace();
  const auth = useAdminAuthStore();
  const cells = reactive(new Map<string, Cell>());
  const now = ref(workspace.estimatedNow());
  // Include page, group/lesson, period, organization and session when accepting reads or writes.
  let generation = 0;
  let timer: ReturnType<typeof setTimeout> | undefined;
  watch(
    [context, () => workspace.revision, coreAdminSessionEpoch],
    () => {
      generation++;
      cells.clear();
    },
    { flush: 'sync' },
  );
  function tick(): void {
    clearTimeout(timer);
    now.value = workspace.estimatedNow();
    if (!Number.isFinite(now.value) || document.hidden) return;
    const boundary = Math.min(
      ...lessons()
        .filter((lesson) => lesson.status === 'scheduled')
        .flatMap((lesson) => [Date.parse(lesson.startsAt), Date.parse(lesson.endsAt)])
        .filter((instant) => instant > now.value),
    );
    if (Number.isFinite(boundary)) {
      timer = setTimeout(tick, Math.min(2_147_483_647, Math.ceil(boundary - now.value)));
    }
  }
  watch([() => workspace.header, lessons], tick, { immediate: true });
  onMounted(() => {
    document.addEventListener('visibilitychange', tick);
    window.addEventListener('pageshow', tick);
  });
  onScopeDispose(() => {
    generation++;
    clearTimeout(timer);
    document.removeEventListener('visibilitychange', tick);
    window.removeEventListener('pageshow', tick);
  });
  const key = (lessonId: string, studentId: string) => `${lessonId}:${studentId}`;
  const cell = (lessonId: string, studentId: string) => cells.get(key(lessonId, studentId));
  const canManage = () => auth.can('education.schedule.manage');
  const reason = (lesson: Lesson) =>
    lesson.status === 'cancelled'
      ? 'cancelled'
      : !lessonStarted(lesson, now.value)
        ? 'not-started'
        : !canManage()
          ? 'read-only'
          : null;

  function take(lessonId: string, studentId: string) {
    const id = key(lessonId, studentId);
    const version = generation;
    const org = workspace.organizationId;
    return { id, org, current: () => version === generation };
  }
  async function readback(
    scope: ReturnType<typeof take>,
    lesson: Lesson,
    person: Participant,
  ): Promise<Participant | undefined> {
    const observed = await educationApi.participants(scope.org, lesson.id, undefined, true);
    const saved = observed.items.find((item) => item.id === person.id);
    if (scope.current()) update(lesson.id, person.id, saved);
    return saved;
  }
  async function save(lesson: Lesson, person: Participant, value: string): Promise<void> {
    const status: AttendanceStatus | null =
      value === 'pending' || value === 'present' || value === 'absent' ? value : null;
    const state = cell(lesson.id, person.id);
    if (!status || status === person.status || state?.busy || state?.uncertain || reason(lesson))
      return;
    const scope = take(lesson.id, person.id);
    if (!scope.org) return;
    cells.set(scope.id, { pending: status, busy: true, error: null, uncertain: false });
    try {
      await educationApi.attendance(scope.org, lesson.id, person.id, status);
      if (scope.current()) {
        update(lesson.id, person.id, { ...person, status });
        cells.delete(scope.id);
      }
    } catch (caught) {
      if (!scope.current()) return;
      const uncertain = !(caught instanceof ApiError && caught.status < 500);
      if (!uncertain) {
        cells.set(scope.id, { busy: false, uncertain: false, error: caught });
        return;
      }
      cells.set(scope.id, { busy: true, uncertain: true, error: caught });
      try {
        const saved = await readback(scope, lesson, person);
        if (scope.current()) {
          if (saved?.status === status) cells.delete(scope.id);
          else cells.set(scope.id, { busy: false, error: caught, uncertain: false });
        }
      } catch {
        if (scope.current()) cells.set(scope.id, { busy: false, error: caught, uncertain: true });
      }
    }
  }
  async function reconcile(lesson: Lesson, person: Participant): Promise<void> {
    const state = cell(lesson.id, person.id);
    if (!state?.uncertain || state.busy) return;
    const scope = take(lesson.id, person.id);
    cells.set(scope.id, { ...state, busy: true });
    try {
      await readback(scope, lesson, person);
      if (scope.current()) cells.delete(scope.id);
    } catch (caught) {
      if (scope.current()) cells.set(scope.id, { busy: false, error: caught, uncertain: true });
    }
  }
  return { now, cell, reason, canManage, save, reconcile };
}
