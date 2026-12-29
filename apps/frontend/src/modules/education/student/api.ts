import { isTypingMode, isTypingSubmode } from '@/modules/activity/typingModes';
import {
  hasValidActivityScores,
  isAttemptStatus,
  type ActivityScores,
  type AttemptStatus,
} from '../activityTypes';
import {
  isUuid as uuid,
  isRecord as record,
  isString as text,
  isNumber as number,
  isNullableString as nullableText,
} from '@/shared/api/guards';
import {
  type Guard,
  pageGuard,
  portalLessonGuard,
  instant,
  nullableInstant,
  integer,
} from '../educationGuards';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { ApiResponseError } from '@/shared/api/errors';
import type { PortalLesson, Page, ResultStatus } from '../educationTypes';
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
export interface StudentDiaryLesson extends PortalLesson {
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
  speedMeasured?: boolean | null;
  accuracy: number;
  createdAt?: string;
  typedCharacters?: number;
  corrections?: number;
  inputErrors?: number;
  telemetryVerified?: boolean;
  passed?: boolean;
}
export interface TypingHistory extends Page<TypingResult> {
  best: TypingResult | null;
}
export interface ActivityAttemptSummary extends ActivityScores {
  id: string;
  activityId: string;
  activityCode: string;
  activityName: string;
  assignmentId?: string | null;
  status: AttemptStatus;
  revokedAt?: string | null;
  source: string;
  startedAt: string;
  finishedAt: string | null;
  durationSeconds?: number | null;
  language?: string | null;
  wpm?: number | null;
  speedMeasured?: boolean | null;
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
  recentAchievements: {
    id: string;
    code?: string;
    ruleVersion?: number;
    name: string;
    unlockedAt: string;
  }[];
  unreadNotifications: number | null;
}
export interface StudentLessonDetail extends StudentDiaryLesson {
  materials: { id: string; name: string; mime: string; sizeBytes: number; createdAt: string }[];
}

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
const optionalInteger = (value: unknown, min: number, max: number): boolean =>
  value === undefined || (integer(value) && value >= min && value <= max);
const activityConfigGuard: Guard<ActivityConfig> = (v): v is ActivityConfig =>
  record(v) &&
  (v.language === 'ru' || v.language === 'en') &&
  (v.mode === undefined || isTypingMode(v.mode)) &&
  (v.submode === undefined || isTypingSubmode(v.submode)) &&
  optionalInteger(v.timeLimitSeconds, 10, 600) &&
  optionalInteger(v.wordCount, 5, 250) &&
  optionalInteger(v.difficulty, 1, 3) &&
  optionalInteger(v.rounds, 3, 20) &&
  optionalInteger(v.minAccuracy, 0, 100) &&
  optionalInteger(v.targetWpm, 0, 300) &&
  optionalInteger(v.maxAttempts, 1, 20) &&
  (v.punctuation === undefined || typeof v.punctuation === 'boolean') &&
  (v.numbers === undefined || typeof v.numbers === 'boolean') &&
  (v.customText === undefined || (text(v.customText) && [...v.customText].length <= 4000));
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
  portalLessonGuard(v, instant) &&
  v.attendance !== undefined &&
  v.resultStatus !== undefined &&
  v.resultComment !== undefined;
const typingResultGuard: Guard<TypingResult> = (v): v is TypingResult =>
  record(v) &&
  uuid(v.attemptId) &&
  integer(v.durationSeconds) &&
  (v.language === 'ru' || v.language === 'en') &&
  integer(v.keystrokes) &&
  integer(v.correctChars) &&
  integer(v.errors) &&
  (v.speedMeasured == null || typeof v.speedMeasured === 'boolean') &&
  number(v.wpm) &&
  v.wpm >= 0 &&
  number(v.accuracy) &&
  v.accuracy >= 0 &&
  v.accuracy <= 100 &&
  (v.createdAt === undefined || instant(v.createdAt));
const typingBestGuard: Guard<TypingResult> = (v): v is TypingResult =>
  typingResultGuard(v) && v.speedMeasured !== false;
const typingPageGuard = pageGuard(typingResultGuard);
const attemptSummaryGuard: Guard<ActivityAttemptSummary> = (v): v is ActivityAttemptSummary =>
  record(v) &&
  hasValidActivityScores(v) &&
  uuid(v.id) &&
  uuid(v.activityId) &&
  text(v.activityCode) &&
  text(v.activityName) &&
  isAttemptStatus(v.status) &&
  (v.revokedAt === undefined || nullableInstant(v.revokedAt)) &&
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
  (v.bestTyping === null || typingBestGuard(v.bestTyping));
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
      record(entry) &&
      uuid(entry.id) &&
      text(entry.name) &&
      instant(entry.unlockedAt) &&
      (entry.code === undefined || text(entry.code)) &&
      (entry.ruleVersion === undefined || Number.isSafeInteger(entry.ruleVersion)),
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
    headers: organizationHeaders(org),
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
  typingHistory: (org: string, offset = 0, signal?: AbortSignal) =>
    get(
      `/education/student/typing?offset=${offset}`,
      org,
      (v): v is TypingHistory =>
        typingPageGuard(v) &&
        v.offset === offset &&
        'best' in v &&
        (v.best === null || typingBestGuard(v.best)),
      signal,
    ),
};
