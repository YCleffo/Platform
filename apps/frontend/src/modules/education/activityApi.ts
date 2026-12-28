import {
  isUuid as id,
  isRecord as record,
  isNumber as num,
  isString as str,
} from '@/shared/api/guards';
import { type Guard, integer as count, instant, pageGuard } from './educationGuards';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import { ApiResponseError } from '@/shared/api/errors';
import type {
  Achievement,
  ActivityExercise,
  ActivityHistoryEntry,
  ActivityProgress,
  GroupActivityProgress,
} from './activityTypes';
import type { StudentActivityDefinition } from './student/api';

export const activityExerciseGuard: Guard<ActivityExercise> = (v): v is ActivityExercise =>
  record(v) &&
  record(v.attempt) &&
  id(v.attempt.id) &&
  str(v.attempt.status) &&
  instant(v.attempt.startedAt) &&
  (v.attempt.stateVersion === undefined || count(v.attempt.stateVersion)) &&
  (v.attempt.state === undefined || record(v.attempt.state)) &&
  record(v.exercise) &&
  ['ru', 'en'].includes(String(v.exercise.language)) &&
  ((str(v.exercise.text) && [15, 30, 60].includes(Number(v.exercise.durationSeconds))) ||
    (Array.isArray(v.exercise.rounds) &&
      v.exercise.rounds.length > 0 &&
      v.exercise.rounds.every(
        (r) =>
          record(r) &&
          str(r.id) &&
          str(r.kind) &&
          str(r.prompt) &&
          Array.isArray(r.options) &&
          r.options.length > 1 &&
          r.options.every((o) => record(o) && str(o.id) && str(o.label)),
      )));
export const achievementGuard: Guard<Achievement> = (v): v is Achievement =>
  record(v) &&
  str(v.code) &&
  str(v.name) &&
  str(v.description) &&
  count(v.ruleVersion) &&
  (v.unlockedAt === null || instant(v.unlockedAt)) &&
  (v.sourceType === null || str(v.sourceType)) &&
  (v.sourceId === null || str(v.sourceId)) &&
  record(v.progress) &&
  num(v.progress.current) &&
  v.progress.current >= 0 &&
  num(v.progress.target) &&
  v.progress.target > 0;
const historyGuard: Guard<ActivityHistoryEntry> = (v): v is ActivityHistoryEntry =>
  record(v) &&
  id(v.attemptId) &&
  instant(v.createdAt) &&
  ['ru', 'en'].includes(String(v.language)) &&
  num(v.accuracy) &&
  count(v.errors) &&
  (v.speedMeasured === undefined || typeof v.speedMeasured === 'boolean') &&
  (v.wpm === undefined || num(v.wpm)) &&
  (v.score === undefined || num(v.score));
export const progressGuard: Guard<ActivityProgress> = (v): v is ActivityProgress =>
  record(v) &&
  record(v.typing) &&
  count(v.typing.attempts) &&
  (v.typing.bestWpm === null || num(v.typing.bestWpm)) &&
  (v.typing.averageAccuracy === null || num(v.typing.averageAccuracy)) &&
  Array.isArray(v.typing.history) &&
  v.typing.history.every(historyGuard) &&
  record(v.logic) &&
  count(v.logic.attempts) &&
  (v.logic.bestScore === null || num(v.logic.bestScore)) &&
  Array.isArray(v.logic.history) &&
  v.logic.history.every(historyGuard) &&
  (v.logicHistoryIncomplete === undefined || typeof v.logicHistoryIncomplete === 'boolean') &&
  Array.isArray(v.achievements) &&
  v.achievements.every(achievementGuard) &&
  count(v.completedAssignments);
const progressPage = pageGuard(
  (v): v is GroupActivityProgress['items'][number] =>
    record(v) && id(v.studentId) && str(v.name) && progressGuard(v),
);
async function request<T>(
  org: string,
  path: string,
  guard: Guard<T>,
  method: 'GET' | 'POST' | 'PUT' = 'GET',
  body?: unknown,
  signal?: AbortSignal,
): Promise<T> {
  const value = await coreAdminHttp.request<unknown>(`/education${path}`, {
    method,
    headers: organizationHeaders(org),
    ...(body === undefined ? {} : { body }),
    signal,
  });
  if (!guard(value)) throw new ApiResponseError(path);
  return value;
}
const pathId = (value: string) => encodeURIComponent(value);
export const activityApi = {
  catalog: (org: string, signal?: AbortSignal) =>
    request(
      org,
      '/activities',
      (v): v is { items: StudentActivityDefinition[] } =>
        record(v) &&
        Array.isArray(v.items) &&
        v.items.every(
          (a) =>
            record(a) &&
            id(a.id) &&
            str(a.code) &&
            str(a.name) &&
            str(a.kind) &&
            count(a.contractVersion) &&
            typeof a.enabled === 'boolean' &&
            record(a.config) &&
            Array.isArray(a.metrics) &&
            str(a.requiredPermission),
        ),
      'GET',
      undefined,
      signal,
    ),
  achievements: (org: string, signal?: AbortSignal) =>
    request(
      org,
      '/student/achievements',
      (v): v is { items: Achievement[] } =>
        record(v) && Array.isArray(v.items) && v.items.every(achievementGuard),
      'GET',
      undefined,
      signal,
    ),
  progress: (org: string, signal?: AbortSignal, range?: { from: string; to: string }) => {
    const query = range ? '?' + new URLSearchParams({ from: range.from, to: range.to }) : '';
    return request(
      org,
      '/student/activity-progress' + query,
      progressGuard,
      'GET',
      undefined,
      signal,
    );
  },
  groupProgress: (
    org: string,
    groupId: string,
    from: string,
    to: string,
    activity: string,
    signal?: AbortSignal,
    offset = 0,
    studentId?: string,
  ) => {
    const query = new URLSearchParams({ from, to, activity, offset: String(offset) });
    if (studentId) query.set('studentId', pathId(studentId));
    return request(
      org,
      `/groups/${pathId(groupId)}/activity-progress?${query}`,
      (v): v is GroupActivityProgress =>
        record(v) &&
        v.from === from &&
        v.to === to &&
        progressPage(v) &&
        v.offset === offset &&
        (!studentId || v.items.every((student) => student.studentId === studentId)),
      'GET',
      undefined,
      signal,
    );
  },
};
