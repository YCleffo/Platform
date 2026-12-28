import { isTimeZone } from '@/shared/formatting/calendar';
import { isUuid as uuid, isRecord as record, isString as text } from '@/shared/api/guards';
import type {
  GroupFilters,
  Lesson,
  TimelineItem,
  Schedule,
  Participant,
  AttendanceColumn,
  ResultStatus,
  StudentAttendanceEntry,
  StudentProgress,
  GroupActivityAttempt,
  Material,
  Attention,
  Page,
  GroupProgram,
} from './educationTypes';
import {
  type Guard,
  pageGuard,
  integer,
  instant,
  date,
  named,
  programGuard,
  groupProgramGuard,
  progressGuard,
  teacherGuard,
  contextGuard,
  headerGuard,
  groupGuard,
  studentGuard,
  lessonGuard,
  eventGuard,
  timelineGuard,
  scheduleGuard,
  materialGuard,
  participantGuard,
  lessonReportGuard,
  lessonResultsGuard,
  journalEntryGuard,
  studentCardGuard,
  assignmentGuard,
  groupActivityAttemptGuard,
  studentAttendanceGuard,
  studentResultEntryGuard,
  studentProgressGuard,
  savedResultGuard,
} from './educationGuards';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import { educationUpload, educationDownload, educationPreviewSource } from './fileTransfer';
import { ApiError, ApiResponseError } from '@/shared/api/errors';
import {
  educationRead,
  educationTags,
  invalidateEducationCache,
  educationMeasurements,
} from './cache';

function checked<T>(value: unknown, guard: Guard<T>, path: string): T {
  if (!guard(value)) throw new ApiResponseError(path);
  return value;
}

async function get<T>(
  path: string,
  organization: string | null,
  guard: Guard<T>,
  signal?: AbortSignal,
  fresh = false,
): Promise<T> {
  const load = async (requestSignal?: AbortSignal): Promise<T> =>
    checked(
      await coreAdminHttp.request<unknown>(`/education${path}`, {
        signal: requestSignal,
        headers: organizationHeaders(organization),
      }),
      guard,
      path,
    );
  return fresh ? load(signal) : educationRead(organization, path, load, signal);
}
async function write<T>(
  path: string,
  organization: string,
  body: unknown,
  guard: Guard<T>,
  method: 'POST' | 'PUT' | 'DELETE' = 'POST',
): Promise<T> {
  const started = performance.now();
  try {
    return checked(
      await coreAdminHttp.request<unknown>(`/education${path}`, {
        method,
        body,
        headers: organizationHeaders(organization),
      }),
      guard,
      path,
    );
  } finally {
    invalidateEducationCache(educationTags(path));
    educationMeasurements.record('write', started);
  }
}
const updated: Guard<{ updated: true }> = (v): v is { updated: true } =>
  record(v) && v.updated === true;
const deleted: Guard<{ id: string; deleted: true }> = (v): v is { id: string; deleted: true } =>
  record(v) && uuid(v.id) && v.deleted === true;
function pathId(id: string): string {
  if (!uuid(id)) throw new ApiError(404, 'http.not_found', 'Record not found.');
  return id;
}
const query = (path: string, offset: number, search = '') => {
  const term = search.trim();
  const filter = term ? `q=${encodeURIComponent(term)}&` : '';
  return `${path}${path.includes('?') ? '&' : '?'}${filter}offset=${offset}`;
};

