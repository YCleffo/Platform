export interface EducationContext {
  organizations: {
    id: string;
    name: string;
    teacher?: boolean;
    student?: boolean;
    parent?: boolean;
  }[];
  personId: string;
  displayName: string | null;
  locale: string;
  timezone: string;
}
export interface Header {
  displayName: string | null;
  avatarFileId: string | null;
  personId: string;
  date: string;
  now: string;
  greeting: 'night' | 'morning' | 'afternoon' | 'evening';
  locale: string;
  timezone: string;
  unreadCount?: number;
}
export interface Group {
  id: string;
  name: string;
  studentCount?: number;
  archivedAt?: string | null;
}

export interface GroupFilters {
  activeOnly?: boolean;
  q?: string;
  id?: string;
  excludeId?: string;
  sameOwnerAs?: string;
  studentId?: string;
}
export interface Student {
  id: string;
  personId: string;
  name?: string;
  createdAt?: string;
}
export interface PersonChoice {
  id: string;
  name: string;
  personId?: string;
}
export interface LessonInfo {
  id: string;
  groupId: string;
  groupName: string;
  title: string;
  startsAt: string;
  endsAt: string;
  location: string;
  status: 'scheduled' | 'completed' | 'cancelled';
}

export interface PortalLesson extends LessonInfo {
  attendance?: Participant['status'];
  resultStatus?: ResultStatus;
  resultComment?: string | null;
  topic?: string | null;
  summary?: string | null;
}

export interface Lesson extends LessonInfo {
  curriculumLessonId?: string | null;
  curriculumSnapshot?: Record<string, unknown> | null;
  studentCount: number;
  completedAt?: string | null;
  cancelledAt?: string | null;
}
export interface CalendarEvent {
  id: string;
  title: string;
  kind: 'meeting' | 'birthday' | 'other' | 'note';
  noteText?: string;
  startsAt: string;
  endsAt: string;
  location: string;
}
export type TimelineItem = (Lesson & { kind: 'lesson' }) | CalendarEvent;
export interface Schedule {
  from: string;
  to: string;
  timezone: string;
  lessons: Lesson[];
  events: CalendarEvent[];
}
export interface Participant {
  id: string;
  personId: string;
  name: string;
  status: 'pending' | 'present' | 'absent';
}

export interface AttendanceColumn {
  lesson: Lesson;
  people: Participant[];
}
export type ResultStatus = 'pending' | 'mastered' | 'developing' | 'needs_support';
export interface LessonReport {
  id: string;
  lessonId: string;
  topic: string;
  summary: string;
  teacherComment: string | null;
  updatedAt: string;
}
export interface LessonResultEntry {
  id: string;
  personId: string;
  name: string;
  status: ResultStatus;
  comment: string | null;
  updatedAt?: string | null;
}
export interface LessonResults {
  report: LessonReport | null;
  items: LessonResultEntry[];
}
export interface JournalStudentResult {
  studentId: string;
  name: string;
  status: ResultStatus;
  attendance?: Participant['status'];
  comment: string | null;
}
export interface JournalHomeworkResult {
  assignmentId: string;
  submissionId: string;
  studentId: string;
  title: string;
  name: string;
  resultStatus: Extract<ResultStatus, 'mastered' | 'developing' | 'needs_support'> | null;
  comment: string | null;
  reviewedAt: string;
}
export interface JournalEntry extends Lesson {
  report: LessonReport | null;
  results: JournalStudentResult[];
  homeworkResults?: JournalHomeworkResult[];
}
export interface StudentGroup {
  id: string;
  name: string;
  archivedAt: string | null;
}
export interface StudentGuardian {
  personId: string;
  name: string;
  relationship: 'mother' | 'father' | 'guardian';
  contacts: { type: string; value: string; label: string | null }[];
}
export interface StudentCard {
  id: string;
  personId: string;
  name: string;
  createdAt: string;
  groups: StudentGroup[];
  account?: StudentAccount | null;
  guardians?: StudentGuardian[];
}
export interface StudentAttendanceEntry {
  lessonId: string;
  groupId?: string;
  groupName?: string;
  title: string;
  startsAt: string;
  status: Lesson['status'];
  attendance: 'pending' | 'present' | 'absent';
}
export interface StudentResultEntry {
  id: string;
  lessonId: string;
  groupId?: string;
  groupName?: string;
  lessonTitle: string;
  startsAt: string;
  status: ResultStatus;
  comment: string | null;
  updatedAt: string;
}
export interface StudentProgress {
  from: string;
  to: string;
  attendance: { present: number; absent: number };
  results: { mastered: number; developing: number; needs_support: number };
}
export interface SavedLessonResult {
  id: string;
  lessonId: string;
  studentId: string;
  status: ResultStatus;
  comment: string | null;
  updatedAt: string;
}
export interface StudentAccount {
  accountId: string;
  activatedAt: string;
  revokedAt: string | null;
}
export interface ActivityAssignment {
  canRevoke?: boolean;
  id: string;
  activityId: string;
  activityCode: string;
  activityName: string;
  groupId: string | null;
  groupName: string | null;
  studentId: string | null;
  studentPersonId: string | null;
  studentName?: string;
  config: Record<string, unknown>;
  opensAt: string | null;
  dueAt: string | null;
  completion: Record<string, unknown> | null;
  createdAt: string;
}
export interface GroupActivityAttempt {
  id: string;
  studentId: string;
  personId: string;
  name?: string;
  status: 'running' | 'finished' | 'expired' | 'failed' | 'revoked';
  source: string;
  startedAt: string;
  finishedAt: string | null;
  revokedAt?: string | null;
  passed?: boolean | null;
  durationSeconds?: number | null;
  language?: string | null;
  keystrokes?: number | null;
  correctChars?: number | null;
  errors?: number | null;
  wpm?: number | null;
  accuracy?: number | null;
  score?: number | null;
  correctAnswers?: number | null;
  totalRounds?: number | null;
}
export interface Material {
  id: string;
  name: string;
  mime: string;
  sizeBytes: number;
  lessonId?: string | null;
  lessonStatus?: Lesson['status'] | null;
  createdAt?: string;
}
export interface Attention {
  date: string;
  items: { id: string; title: string; absentCount: number }[];
}
export interface Page<T> {
  items: T[];
  limit: number;
  offset: number;
  nextOffset: number | null;
}

export interface CurriculumLesson {
  id: string;
  version: number;
  title: string;
  description: string;
  position: number;
  archivedAt: string | null;
}
export interface CurriculumModule {
  id: string;
  version: number;
  name: string;
  description: string;
  position: number;
  archivedAt: string | null;
  lessons: CurriculumLesson[];
}
export interface EducationProgram {
  id: string;
  version: number;
  name: string;
  description: string;
  archivedAt: string | null;
  modules?: CurriculumModule[];
}
export interface GroupProgram {
  id: string;
  programId: string;
  name: string;
  assignedAt: string;
  endedAt: string | null;
  modules: CurriculumModule[];
}
export interface TeacherAssignments {
  ownerAccountId: string;
  canAssign: boolean;
  items: { accountId: string; personId: string; name: string; assigned: boolean }[];
}
export interface ProgramProgress {
  assignmentId: string;
  programId: string;
  name: string;
  totalLessons: number;
  completedLessons: number;
  percent: number;
  modules: {
    id?: string;
    name: string;
    totalLessons: number;
    completedLessons: number;
    percent: number;
  }[];
}
