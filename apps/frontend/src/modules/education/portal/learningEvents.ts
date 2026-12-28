import { achievementText } from '../i18n';
import { actT, activityCount } from '@/modules/activity/activityI18n';
import type { RouteLocationRaw } from 'vue-router';
import { calendarEventDays, type AppCalendarItem } from '@/shared/ui/calendar/calendarModel';
import { zonedDay } from '@/shared/formatting/calendar';
import type { ActivityProgress } from '../activityTypes';
import type { ParentHomework } from '../parent/api';
import type { PortalLesson } from '../educationTypes';
import { resultStatusKey } from '../journal';

type HomeworkDeadline = Pick<
  ParentHomework,
  'id' | 'title' | 'dueAt' | 'submissionState' | 'status'
> &
  Partial<Pick<ParentHomework, 'review'>>;
interface LearningSources {
  lessons: readonly PortalLesson[];
  homework: readonly HomeworkDeadline[];
  progress: ActivityProgress | null;
  timezone: string;
  range: { from: string; to: string };
  homeworkLink: (id: string) => RouteLocationRaw;
  lessonLink?: (id: string) => RouteLocationRaw;
}
type Translate = (key: string, params?: Record<string, string | number>) => string;

export function learningEvents(source: LearningSources, t: Translate) {
  const items: AppCalendarItem[] = [];
  let awardCount = 0;
  function include(at: string): boolean {
    const day = zonedDay(at, source.timezone);
    return source.range.from <= day && day <= source.range.to;
  }
  for (const lesson of source.lessons) {
    const days = calendarEventDays(lesson, source.timezone);
    if (!days || days.first > source.range.to || days.last < source.range.from) continue;
    const completed = lesson.status === 'completed';
    const attendance =
      completed && lesson.attendance && lesson.attendance !== 'pending'
        ? t(`education.${lesson.attendance === 'absent' ? 'absentStatus' : lesson.attendance}`)
        : t(`education.${lesson.status}`);
    const result =
      completed && lesson.resultStatus && lesson.resultStatus !== 'pending'
        ? t(`education.${resultStatusKey(lesson.resultStatus)}`)
        : '';
    items.push({
      id: 'lesson-' + lesson.id,
      title: lesson.title,
      startsAt: lesson.startsAt,
      endsAt: lesson.endsAt,
      label: attendance,
      location: lesson.location,
      to: source.lessonLink?.(lesson.id),
      tone:
        lesson.status === 'cancelled' || (completed && lesson.attendance === 'absent')
          ? 'muted'
          : completed
            ? 'success'
            : 'accent',
      detail: [
        lesson.groupName,
        completed && lesson.topic,
        completed && lesson.summary,
        result,
        completed &&
          lesson.resultComment &&
          t('education.calendarTeacherNote', { comment: lesson.resultComment }),
      ]
        .filter(Boolean)
        .join(' · '),
    });
  }
  for (const task of source.homework) {
    const to = source.homeworkLink(task.id);
    if (task.status === 'PUBLISHED' && task.dueAt && include(task.dueAt)) {
      items.push({
        id: 'homework-' + task.id,
        title: task.title,
        startsAt: task.dueAt,
        endsAt: task.dueAt,
        to,
        tone: 'neutral',
        label: t('education.homeworkDue'),
        detail: t(`education.homework${task.submissionState}`),
      });
    }
    if (task.review?.comment && include(task.review.createdAt)) {
      items.push({
        id: 'review-' + task.id,
        title: task.title,
        startsAt: task.review.createdAt,
        endsAt: task.review.createdAt,
        to,
        label: t('education.homework'),
        detail: t('education.calendarTeacherNote', { comment: task.review.comment }),
      });
    }
  }
  const progress = source.progress;
  if (progress) {
    for (const activity of ['typing', 'logic', 'assessments'] as const) {
      for (const entry of progress[activity]?.history ?? []) {
        if (!include(entry.createdAt)) continue;
        const title =
          activity === 'typing' ? 'typingType' : activity === 'logic' ? 'logicType' : 'assessments';
        items.push({
          id: activity + '-' + entry.attemptId,
          title: entry.title || t(`education.${title}`),
          startsAt: entry.createdAt,
          endsAt: entry.createdAt,
          label: t('education.results'),
          detail: [
            entry.speedMeasured === false
              ? actT('typingSpeedUnconfirmed')
              : entry.wpm != null && `${entry.wpm} ${actT('typingWpm')}`,
            entry.score != null && activityCount('points', entry.score),
            entry.accuracy != null && t('education.calendarAccuracy', { value: entry.accuracy }),
          ]
            .filter(Boolean)
            .join(' · '),
        });
      }
    }
    for (const award of progress.achievements) {
      if (!award.unlockedAt || !include(award.unlockedAt)) continue;
      awardCount++;
      items.push({
        id: 'award-' + award.code,
        title: achievementText(award),
        startsAt: award.unlockedAt,
        endsAt: award.unlockedAt,
        label: t('education.achievements'),
        tone: 'success',
        detail: achievementText(award, 'description'),
      });
    }
  }
  return { items, awardCount };
}