export const educationApi = {
  revokeActivityAttempt: (org: string, id: string) =>
    write(
      `/attempts/${pathId(id)}/revoke`,
      org,
      {},
      (value): value is { id: string; studentId: string; revokedAt: string } =>
        record(value) && value.id === id && uuid(value.studentId) && instant(value.revokedAt),
      'PUT',
    ),
  async activateStudent(code: string, signal?: AbortSignal) {
    const path = '/education/student-activate';
    try {
      const result = await coreAdminHttp.request<unknown>(path, {
        method: 'POST',
        body: { code },
        signal,
      });
      return checked(
        result,
        (value): value is { studentId: string; organizationId: string; accountId: string } =>
          record(value) &&
          uuid(value.studentId) &&
          uuid(value.organizationId) &&
          uuid(value.accountId),
        path,
      );
    } finally {
      invalidateEducationCache(['context', 'student', 'students', 'groups', 'header']);
    }
  },
  programs: (org: string, offset = 0, signal?: AbortSignal) =>
    get(query('/programs', offset), org, pageGuard(programGuard), signal),
  program: (org: string, id: string, signal?: AbortSignal) =>
    get(`/programs/${pathId(id)}`, org, programGuard, signal),
  createProgram: (org: string, values: { name: string; description: string }) =>
    write('/programs', org, values, programGuard),
  updateProgram: (
    org: string,
    id: string,
    values: { name: string; description: string; archived?: boolean; version: number },
  ) => write(`/programs/${pathId(id)}`, org, values, programGuard, 'PUT'),
  createCurriculumModule: (
    org: string,
    id: string,
    values: { name: string; description: string; position: number },
  ) =>
    write(
      `/programs/${pathId(id)}/modules`,
      org,
      values,
      (v): v is { id: string } => record(v) && uuid(v.id),
    ),
  updateCurriculumModule: (
    org: string,
    id: string,
    values: {
      name: string;
      description: string;
      position: number;
      archived?: boolean;
      version: number;
    },
  ) =>
    write(
      `/curriculum-modules/${pathId(id)}`,
      org,
      values,
      (v): v is { id: string } => record(v) && uuid(v.id),
      'PUT',
    ),
  createCurriculumLesson: (
    org: string,
    id: string,
    values: { title: string; description: string; position: number },
  ) =>
    write(
      `/curriculum-modules/${pathId(id)}/lessons`,
      org,
      values,
      (v): v is { id: string } => record(v) && uuid(v.id),
    ),
  updateCurriculumLesson: (
    org: string,
    id: string,
    values: {
      title: string;
      description: string;
      position: number;
      archived?: boolean;
      version: number;
    },
  ) =>
    write(
      `/curriculum-lessons/${pathId(id)}`,
      org,
      values,
      (v): v is { id: string } => record(v) && uuid(v.id),
      'PUT',
    ),
  groupPrograms: (org: string, id: string, signal?: AbortSignal) =>
    get(
      `/groups/${pathId(id)}/programs`,
      org,
      (v): v is { items: GroupProgram[] } =>
        record(v) && Array.isArray(v.items) && v.items.every(groupProgramGuard),
      signal,
    ),
  assignProgram: (org: string, id: string, programId: string) =>
    write(
      `/groups/${pathId(id)}/programs`,
      org,
      { programId },
      (v): v is { id: string } => record(v) && uuid(v.id),
    ),
  groupProgress: (org: string, id: string, signal?: AbortSignal) =>
    get(`/groups/${pathId(id)}/progress`, org, progressGuard, signal),
  groupTeachers: (org: string, id: string, signal?: AbortSignal) =>
    get(`/groups/${pathId(id)}/teachers`, org, teacherGuard, signal),
  assignTeachers: (org: string, id: string, accountIds: string[]) =>
    write(`/groups/${pathId(id)}/teachers`, org, { accountIds }, teacherGuard, 'PUT'),
  createStudent: (
    org: string,
    values: {
      givenName: string;
      familyName: string;
      middleName?: string;
      birthDate?: string;
      groupId: string;
    },
  ) => write('/students/new', org, values, studentGuard),
  context: (signal?: AbortSignal) => get('/context', null, contextGuard, signal),
  header: (org: string, signal?: AbortSignal) =>
    get('/today/header?includeUnread=0', org, headerGuard, signal, true),
  profile: (org: string, signal?: AbortSignal) => get('/profile', org, headerGuard, signal),
  schedule: (org: string, from: string, to: string, signal?: AbortSignal) =>
    get(
      `/schedule?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`,
      org,
      (v): v is Schedule => scheduleGuard(v) && v.from === from && v.to === to,
      signal,
    ),
  timeline: (org: string, selected: string, signal?: AbortSignal) =>
    get(
      `/timeline?date=${encodeURIComponent(selected)}`,
      org,
      (v): v is { date: string; timezone: string; items: TimelineItem[] } =>
        record(v) &&
        v.date === selected &&
        date(v.date) &&
        isTimeZone(v.timezone) &&
        Array.isArray(v.items) &&
        v.items.every(timelineGuard),
      signal,
    ),
  next: (org: string, signal?: AbortSignal) =>
    get('/lessons/next', org, (v): v is Lesson | null => v === null || lessonGuard(v), signal),
  current: (org: string, signal?: AbortSignal) =>
    get('/lessons/current', org, (v): v is Lesson | null => v === null || lessonGuard(v), signal),
  attention: (org: string, signal?: AbortSignal) =>
    get(
      '/attention',
      org,
      (v): v is Attention =>
        record(v) &&
        date(v.date) &&
        Array.isArray(v.items) &&
        v.items.every(
          (item) =>
            record(item) &&
            uuid(item.id) &&
            text(item.title) &&
            integer(item.absentCount) &&
            item.absentCount > 0,
        ),
      signal,
    ),
  groups: (org: string, offset = 0, signal?: AbortSignal, filters: GroupFilters = {}) => {
    const params = new URLSearchParams({ offset: String(offset) });
    if (filters.activeOnly) params.set('activeOnly', '1');
    if (filters.q) params.set('q', filters.q);
    for (const key of ['id', 'excludeId', 'sameOwnerAs', 'studentId'] as const) {
      const value = filters[key];
      if (value) params.set(key, pathId(value));
    }
    return get(`/groups?${params}`, org, pageGuard(groupGuard), signal);
  },
  group: (org: string, id: string, signal?: AbortSignal) =>
    get(`/groups/${pathId(id)}`, org, groupGuard, signal),
  groupLinks: (org: string, id: string, offset = 0, signal?: AbortSignal) =>
    get(query(`/groups/${pathId(id)}/links`, offset), org, pageGuard(groupGuard), signal),
  groupScheduledLessons: (org: string, id: string, offset = 0, signal?: AbortSignal) =>
    get(
      query(`/groups/${pathId(id)}/scheduled-lessons`, offset),
      org,
      pageGuard(lessonGuard),
      signal,
    ),
  groupAttendance: (
    org: string,
    id: string,
    from: string,
    to: string,
    offset = 0,
    signal?: AbortSignal,
  ) =>
    get(
      query(`/groups/${pathId(id)}/attendance?${new URLSearchParams({ from, to })}`, offset),
      org,
      pageGuard(
        (value): value is AttendanceColumn =>
          record(value) &&
          lessonGuard(value.lesson) &&
          value.lesson.groupId === id &&
          Array.isArray(value.people) &&
          value.people.every(participantGuard),
      ),
      signal,
    ),
  groupStudents: (org: string, id: string, offset = 0, signal?: AbortSignal, search = '') =>
    get(
      query(`/groups/${pathId(id)}/students`, offset, search),
      org,
      pageGuard(studentGuard),
      signal,
    ),
  students: (org: string, offset = 0, signal?: AbortSignal, search = '') =>
    get(query('/students', offset, search), org, pageGuard(studentGuard), signal),
  candidates: (org: string, offset = 0, signal?: AbortSignal) =>
    get(query('/people/candidates', offset), org, pageGuard(named), signal),
  files: (org: string, offset = 0, lessonId?: string, signal?: AbortSignal) =>
    get(
      query(lessonId ? `/lessons/${pathId(lessonId)}/materials` : '/files', offset),
      org,
      pageGuard(materialGuard),
      signal,
    ),
  lesson: (org: string, id: string, signal?: AbortSignal) =>
    get(`/lessons/${pathId(id)}`, org, lessonGuard, signal),
  participants: (org: string, id: string, signal?: AbortSignal, fresh = false) =>
    get(
      `/lessons/${pathId(id)}/participants`,
      org,
      (v): v is { items: Participant[] } =>
        record(v) && Array.isArray(v.items) && v.items.every(participantGuard),
      signal,
      fresh,
    ),
  lessonResults: (org: string, id: string, signal?: AbortSignal) =>
    get(`/lessons/${pathId(id)}/results`, org, lessonResultsGuard, signal),
  saveLessonReport: (
    org: string,
    id: string,
    values: { topic: string; summary: string; teacherComment: string | null },
  ) => write(`/lessons/${pathId(id)}/report`, org, values, lessonReportGuard, 'PUT'),
  saveLessonResult: (
    org: string,
    id: string,
    studentId: string,
    values: { status: ResultStatus; comment: string | null },
  ) =>
    write(
      `/lessons/${pathId(id)}/results/${pathId(studentId)}`,
      org,
      values,
      savedResultGuard,
      'PUT',
    ),
  journal: (
    org: string,
    id: string,
    filters: {
      from?: string;
      to?: string;
      studentId?: string;
      programId?: string;
      resultStatus?: string;
      offset?: number;
    } = {},
    signal?: AbortSignal,
    fresh = false,
  ) => {
    const params = new URLSearchParams();
    if (filters.from) params.set('from', filters.from);
    if (filters.to) params.set('to', filters.to);
    if (filters.studentId) params.set('studentId', filters.studentId);
    if (filters.programId) params.set('programId', filters.programId);
    if (filters.resultStatus) params.set('resultStatus', filters.resultStatus);
    params.set('offset', String(filters.offset ?? 0));
    return get(
      `/groups/${pathId(id)}/journal?${params.toString()}`,
      org,
      pageGuard(journalEntryGuard),
      signal,
      fresh,
    );
  },
  studentCurriculumProgress: (org: string, id: string, signal?: AbortSignal) =>
    get(`/students/${pathId(id)}/curriculum-progress`, org, progressGuard, signal),
  myCurriculumProgress: (org: string, signal?: AbortSignal) =>
    get('/student/curriculum-progress', org, progressGuard, signal),
  student: (org: string, id: string, signal?: AbortSignal) =>
    get(`/students/${pathId(id)}`, org, studentCardGuard, signal),
  studentAttendance: (
    org: string,
    id: string,
    from: string,
    to: string,
    offset = 0,
    signal?: AbortSignal,
  ) =>
    get(
      `/students/${pathId(id)}/attendance?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}&offset=${offset}`,
      org,
      (v): v is Page<StudentAttendanceEntry> & { from: string; to: string } =>
        pageGuard(studentAttendanceGuard)(v) &&
        date((v as { from?: unknown }).from) &&
        date((v as { to?: unknown }).to),
      signal,
    ),
  studentResults: (org: string, id: string, offset = 0, signal?: AbortSignal) =>
    get(
      query(`/students/${pathId(id)}/results`, offset),
      org,
      pageGuard(studentResultEntryGuard),
      signal,
    ),
  studentProgress: (org: string, id: string, from: string, to: string, signal?: AbortSignal) =>
    get(
      `/students/${pathId(id)}/progress?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`,
      org,
      (v): v is StudentProgress => studentProgressGuard(v) && v.from === from && v.to === to,
      signal,
    ),
  inviteStudent: (org: string, id: string) =>
    write(
      `/students/${pathId(id)}/invite`,
      org,
      {},
      (v): v is { id: string; code: string; expiresAt: string } =>
        record(v) && uuid(v.id) && text(v.code) && instant(v.expiresAt),
      'POST',
    ),
  revokeStudentAccount: (org: string, id: string) =>
    write(
      `/students/${pathId(id)}/revoke-account`,
      org,
      {},
      (v): v is { revoked: boolean } => record(v) && v.revoked === true,
      'POST',
    ),
  activityAssignments: (org: string, offset = 0, signal?: AbortSignal, groupId?: string) =>
    get(
      query(
        groupId ? `/activities/assignments?groupId=${pathId(groupId)}` : '/activities/assignments',
        offset,
      ),
      org,
      pageGuard(assignmentGuard),
      signal,
      // Activity owns revocation and can change this list without a write to Education.
      true,
    ),
  assignActivity: (
    org: string,
    code: string,
    values: { groupId?: string; studentId?: string; config?: Record<string, unknown> },
  ) =>
    write(
      `/activities/${encodeURIComponent(code)}/assignments`,
      org,
      values,
      assignmentGuard,
      'POST',
    ),
  groupActivityResults: (
    org: string,
    id: string,
    activity: string,
    offset = 0,
    signal?: AbortSignal,
    filters?: { from?: string; to?: string; studentId?: string },
  ) => {
    const params = new URLSearchParams({ activity, offset: String(offset) });
    if (filters?.from) params.set('from', filters.from);
    if (filters?.to) params.set('to', filters.to);
    if (filters?.studentId) params.set('studentId', filters.studentId);
    return get(
      `/groups/${pathId(id)}/activity-results?${params}`,
      org,
      (v): v is Page<GroupActivityAttempt> & { activity?: string } =>
        pageGuard(groupActivityAttemptGuard)(v) &&
        ((v as { activity?: unknown }).activity === undefined ||
          text((v as { activity?: unknown }).activity)),
      signal,
    );
  },
  createGroup: (org: string, name: string, id?: string) =>
    write('/groups', org, { name, ...(id ? { id } : {}) }, groupGuard),
  updateGroup: (org: string, id: string, name: string) =>
    write(`/groups/${pathId(id)}`, org, { name }, groupGuard, 'PUT'),
  archiveGroup: (org: string, id: string) =>
    write(`/groups/${pathId(id)}/archive`, org, {}, groupGuard),
  setGroupLink: (org: string, id: string, target: string, linked: boolean) =>
    write(
      `/groups/${pathId(id)}/links/${pathId(target)}`,
      org,
      {},
      updated,
      linked ? 'PUT' : 'DELETE',
    ),
  removeGroupStudent: (org: string, groupId: string, studentId: string) =>
    write(`/groups/${pathId(groupId)}/students/${pathId(studentId)}`, org, {}, updated, 'DELETE'),
  transferStudent: (org: string, groupId: string, studentId: string, targetGroupId: string) =>
    write(
      `/groups/${pathId(groupId)}/students/${pathId(studentId)}/transfer`,
      org,
      { groupId: targetGroupId },
      updated,
    ),
  enroll: (org: string, personId: string, groupId: string) =>
    write('/students', org, { personId, groupId }, studentGuard),
  enrollStudent: (org: string, studentId: string, groupId: string) =>
    write('/students', org, { studentId, groupId }, studentGuard),
  createLesson: (
    org: string,
    values: {
      title: string;
      groupId: string;
      startsAt: string;
      endsAt: string;
      location: string;
      curriculumLessonId?: string | null;
    },
  ) => write('/lessons', org, values, lessonGuard),
  updateLesson: (
    org: string,
    id: string,
    values: {
      title: string;
      groupId: string;
      startsAt: string;
      endsAt: string;
      location: string;
      curriculumLessonId?: string | null;
    },
  ) => write(`/lessons/${pathId(id)}`, org, values, lessonGuard, 'PUT'),
  completeLesson: (org: string, id: string) =>
    write(`/lessons/${pathId(id)}/complete`, org, {}, lessonGuard),
  cancelLesson: (org: string, id: string) =>
    write(`/lessons/${pathId(id)}/cancel`, org, {}, lessonGuard),
  createEvent: (
    org: string,
    values: {
      title: string;
      kind: string;
      startsAt: string;
      endsAt: string;
      location?: string;
      noteText?: string;
    },
  ) => write('/events', org, values, eventGuard),
  moveNote: (org: string, id: string, previousStartsAt: string, startsAt: string) =>
    write(`/events/${pathId(id)}/time`, org, { previousStartsAt, startsAt }, eventGuard, 'PUT'),
  attendance: (org: string, lessonId: string, studentId: string, status: string) =>
    write(
      `/lessons/${pathId(lessonId)}/participants/${pathId(studentId)}`,
      org,
      { status },
      updated,
      'PUT',
    ),
  saveProfile: (org: string, displayName: string | null, avatarFileId: string | null) =>
    write('/profile', org, { displayName, avatarFileId }, headerGuard, 'PUT'),
  upload: async (org: string, file: File, lessonId?: string, avatar = false): Promise<Material> => {
    try {
      const value = await educationUpload(org, '/education/file-transfers', file, {
        ...(lessonId ? { lessonId } : {}),
        avatar,
      });
      if (!materialGuard(value)) throw new ApiResponseError('/education/file-transfers');
      return value;
    } finally {
      invalidateEducationCache(educationTags('/files'));
    }
  },
  deleteFile: (org: string, id: string) =>
    write(`/files/${pathId(id)}`, org, {}, deleted, 'DELETE'),
  download: (org: string, id: string, signal?: AbortSignal) =>
    educationDownload(org, `/education/files/${pathId(id)}/transfer`, signal),
  previewSource: (org: string, file: Material) =>
    educationPreviewSource(org, `/education/files/${pathId(file.id)}/transfer`, file.sizeBytes),
};
