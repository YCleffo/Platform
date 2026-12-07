import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { ApiResponseError } from '@/shared/api/errors';
import type { Lesson, Page, ResultStatus } from '../api';
import type { ActivityConfig } from '../activityTypes';
import { homeworkSummaryGuard, type HomeworkSummaryData } from '../homework/api';

export interface StudentActivityDefinition {
  id: string;
  code: string;
  name: string;
  kind: 'typing' | 'web-game' | 'test' | 'programming' | 'native-app';
  contractVersion: number;
  enabled: boolean;
  config: Record<string, unknown>;
  metrics: Record<string, unknown>[];
  requiredPermission: string;
}
export interface StudentAssignment {
  id: string;
  activityId: string;
  activityCode: string;
  activityName: string;
  groupId: string | null;
  groupName?: string | null;
  studentId: string | null;
  config: Record<string, unknown> | [];
  effectiveConfig?: ActivityConfig;
  opensAt: string | null;
  dueAt: string | null;
  completion: Record<string, unknown> | null;
  origin?: 'learning' | 'homework';
  createdAt?: string;
}
export interface StudentDiaryLesson {
  id: string;
  groupId: string;
  groupName: string;
  title: string;
  startsAt: string;
  endsAt: string;
  location: string;
  status: Lesson['status'];
  attendance: 'pending' | 'present' | 'absent';
  resultStatus: ResultStatus;
  resultComment: string | null;
}
export interface TypingResult {
  attemptId: string;
  durationSeconds: number;
  language: 'ru' | 'en';
  keystrokes: number;
  correctChars: number;
  errors: number;
  wpm: number;
  accuracy: number;
  createdAt?: string;
  typedCharacters?: number;
  corrections?: number;
  inputErrors?: number;
  telemetryVerified?: boolean;
  passed?: boolean;
}
export interface ActivityAttemptSummary {
  id: string;
  activityId: string;
  activityCode: string;
  activityName: string;
  assignmentId?: string | null;
  status: 'running' | 'finished' | 'expired' | 'failed';
  source: string;
  startedAt: string;
  finishedAt: string | null;
  durationSeconds?: number | null;
  language?: string | null;
  wpm?: number | null;
  accuracy?: number | null;
  errors?: number | null;
  score?: number | null;
  correctAnswers?: number | null;
  totalRounds?: number | null;
}
export interface StudentHome {
  nextLesson: StudentDiaryLesson | null;
  groups: { id: string; name: string; archivedAt: string | null }[];
  recentResults: StudentDiaryLesson[];
  activities: StudentActivityDefinition[];
  pendingAttempts: ActivityAttemptSummary[];
  bestTyping: TypingResult | null;
}
export interface StudentDashboard extends StudentHome {
  upcomingLessons: StudentDiaryLesson[];
  assessments: StudentAssignment[];
  homeworkOverview: HomeworkSummaryData | null;
  recentActivityResults: ActivityAttemptSummary[];
  recentAchievements: { id: string; name: string; unlockedAt: string }[];
  unreadNotifications: number | null;
}
export interface StudentLessonDetail extends StudentDiaryLesson {
  materials: { id: string; name: string; mime: string; sizeBytes: number; createdAt: string }[];
}

type Guard<T> = (value: unknown) => value is T;
const record = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null && !Array.isArray(value);
const text = (value: unknown): value is string => typeof value === 'string';
const uuid = (value: unknown): value is string =>
  text(value) && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(value);
const integer = (value: unknown): value is number =>
  typeof value === 'number' && Number.isSafeInteger(value) && value >= 0;
const number = (value: unknown): value is number =>
  typeof value === 'number' && Number.isFinite(value);
const instant = (value: unknown): value is string =>
  text(value) && Number.isFinite(Date.parse(value)) && value.includes('T');
const nullableText = (value: unknown): value is string | null => value === null || text(value);
const nullableInstant = (value: unknown): value is string | null =>
  value === null || instant(value);
const lessonStatus = (value: unknown): boolean =>
  ['scheduled', 'completed', 'cancelled'].includes(String(value));
const resultStatus = (value: unknown): value is ResultStatus =>
  ['pending', 'mastered', 'developing', 'needs_support'].includes(String(value));
