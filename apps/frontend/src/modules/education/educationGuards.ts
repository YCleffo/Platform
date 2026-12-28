import { isTimeZone } from '@/shared/formatting/calendar';
import {
  isUuid as uuid,
  isRecord as record,
  isString as text,
  isNumber as number,
  isNullableString as nullableText,
} from '@/shared/api/guards';
import type {
  EducationContext,
  Header,
  Group,
  Student,
  PersonChoice,
  LessonInfo,
  PortalLesson,
  Lesson,
  CalendarEvent,
  TimelineItem,
  Schedule,
  Participant,
  ResultStatus,
  LessonReport,
  LessonResultEntry,
  LessonResults,
  JournalStudentResult,
  JournalEntry,
  StudentGroup,
  StudentGuardian,
  StudentCard,
  StudentAttendanceEntry,
  StudentResultEntry,
  StudentProgress,
  SavedLessonResult,
  ActivityAssignment,
  GroupActivityAttempt,
  Material,
  Page,
  CurriculumLesson,
  CurriculumModule,
  EducationProgram,
  GroupProgram,
  TeacherAssignments,
  ProgramProgress,
} from './educationTypes';
export type Guard<T> = (value: unknown) => value is T;
export const integer = (value: unknown): value is number =>
  typeof value === 'number' && Number.isSafeInteger(value) && value >= 0;
export const instant = (value: unknown): value is string =>
  text(value) && Number.isFinite(Date.parse(value)) && value.includes('T');
export const date = (value: unknown): value is string =>
  text(value) &&
  /^\d{4}-\d{2}-\d{2}$/.test(value) &&
  Number.isFinite(Date.parse(`${value}T12:00:00Z`)) &&
  new Date(`${value}T12:00:00Z`).toISOString().slice(0, 10) === value;
const locale = (value: unknown): value is string => {
  if (!text(value) || !value) return false;
  try {
    return Intl.getCanonicalLocales(value).length === 1;
  } catch {
    return false;
  }
};
const nullableUuid = (value: unknown): value is string | null => value === null || uuid(value);
export const nullableInstant = (value: unknown): value is string | null =>
  value === null || instant(value);
export const named = (value: unknown): value is PersonChoice =>
  record(value) && uuid(value.id) && text(value.name);
const curriculumLessonGuard: Guard<CurriculumLesson> = (v): v is CurriculumLesson =>
  record(v) &&
  integer(v.version) &&
  v.version > 0 &&
  uuid(v.id) &&
  text(v.title) &&
  text(v.description) &&
  integer(v.position) &&
  nullableInstant(v.archivedAt);
const curriculumModuleGuard: Guard<CurriculumModule> = (v): v is CurriculumModule =>
  record(v) &&
  integer(v.version) &&
  v.version > 0 &&
  uuid(v.id) &&
  text(v.name) &&
  text(v.description) &&
  integer(v.position) &&
  nullableInstant(v.archivedAt) &&
  Array.isArray(v.lessons) &&
  v.lessons.every(curriculumLessonGuard);
export const programGuard: Guard<EducationProgram> = (v): v is EducationProgram =>
  record(v) &&
  integer(v.version) &&
  v.version > 0 &&
  uuid(v.id) &&
  text(v.name) &&
  text(v.description) &&
  nullableInstant(v.archivedAt) &&
  (v.modules === undefined || (Array.isArray(v.modules) && v.modules.every(curriculumModuleGuard)));
export const groupProgramGuard: Guard<GroupProgram> = (v): v is GroupProgram =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.programId) &&
  text(v.name) &&
  instant(v.assignedAt) &&
  nullableInstant(v.endedAt) &&
  Array.isArray(v.modules) &&
  v.modules.every(curriculumModuleGuard);
