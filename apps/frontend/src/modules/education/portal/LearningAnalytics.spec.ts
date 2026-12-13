import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { ref } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import { i18n } from '@/shared/i18n';
import EducationLessonList from '../EducationLessonList.vue';
import LearningAnalytics from './LearningAnalytics.vue';
import type { AttendanceTotals, ParentHomework } from '../parent/api';
import type { PortalLesson } from '../educationTypes';
import { educationRoutes } from '../routes';

vi.mock('../i18n', () => ({
  useEducationI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) => {
      if (params?.count !== undefined) return `${key}:${params.count}`;
      return key;
    },
    locale: ref('ru'),
  }),
}));

describe('LearningAnalytics', () => {
  it('calculates attendance percentage correctly and renders progress bar', () => {
    const attendance: AttendanceTotals = {
      present: 18,
      absent: 2,
      pending: 4,
      total: 24,
    };

    const wrapper = mount(LearningAnalytics, {
      props: { attendance },
    });

    expect(wrapper.find('.learning-analytics__score-pill').text()).toBe('90\u00a0%');
    expect(wrapper.text()).toContain('education.present: 18');
    expect(wrapper.text()).toContain('education.absentStatus: 2');
    expect(wrapper.text()).toContain('education.pending: 4');
  });

  it('shows qualitative lesson results without treating the scale as numeric grades', async () => {
    const results: PortalLesson[] = [
      {
        id: 'les-1',
        groupId: 'grp-1',
        groupName: 'Python 101',
        title: 'Урок 1: Введение',
        startsAt: '2026-11-01T10:00:00Z',
        endsAt: '2026-11-01T11:00:00Z',
        location: 'Online',
        status: 'completed',
        resultStatus: 'mastered',
        resultComment: 'Отличная работа на занятии',
      },
      {
        id: 'les-2',
        groupId: 'grp-1',
        groupName: 'Python 101',
        title: 'Урок 2: Переменные',
        startsAt: '2026-11-08T10:00:00Z',
        endsAt: '2026-11-08T11:00:00Z',
        location: 'Online',
        status: 'completed',
        resultStatus: 'developing',
        resultComment: 'Хорошо усвоил материал',
      },
      {
        id: 'les-3',
        groupId: 'grp-1',
        groupName: 'Python 101',
        title: 'Урок без результата',
        startsAt: '2026-11-15T10:00:00Z',
        endsAt: '2026-11-15T11:00:00Z',
        location: 'Online',
        status: 'completed',
        resultStatus: 'pending',
        resultComment: null,
      },
    ];

    const router = createRouter({ history: createMemoryHistory(), routes: educationRoutes });
    await router.push({ name: 'education-parent-progress' });
    const wrapper = mount(LearningAnalytics, {
      props: { results },
      global: { plugins: [i18n, router] },
    });

    expect(wrapper.findAll('.app-item-list li').map((item) => item.text())).toEqual([
      'education.masteredCount:1',
      'education.developingCount:1',
      'education.needsSupportCount:0',
    ]);
    expect(wrapper.getComponent(EducationLessonList).props('items')).toEqual(results.slice(0, 2));
    expect(wrapper.getComponent(EducationLessonList).findAll('a')).toHaveLength(0);
    expect(wrapper.text()).not.toContain('/ 5.0');
    expect(wrapper.text()).not.toContain('Урок без результата');
    expect(wrapper.text().match(/Отличная работа на занятии/g)).toHaveLength(1);
  });

  it('identifies overdue homework debts and displays alert banner', () => {
    const homework: ParentHomework[] = [
      {
        id: 'hw-1',
        title: 'Домашнее задание: Списки',
        description: '...',
        instructions: '...',
        type: 'text',
        dueAt: '2026-11-01T12:00:00Z', // past date
        status: 'PUBLISHED',
        submissionState: 'NOT_STARTED',
        submittedAt: null,
        review: null,
      },
    ];

    const wrapper = mount(LearningAnalytics, {
      props: { homework },
    });

    expect(wrapper.get('.learning-analytics__debt-banner--alert use').attributes('href')).toMatch(
      /#alert-triangle$/,
    );
    expect(wrapper.text()).toContain('Домашнее задание: Списки');
    expect(wrapper.text()).toContain('education.parentHomeworkDebtsTitle:1');
  });

  it('displays clean status banner when there are no homework debts', () => {
    const homework: ParentHomework[] = [
      {
        id: 'hw-done',
        title: 'Сданное задание',
        description: '...',
        instructions: '...',
        type: 'text',
        dueAt: '2026-11-01T12:00:00Z',
        status: 'PUBLISHED',
        submissionState: 'REVIEWED',
        submittedAt: '2026-10-31T12:00:00Z',
        review: {
          decision: 'accepted',
          resultStatus: 'mastered',
          comment: 'Всё верно!',
          createdAt: '2026-11-01T10:00:00Z',
        },
      },
    ];

    const wrapper = mount(LearningAnalytics, {
      props: { homework },
    });

    expect(wrapper.get('.learning-analytics__debt-banner--ok use').attributes('href')).toMatch(
      /#check-circle$/,
    );
    expect(wrapper.text()).toContain('education.parentNoDebtsTitle');
  });
});