const pageGuard =
  <T>(item: Guard<T>): Guard<Page<T>> =>
  (v): v is Page<T> =>
    record(v) &&
    Array.isArray(v.items) &&
    v.items.length <= 50 &&
    v.items.every(item) &&
    integer(v.limit) &&
    integer(v.offset) &&
    (v.nextOffset === null || integer(v.nextOffset));

const definitionGuard: Guard<StudentActivityDefinition> = (v): v is StudentActivityDefinition =>
  record(v) &&
  uuid(v.id) &&
  text(v.code) &&
  text(v.name) &&
  ['typing', 'web-game', 'test', 'programming', 'native-app'].includes(String(v.kind)) &&
  integer(v.contractVersion) &&
  typeof v.enabled === 'boolean' &&
  record(v.config) &&
  Array.isArray(v.metrics) &&
  text(v.requiredPermission);
const activityConfigGuard: Guard<ActivityConfig> = (v): v is ActivityConfig =>
  record(v) &&
  (v.language === 'ru' || v.language === 'en') &&
  (v.timeLimitSeconds === undefined || integer(v.timeLimitSeconds)) &&
  (v.mode === undefined ||
    ['words', 'sentences', 'numbers', 'code', 'accuracy'].some((value) => value === v.mode)) &&
  (v.difficulty === undefined || [1, 2, 3].some((value) => value === v.difficulty)) &&
  (v.rounds === undefined || v.rounds === 5 || v.rounds === 10) &&
  (v.minAccuracy === undefined || number(v.minAccuracy)) &&
  (v.targetWpm === undefined || number(v.targetWpm)) &&
  (v.maxAttempts === undefined || integer(v.maxAttempts));
const assignmentGuard: Guard<StudentAssignment> = (v): v is StudentAssignment =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.activityId) &&
  text(v.activityCode) &&
  text(v.activityName) &&
  (v.groupId === null || uuid(v.groupId)) &&
  (v.groupName === undefined || nullableText(v.groupName)) &&
  (v.studentId === null || uuid(v.studentId)) &&
  (record(v.config) || (Array.isArray(v.config) && v.config.length === 0)) &&
  (v.effectiveConfig === undefined || activityConfigGuard(v.effectiveConfig)) &&
  nullableInstant(v.opensAt) &&
  nullableInstant(v.dueAt) &&
  (v.completion === null || record(v.completion)) &&
  (v.origin === undefined || v.origin === 'learning' || v.origin === 'homework') &&
  (v.createdAt === undefined || instant(v.createdAt));
const diaryLessonGuard: Guard<StudentDiaryLesson> = (v): v is StudentDiaryLesson =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.groupId) &&
  text(v.groupName) &&
  text(v.title) &&
  instant(v.startsAt) &&
  instant(v.endsAt) &&
  text(v.location) &&
  lessonStatus(v.status) &&
  ['pending', 'present', 'absent'].includes(String(v.attendance)) &&
  resultStatus(v.resultStatus) &&
  nullableText(v.resultComment);
const typingResultGuard: Guard<TypingResult> = (v): v is TypingResult =>
  record(v) &&
  uuid(v.attemptId) &&
  integer(v.durationSeconds) &&
  ['ru', 'en'].includes(String(v.language)) &&
  integer(v.keystrokes) &&
  integer(v.correctChars) &&
  integer(v.errors) &&
  number(v.wpm) &&
  number(v.accuracy) &&
  (v.createdAt === undefined || instant(v.createdAt));
const attemptSummaryGuard: Guard<ActivityAttemptSummary> = (v): v is ActivityAttemptSummary =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.activityId) &&
  text(v.activityCode) &&
  text(v.activityName) &&
  ['running', 'finished', 'expired', 'failed'].includes(String(v.status)) &&
  text(v.source) &&
  instant(v.startedAt) &&
  nullableInstant(v.finishedAt) &&
  (v.assignmentId === undefined || v.assignmentId === null || uuid(v.assignmentId));
const homeGuard: Guard<StudentHome> = (v): v is StudentHome =>
  record(v) &&
  (v.nextLesson === null || diaryLessonGuard(v.nextLesson)) &&
  Array.isArray(v.groups) &&
  Array.isArray(v.recentResults) &&
  v.recentResults.every(diaryLessonGuard) &&
  Array.isArray(v.activities) &&
  v.activities.every(definitionGuard) &&
  Array.isArray(v.pendingAttempts) &&
  v.pendingAttempts.every(attemptSummaryGuard) &&
  (v.bestTyping === null || typingResultGuard(v.bestTyping));