export const progressGuard: Guard<{ programs: ProgramProgress[] }> = (
  v,
): v is { programs: ProgramProgress[] } =>
  record(v) &&
  Array.isArray(v.programs) &&
  v.programs.every(
    (p) =>
      record(p) &&
      uuid(p.assignmentId) &&
      uuid(p.programId) &&
      text(p.name) &&
      integer(p.totalLessons) &&
      integer(p.completedLessons) &&
      number(p.percent) &&
      p.percent >= 0 &&
      p.percent <= 100 &&
      Array.isArray(p.modules) &&
      p.modules.every(
        (m) =>
          record(m) &&
          text(m.name) &&
          integer(m.totalLessons) &&
          integer(m.completedLessons) &&
          number(m.percent),
      ),
  );
export const teacherGuard: Guard<TeacherAssignments> = (v): v is TeacherAssignments =>
  record(v) &&
  uuid(v.ownerAccountId) &&
  typeof v.canAssign === 'boolean' &&
  Array.isArray(v.items) &&
  v.items.every(
    (x) =>
      record(x) &&
      uuid(x.accountId) &&
      uuid(x.personId) &&
      text(x.name) &&
      typeof x.assigned === 'boolean',
  );
export const contextGuard: Guard<EducationContext> = (v): v is EducationContext =>
  record(v) &&
  Array.isArray(v.organizations) &&
  v.organizations.every(named) &&
  uuid(v.personId) &&
  nullableText(v.displayName) &&
  locale(v.locale) &&
  isTimeZone(v.timezone);
export const headerGuard: Guard<Header> = (v): v is Header =>
  record(v) &&
  nullableText(v.displayName) &&
  nullableUuid(v.avatarFileId) &&
  uuid(v.personId) &&
  date(v.date) &&
  instant(v.now) &&
  ['night', 'morning', 'afternoon', 'evening'].includes(String(v.greeting)) &&
  locale(v.locale) &&
  isTimeZone(v.timezone) &&
  (v.unreadCount === undefined || integer(v.unreadCount));
export const groupGuard: Guard<Group> = (v): v is Group =>
  named(v) &&
  (!('studentCount' in v) || integer(v.studentCount)) &&
  (!('archivedAt' in v) || nullableInstant(v.archivedAt));
export const studentGuard: Guard<Student> = (v): v is Student =>
  record(v) && uuid(v.id) && uuid(v.personId) && (v.name === undefined || text(v.name));
function hasLessonInfo(v: unknown, timestamp: Guard<string>): v is LessonInfo {
  return (
    record(v) &&
    uuid(v.id) &&
    uuid(v.groupId) &&
    text(v.groupName) &&
    text(v.title) &&
    timestamp(v.startsAt) &&
    timestamp(v.endsAt) &&
    text(v.location) &&
    ['scheduled', 'completed', 'cancelled'].includes(String(v.status))
  );
}

export const portalLessonGuard = (v: unknown, timestamp: Guard<string>): v is PortalLesson =>
  hasLessonInfo(v, timestamp) &&
  (!('attendance' in v) || ['pending', 'present', 'absent'].includes(String(v.attendance))) &&
  (!('resultStatus' in v) || resultStatusGuard(v.resultStatus)) &&
  (!('resultComment' in v) || nullableText(v.resultComment)) &&
  (!('topic' in v) || nullableText(v.topic)) &&
  (!('summary' in v) || nullableText(v.summary));

export const lessonGuard: Guard<Lesson> = (v): v is Lesson =>
  hasLessonInfo(v, instant) &&
  'studentCount' in v &&
  integer(v.studentCount) &&
  (!('completedAt' in v) || nullableInstant(v.completedAt)) &&
  (!('cancelledAt' in v) || nullableInstant(v.cancelledAt)) &&
  (!('curriculumLessonId' in v) || v.curriculumLessonId === null || uuid(v.curriculumLessonId)) &&
  (!('curriculumSnapshot' in v) || v.curriculumSnapshot === null || record(v.curriculumSnapshot));
export const eventGuard: Guard<CalendarEvent> = (v): v is CalendarEvent =>
  record(v) &&
  uuid(v.id) &&
  text(v.title) &&
  ['meeting', 'birthday', 'other', 'note'].includes(String(v.kind)) &&
  (v.kind === 'note' ? text(v.noteText) : v.noteText === undefined || v.noteText === '') &&
  instant(v.startsAt) &&
  instant(v.endsAt) &&
  text(v.location);
