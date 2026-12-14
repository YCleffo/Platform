import { createPinia } from 'pinia';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import EducationStudentPicker from './EducationStudentPicker.vue';
import type { JournalEntry } from './educationTypes';
import JournalView from './JournalView.vue';

const mocks = vi.hoisted(() => ({
  api: { groupStudents: vi.fn(), groupPrograms: vi.fn(), journal: vi.fn() },
  workspace: {
    organizationId: 'school',
    revision: 1,
    header: { date: '2026-12-09', timezone: 'UTC' },
  },
}));

vi.mock('./api', () => ({ educationApi: mocks.api }));
vi.mock('./workspace', () => ({ useEducationWorkspace: () => mocks.workspace }));

const lesson: JournalEntry = {
  id: 'lesson',
  groupId: 'group',
  groupName: 'Group A',
  title: 'Spoken Russian class',
  startsAt: '2026-12-09T08:00:00Z',
  endsAt: '2026-12-09T09:00:00Z',
  status: 'completed',
  location: '',
  studentCount: 2,
  report: null,
  results: [
    {
      studentId: 'student-a',
      name: 'Ada',
      status: 'mastered',
      attendance: 'present',
      comment: 'Fluent pronunciation',
    },
    {
      studentId: 'student-b',
      name: 'Claire',
      status: 'pending',
      attendance: 'absent',
      comment: null,
    },
  ],
};

let compact: boolean;
let media: EventTarget;
let wrapper: VueWrapper | undefined;

beforeEach(() => {
  i18n.global.locale.value = 'en';
  compact = true;
  media = new EventTarget();
  Object.defineProperty(media, 'matches', { get: () => compact });
  vi.stubGlobal('matchMedia', () => media);
  mocks.api.groupStudents
    .mockReset()
    .mockResolvedValue({ items: [], offset: 0, limit: 50, nextOffset: null });
  mocks.api.groupPrograms.mockReset().mockResolvedValue({ items: [] });
  mocks.api.journal.mockReset().mockResolvedValue({ items: [lesson], nextOffset: null });
});

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  vi.unstubAllGlobals();
});

describe('responsive journal', () => {
  it('keeps a matrix deep link usable on narrow screens and brings its view mode back on resize', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/groups/:id/journal', component: JournalView },
        { path: '/lessons/:id/results', component: { template: '<div />' } },
      ],
    });
    const journalPath = '/groups/group/journal';
    const query = {
      view: 'table',
      studentId: 'student-a',
      studentFocus: 'low_attendance',
      from: '2026-11-01',
      to: '2026-12-31',
    };
    await router.push({ path: journalPath, query });
    await router.isReady();
    wrapper = mount(JournalView, {
      props: { groupName: 'Group A' },
      attachTo: document.body,
      global: { plugins: [createPinia(), router, i18n], stubs: { HomeworkSummary: true } },
    });
    await flushPromises();
    expect(wrapper.find('.edu-journal-matrix').exists()).toBe(false);
    expect(wrapper.find('#education-journal-student').exists()).toBe(true);
    const students = wrapper.getComponent(EducationStudentPicker).getComponent(AppDropdown);
    expect(students.props()).toMatchObject({
      searchable: 'remote',
      options: expect.arrayContaining([{ label: 'Ada', value: 'student-a' }]),
    });
    expect(mocks.api.groupStudents).toHaveBeenCalledWith(
      'school',
      'group',
      0,
      expect.any(AbortSignal),
      '',
    );
    expect(wrapper.get('#education-journal-preset').text()).toBe(
      i18n.global.t('education.quarter2'),
    );
    const detail = wrapper.get<HTMLButtonElement>('button[aria-label="Result · Ada"]');
    (detail.element as HTMLButtonElement).focus();
    await detail.trigger('click');
    await flushPromises();
    const dialog = document.querySelector('[role="dialog"]');
    expect(dialog?.textContent).toContain('Fluent pronunciation');
    expect(dialog?.textContent).toContain('Published');
    expect(dialog?.querySelector('a')?.getAttribute('href')).toBe(
      '/lessons/lesson/results#result-student-student-a',
    );
    document.activeElement!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
    );
    await flushPromises();
    expect(document.activeElement).toBe(detail.element);
    expect(router.currentRoute.value.query).toEqual(query);

    compact = false;
    media.dispatchEvent(new Event('change'));
    await flushPromises();
    expect(wrapper.find('.edu-journal-matrix').exists()).toBe(true);
    expect(wrapper.get('[data-tab-value="q2"]').attributes('aria-selected')).toBe('true');
    expect(wrapper.get('[data-tab-value="low_attendance"]').attributes('aria-selected')).toBe(
      'true',
    );
    expect(wrapper.find('.edu-journal-matrix button[aria-label="Result · Ada"]').exists()).toBe(
      false,
    );
    expect(wrapper.find('.edu-journal-matrix button[aria-label="Result · Claire"]').exists()).toBe(
      true,
    );
    await wrapper.get('[data-tab-value="needs_support"]').trigger('click');
    await flushPromises();
    expect(router.currentRoute.value.query).toMatchObject({
      ...query,
      studentFocus: 'needs_support',
    });
    expect(mocks.api.journal).toHaveBeenCalledOnce();
  });
});