const dashboardGuard: Guard<Omit<StudentDashboard, 'unreadNotifications'>> = (
  v,
): v is Omit<StudentDashboard, 'unreadNotifications'> =>
  record(v) &&
  homeGuard(v) &&
  Array.isArray(v.upcomingLessons) &&
  v.upcomingLessons.every(diaryLessonGuard) &&
  Array.isArray(v.assessments) &&
  v.assessments.every(assignmentGuard) &&
  (v.homeworkOverview === null || homeworkSummaryGuard(v.homeworkOverview)) &&
  Array.isArray(v.recentActivityResults) &&
  v.recentActivityResults.every(attemptSummaryGuard) &&
  Array.isArray(v.recentAchievements) &&
  v.recentAchievements.every(
    (entry: unknown) =>
      record(entry) && uuid(entry.id) && text(entry.name) && instant(entry.unlockedAt),
  );
const lessonDetailGuard: Guard<StudentLessonDetail> = (v): v is StudentLessonDetail =>
  diaryLessonGuard(v) &&
  Array.isArray((v as unknown as Record<string, unknown>).materials) &&
  ((v as unknown as Record<string, unknown>).materials as unknown[]).every(
    (m) =>
      record(m) &&
      uuid(m.id) &&
      text(m.name) &&
      text(m.mime) &&
      integer(m.sizeBytes) &&
      instant(m.createdAt),
  );
const configGuard: Guard<StudentActivityDefinition & { assignments: StudentAssignment[] }> = (
  v,
): v is StudentActivityDefinition & { assignments: StudentAssignment[] } =>
  definitionGuard(v) &&
  Array.isArray((v as unknown as Record<string, unknown>).assignments) &&
  ((v as unknown as Record<string, unknown>).assignments as unknown[]).every(assignmentGuard);
async function get<T>(
  path: string,
  org: string,
  guard: Guard<T>,
  signal?: AbortSignal,
): Promise<T> {
  const payload = await coreAdminHttp.request<unknown>(path, {
    method: 'GET',
    headers: { 'X-Education-Organization': org },
    signal,
  });
  if (guard(payload)) return payload;
  throw new ApiResponseError(path);
}

const pathId = (id: string): string => encodeURIComponent(id);

export const studentPortalApi = {
  home: (org: string, signal?: AbortSignal) =>
    get('/education/student/home', org, homeGuard, signal),
  async dashboard(org: string, signal?: AbortSignal): Promise<StudentDashboard> {
    const dashboard = await workspaceApi.getDashboard(org, { signal, view: 'student' });
    const projection = dashboard.widgets.find((widget) => widget.id === 'education.student')?.data;
    if (dashboard.organizationId !== org || !dashboardGuard(projection)) {
      throw new ApiResponseError('/workspace/dashboard');
    }
    const unread = dashboard.widgets.find((widget) => widget.id === 'notifications.unread')?.data
      ?.unreadCount;
    return { ...projection, unreadNotifications: integer(unread) ? unread : null };
  },
  diary: (org: string, offset = 0, signal?: AbortSignal) =>
    get(`/education/student/lessons?offset=${offset}`, org, pageGuard(diaryLessonGuard), signal),
  schedule: (org: string, from: string, to: string, signal?: AbortSignal) =>
    get(
      `/education/student/schedule?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`,
      org,
      (v): v is { from: string; to: string; items: StudentDiaryLesson[] } =>
        record(v) &&
        text(v.from) &&
        text(v.to) &&
        Array.isArray(v.items) &&
        v.items.every(diaryLessonGuard),
      signal,
    ),
  lesson: (org: string, id: string, signal?: AbortSignal) =>
    get(`/education/student/lessons/${pathId(id)}`, org, lessonDetailGuard, signal),
  activities: (org: string, signal?: AbortSignal) =>
    get(
      '/education/student/activities',
      org,
      (v): v is { items: StudentActivityDefinition[] } =>
        record(v) && Array.isArray(v.items) && v.items.every(definitionGuard),
      signal,
    ),
  activityConfig: (org: string, code: string, signal?: AbortSignal) =>
    get(`/education/student/activities/${pathId(code)}`, org, configGuard, signal),
  attempts: (org: string, offset = 0, signal?: AbortSignal) =>
    get(
      `/education/student/attempts?offset=${offset}`,
      org,
      pageGuard(attemptSummaryGuard),
      signal,
    ),
};