export const timelineGuard: Guard<TimelineItem> = (v): v is TimelineItem =>
  (record(v) && v.kind === 'lesson' && lessonGuard(v)) || eventGuard(v);
export const scheduleGuard: Guard<Schedule> = (v): v is Schedule =>
  record(v) &&
  date(v.from) &&
  date(v.to) &&
  isTimeZone(v.timezone) &&
  Array.isArray(v.lessons) &&
  v.lessons.every(lessonGuard) &&
  Array.isArray(v.events) &&
  v.events.every(eventGuard);
export const materialGuard: Guard<Material> = (v): v is Material =>
  record(v) &&
  uuid(v.id) &&
  text(v.name) &&
  ['application/pdf', 'text/plain', 'image/png', 'image/jpeg', 'image/webp'].includes(
    String(v.mime),
  ) &&
  integer(v.sizeBytes) &&
  v.sizeBytes > 0 &&
  v.sizeBytes <= 10485760 &&
  (!('lessonStatus' in v) ||
    v.lessonStatus === null ||
    ['scheduled', 'completed', 'cancelled'].includes(String(v.lessonStatus)));
export const participantGuard: Guard<Participant> = (v): v is Participant =>
  named(v) &&
  record(v) &&
  uuid(v.personId) &&
  ['pending', 'present', 'absent'].includes(String(v.status));
const resultStatusGuard: Guard<ResultStatus> = (v): v is ResultStatus =>
  ['pending', 'mastered', 'developing', 'needs_support'].includes(String(v));
export const lessonReportGuard: Guard<LessonReport> = (v): v is LessonReport =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.lessonId) &&
  text(v.topic) &&
  text(v.summary) &&
  nullableText(v.teacherComment) &&
  instant(v.updatedAt);
const lessonResultEntryGuard: Guard<LessonResultEntry> = (v): v is LessonResultEntry =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.personId) &&
  text(v.name) &&
  resultStatusGuard(v.status) &&
  nullableText(v.comment) &&
  (v.updatedAt === undefined || nullableInstant(v.updatedAt));
export const lessonResultsGuard: Guard<LessonResults> = (v): v is LessonResults =>
  record(v) &&
  (v.report === null || lessonReportGuard(v.report)) &&
  Array.isArray(v.items) &&
  v.items.every(lessonResultEntryGuard);
const journalStudentResultGuard: Guard<JournalStudentResult> = (v): v is JournalStudentResult =>
  record(v) &&
  uuid(v.studentId) &&
  text(v.name) &&
  resultStatusGuard(v.status) &&
  (v.attendance === undefined ||
    v.attendance === 'pending' ||
    v.attendance === 'present' ||
    v.attendance === 'absent') &&
  nullableText(v.comment);
export const journalEntryGuard: Guard<JournalEntry> = (v): v is JournalEntry =>
  record(v) &&
  lessonGuard(v) &&
  (v.report === null || lessonReportGuard(v.report)) &&
  Array.isArray(v.results) &&
  v.results.every(journalStudentResultGuard);
const studentGroupGuard: Guard<StudentGroup> = (v): v is StudentGroup =>
  record(v) && uuid(v.id) && text(v.name) && nullableInstant(v.archivedAt);
const guardianGuard: Guard<StudentGuardian> = (v): v is StudentGuardian =>
  record(v) &&
  uuid(v.personId) &&
  text(v.name) &&
  ['mother', 'father', 'guardian'].includes(String(v.relationship)) &&
  Array.isArray(v.contacts) &&
  v.contacts.every((c) => record(c) && text(c.type) && text(c.value) && nullableText(c.label));
export const studentCardGuard: Guard<StudentCard> = (v): v is StudentCard =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.personId) &&
  text(v.name) &&
  instant(v.createdAt) &&
  Array.isArray(v.groups) &&
  v.groups.every(studentGroupGuard) &&
  (v.guardians === undefined || (Array.isArray(v.guardians) && v.guardians.every(guardianGuard))) &&
  (v.account === undefined ||
    v.account === null ||
    (record(v.account) &&
      uuid(v.account.accountId) &&
      instant(v.account.activatedAt) &&
      nullableInstant(v.account.revokedAt)));
