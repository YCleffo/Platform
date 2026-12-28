import { mount } from '@vue/test-utils';
import { i18n } from '@/shared/i18n';
import AppTimeSeries from '@/shared/ui/data/AppTimeSeries.vue';
import ActivityProgressPanel from '../ActivityProgressPanel.vue';
import { actT } from '@/modules/activity/activityI18n';
import { describe, expect, it } from 'vitest';
import type { PortalLesson } from '../educationTypes';
import type { Achievement, ActivityProgress } from '../activityTypes';
import { learningEvents } from './learningEvents';

const date = '2026-09-01';
const at = '2026-08-31T19:01:00Z';
const lesson: PortalLesson = {
  id: '1',
  groupId: 'a',
  groupName: 'Group A',
  title: 'Reading',
  location: 'Online',
  startsAt: '2026-08-31T18:30:00Z',
  endsAt: at,
  status: 'completed',
  attendance: 'present',
  resultStatus: 'mastered',
  resultComment: 'Teacher note',
};
const award: Achievement = {
  code: 'speed',
  name: 'Speed',
  description: 'Typing at speed',
  ruleVersion: 1,
  unlockedAt: at,
  sourceType: null,
  sourceId: null,
  progress: { current: 1, target: 1 },
};
const base = {
  timezone: 'Asia/Yekaterinburg',
  range: { from: date, to: date },
  lessons: [],
  homework: [],
  progress: null,
  homeworkLink: () => '/parent/homework?child=a',
};
const t = (key: string, args?: Record<string, string | number>) =>
  key + ' ' + Object.values(args ?? {}).join(' ');

describe('Learning calendar', () => {
  it('uses the local school day, includes an overlapping lesson, and treats midnight as an exclusive end', () => {
    const { items } = learningEvents(
      {
        ...base,
        lessons: [
          lesson,
          { ...lesson, id: '2', endsAt: '2026-08-31T19:00:00Z' },
          {
            ...lesson,
            id: '3',
            status: 'scheduled',
            resultComment: 'Unpublished',
            summary: 'Draft',
          },
          {
            ...lesson,
            id: '4',
            attendance: 'absent',
            resultStatus: 'pending',
            resultComment: null,
          },
        ],
      },
      t,
    );
    expect(items.map((i) => i.id)).toEqual(['lesson-1', 'lesson-3', 'lesson-4']);
    expect(items[0]?.detail).toContain('Teacher note');
    expect(items[0]?.label).toContain('education.present');
    expect(items[0]?.to).toBeUndefined();
    expect(items[1]?.detail).not.toMatch(/Draft|Unpublished|mastered/);
    expect(items[2]?.label).toContain('education.absentStatus');
  });

  it('does not infer student links from a parent task or omit a review without a deadline', () => {
    const task = {
      id: 'task',
      title: 'Write',
      dueAt: null,
      status: 'PUBLISHED',
      submissionState: 'REVIEWED',
      review: { comment: 'Good work', createdAt: at, decision: 'accepted', resultStatus: null },
    };
    const { items } = learningEvents({ ...base, homework: [task] }, t);
    expect(items).toHaveLength(1);
    expect(items[0]?.to).toBe('/parent/homework?child=a');
    expect(items[0]?.detail).toContain('Good work');
    for (const status of ['CLOSED', 'ARCHIVED']) {
      const archived = learningEvents({ ...base, homework: [{ ...task, status, dueAt: at }] }, t);
      expect(archived.items.map((item) => item.id)).toEqual(['review-task']);
    }
    const student = learningEvents(
      {
        ...base,
        homework: [{ ...task, review: null, dueAt: at }],
        homeworkLink: (id) => '/student/homework/' + id,
      },
      t,
    );
    expect(student.items).toEqual([
      expect.objectContaining({ id: 'homework-task', to: '/student/homework/task' }),
    ]);
  });

  it('retains accuracy but excludes a personal estimate from speed history and calendar metrics', () => {
    const history = [
      {
        attemptId: 'a',
        createdAt: at,
        language: 'en' as const,
        accuracy: 95,
        errors: 1,
        wpm: 0,
        speedMeasured: true,
      },
      {
        attemptId: 'b',
        createdAt: at,
        language: 'en' as const,
        accuracy: 100,
        errors: 0,
        wpm: 120,
        speedMeasured: false,
      },
    ];
    const progress: ActivityProgress = {
      typing: { attempts: 2, bestWpm: 0, averageAccuracy: 97.5, history },
      logic: { attempts: 0, bestScore: null, history: [] },
      achievements: [],
      completedAssignments: 0,
    };
    const result = learningEvents({ ...base, progress }, t);
    const detail = result.items.find((item) => item.id === 'typing-b')?.detail;
    expect(detail).toContain(actT('typingSpeedUnconfirmed'));
    expect(detail).not.toContain('120');
    const wrapper = mount(ActivityProgressPanel, {
      props: { progress },
      global: { plugins: [i18n] },
    });
    try {
      const [speed, accuracy] = wrapper.findAllComponents(AppTimeSeries);
      expect(speed!.props('entries')).toEqual([{ id: 'a', at, value: 0 }]);
      expect(accuracy!.props('entries')).toHaveLength(2);
    } finally {
      wrapper.unmount();
    }
  });

  it('counts only unlocked awards and displays zero-valued speed, accuracy and score in the selected period', () => {
    const entry = {
      attemptId: 'a',
      createdAt: at,
      language: 'en' as const,
      accuracy: 0,
      errors: 2,
    };
    const progress: ActivityProgress = {
      typing: { attempts: 1, bestWpm: 0, averageAccuracy: 0, history: [{ ...entry, wpm: 0 }] },
      logic: { attempts: 1, bestScore: 0, history: [{ ...entry, score: 0 }] },
      achievements: [
        award,
        { ...award, code: 'locked', unlockedAt: null },
        { ...award, code: 'older', unlockedAt: '2026-08-30T12:00:00Z' },
      ],
      completedAssignments: 0,
    };
    const result = learningEvents({ ...base, progress }, t);
    expect(result.awardCount).toBe(1);
    expect(result.items.map((item) => item.id)).toEqual(['typing-a', 'logic-a', 'award-speed']);
    expect(result.items[0]?.detail).toContain(`0 ${actT('typingWpm')}`);
    expect(result.items[0]?.detail).toContain('education.calendarAccuracy 0');
    expect(result.items[1]?.detail).toContain(`0 ${actT('score')}`);
  });
});
