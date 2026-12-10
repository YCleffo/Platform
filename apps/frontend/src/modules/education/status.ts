import type { Lesson } from './api';

export type LessonDisplayStatus = 'scheduled' | 'completed' | 'cancelled' | 'now';

export function lessonDisplayStatus(lesson: Lesson, now: string | number): LessonDisplayStatus {
  if (lesson.status !== 'scheduled') return lesson.status;
  const moment = typeof now === 'number' ? now : Date.parse(now);
  return Date.parse(lesson.startsAt) <= moment && Date.parse(lesson.endsAt) > moment
    ? 'now'
    : 'scheduled';
}

export function lessonStarted(lesson: Lesson, now: string | number): boolean {
  return Date.parse(lesson.startsAt) <= (typeof now === 'number' ? now : Date.parse(now));
}

export type EducationBadgeVariant =
  'neutral' | 'primary' | 'success' | 'warning' | 'danger' | 'info';

export function educationStatusVariant(status: string | null | undefined): EducationBadgeVariant {
  switch (status) {
    case 'completed':
    case 'mastered':
    case 'present':
    case 'passed':
    case 'graded':
    case 'returned':
      return 'success';
    case 'now':
    case 'submitted':
    case 'in_progress':
      return 'info';
    case 'cancelled':
    case 'needs_support':
    case 'absent':
    case 'archived':
    case 'unread':
    case 'draft':
      return 'neutral';
    case 'error':
    case 'failed':
    case 'expired':
      return 'danger';
    case 'preparing':
    case 'syncing':
    case 'reserved':
    case 'warning':
      return 'warning';
    case 'scheduled':
    case 'pending':
    case 'assigned':
    case 'active':
      return 'primary';
    default:
      return 'neutral';
  }
}