export const assignmentGuard: Guard<ActivityAssignment> = (v): v is ActivityAssignment =>
  record(v) &&
  (v.canRevoke === undefined || typeof v.canRevoke === 'boolean') &&
  uuid(v.id) &&
  uuid(v.activityId) &&
  text(v.activityCode) &&
  text(v.activityName) &&
  (v.groupId === null || uuid(v.groupId)) &&
  (v.groupName === null || text(v.groupName)) &&
  (v.studentId === null || uuid(v.studentId)) &&
  (v.studentPersonId === null || uuid(v.studentPersonId)) &&
  (v.studentName === undefined || text(v.studentName)) &&
  record(v.config) &&
  nullableInstant(v.opensAt) &&
  nullableInstant(v.dueAt) &&
  (v.completion === null || record(v.completion)) &&
  instant(v.createdAt);
export const groupActivityAttemptGuard: Guard<GroupActivityAttempt> = (
  v,
): v is GroupActivityAttempt =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.studentId) &&
  uuid(v.personId) &&
  (v.name === undefined || text(v.name)) &&
  ['running', 'finished', 'expired', 'failed', 'revoked'].includes(String(v.status)) &&
  (v.revokedAt === undefined || nullableInstant(v.revokedAt)) &&
  (v.passed === undefined || v.passed === null || typeof v.passed === 'boolean') &&
  text(v.source) &&
  instant(v.startedAt) &&
  nullableInstant(v.finishedAt) &&
  (v.wpm === undefined || v.wpm === null || number(v.wpm)) &&
  (v.accuracy === undefined || v.accuracy === null || number(v.accuracy));
export const studentAttendanceGuard: Guard<StudentAttendanceEntry> = (
  v,
): v is StudentAttendanceEntry =>
  record(v) &&
  uuid(v.lessonId) &&
  (v.groupId === undefined || uuid(v.groupId)) &&
  (v.groupName === undefined || text(v.groupName)) &&
  text(v.title) &&
  instant(v.startsAt) &&
  ['scheduled', 'completed', 'cancelled'].includes(String(v.status)) &&
  ['pending', 'present', 'absent'].includes(String(v.attendance));
export const studentResultEntryGuard: Guard<StudentResultEntry> = (v): v is StudentResultEntry =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.lessonId) &&
  (v.groupId === undefined || uuid(v.groupId)) &&
  (v.groupName === undefined || text(v.groupName)) &&
  text(v.lessonTitle) &&
  instant(v.startsAt) &&
  resultStatusGuard(v.status) &&
  nullableText(v.comment) &&
  instant(v.updatedAt);
export const studentProgressGuard: Guard<StudentProgress> = (v): v is StudentProgress =>
  record(v) &&
  date(v.from) &&
  date(v.to) &&
  record(v.attendance) &&
  integer(v.attendance.present) &&
  integer(v.attendance.absent) &&
  record(v.results) &&
  integer(v.results.mastered) &&
  integer(v.results.developing) &&
  integer(v.results.needs_support);
export const savedResultGuard: Guard<SavedLessonResult> = (v): v is SavedLessonResult =>
  record(v) &&
  uuid(v.id) &&
  uuid(v.lessonId) &&
  uuid(v.studentId) &&
  resultStatusGuard(v.status) &&
  nullableText(v.comment) &&
  instant(v.updatedAt);
export function pageGuard<T>(guard: Guard<T>): Guard<Page<T>> {
  return (v): v is Page<T> =>
    record(v) &&
    Array.isArray(v.items) &&
    v.items.length <= 50 &&
    v.items.every(guard) &&
    v.limit === 50 &&
    integer(v.offset) &&
    (v.nextOffset === null || (integer(v.nextOffset) && v.nextOffset === v.offset + 50));
}
