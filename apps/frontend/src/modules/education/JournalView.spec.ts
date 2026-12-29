import { mockContentWidth } from '@/test/contentWidth';
import { createPinia } from 'pinia';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { ApiError } from '@/shared/api/errors';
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

let resize: ReturnType<typeof mockContentWidth>;
let wrapper: VueWrapper | undefined;

beforeEach(() => {
  i18n.global.locale.value = 'en';
  resize = mockContentWidth('.app-page-content, .app-data-table', 496);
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
    const schedule = wrapper.get('.app-page-section__header .app-secondary-text');
    expect(schedule.text()).toMatch(/^12\/9\/2026 · 08:00\sAM–09:00\sAM$/);
    const ada = wrapper.get('[data-row-key="student-a"]');
    const summary = ada.get<HTMLButtonElement>('button[aria-expanded]');
    expect(summary.text()).toContain('Ada');
    expect(summary.text()).toContain('Mastered');
    expect(summary.text()).not.toContain('Present');
    expect(ada.findAll('button')).toHaveLength(1);
    const info = ada.get('[role="region"]');
    expect(info.attributes('inert')).toBeDefined();
    await summary.trigger('click');
    expect(info.attributes('inert')).toBeUndefined();
    expect(info.text()).toContain('Present');
    expect(info.text()).toContain('Fluent pronunciation');
    expect(info.text()).toContain('Published');
    const target = info.get<HTMLAnchorElement>('a');
    expect(target.attributes('href')).toBe('/lessons/lesson/results#result-student-student-a');
    target.element.focus();
    await target.trigger('keydown', { key: 'Escape' });
    expect(document.activeElement).toBe(summary.element);
    expect(summary.attributes('aria-expanded')).toBe('false');
    await summary.trigger('click');
    const other = wrapper.get('[data-row-key="student-b"]');
    await other.get('button[aria-expanded]').trigger('click');
    expect(summary.attributes('aria-expanded')).toBe('false');
    expect(other.get('[role="region"]').text()).toContain('Absent');
    expect(other.text()).not.toContain('Fluent pronunciation');
    expect(other.get('a').attributes('href')).toBe(
      '/lessons/lesson/results#result-student-student-b',
    );
    expect(router.currentRoute.value.query).toEqual(query);

    await resize(980);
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
    await router.replace({ path: journalPath, query: { ...query, view: 'cards' } });
    await flushPromises();
    expect(wrapper.find('table').exists()).toBe(true);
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
    expect(router.currentRoute.value.query).toEqual({ ...query, view: 'cards' });
  });
});

describe('journal export', () => {
  const filters = { from: '2026-11-01', to: '2026-12-31', programId: 'program' };
  let files: Blob[];

  function page(items: JournalEntry[], offset: number, nextOffset: number | null) {
    return { items, limit: 50, offset, nextOffset };
  }

  const recent: JournalEntry = { ...lesson, id: 'recent', title: '=HYPERLINK("https://e.test")' };
  const oldest: JournalEntry = {
    ...lesson,
    id: 'oldest',
    title: 'First lesson',
    startsAt: '2026-11-02T08:00:00Z',
    endsAt: '2026-11-02T09:00:00Z',
    results: [
      {
        studentId: 'student-c',
        name: '+Mallory',
        status: 'mastered',
        attendance: 'present',
        comment: null,
      },
      {
        studentId: 'student-a',
        name: 'Ada',
        status: 'needs_support',
        attendance: 'absent',
        comment: null,
      },
    ],
  };

  beforeEach(() => {
    files = [];
    vi.spyOn(URL, 'createObjectURL').mockImplementation((blob) => {
      files.push(blob as Blob);
      return 'blob:https://platform.example.test/journal';
    });
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  async function openJournal(query: Record<string, string> = filters): Promise<VueWrapper> {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/groups/:id/journal', component: JournalView },
        { path: '/lessons/:id/results', component: { template: '<div />' } },
      ],
    });
    await router.push({ path: '/groups/group/journal', query });
    await router.isReady();
    wrapper = mount(JournalView, {
      props: { groupName: 'Group A' },
      attachTo: document.body,
      global: { plugins: [createPinia(), router, i18n], stubs: { HomeworkSummary: true } },
    });
    await flushPromises();
    return wrapper;
  }
  const exportButton = (view: VueWrapper) =>
    view.get<HTMLButtonElement>('button[aria-label="Export CSV"]');
  const progress = (view: VueWrapper) =>
    view.findAll('[role="status"]').find((item) => item.text().includes('Lessons loaded'));

  it('exports every page of the selected period with formulas neutralized', async () => {
    mocks.api.journal
      .mockResolvedValueOnce(page([recent], 0, 50))
      .mockResolvedValueOnce(page([recent], 0, 50))
      .mockResolvedValueOnce(page([recent, oldest], 50, null));
    const view = await openJournal();
    await exportButton(view).trigger('click');
    await flushPromises();

    expect(mocks.api.journal.mock.calls.slice(1).map((call) => call[2])).toEqual([
      { ...filters, offset: 0 },
      { ...filters, offset: 50 },
    ]);
    expect(files).toHaveLength(1);
    const rows = (await files[0]!.text()).split('\r\n');
    expect(rows).toHaveLength(4);
    expect(rows[0]).toContain('First lesson');
    expect(rows[0]!.indexOf('First lesson')).toBeLessThan(rows[0]!.indexOf('HYPERLINK'));
    expect(rows[0]!.match(/HYPERLINK/g)).toHaveLength(1);
    const ada = rows.find((row) => row.startsWith('"Ada"'))!;
    expect(ada.split(';').slice(-3)).toEqual(['"1"', '"50%"', '"1"']);
    expect(rows.some((row) => row.startsWith('"\'+Mallory"'))).toBe(true);
    expect(rows.some((row) => /(^|;)"[=+@]/.test(row))).toBe(false);
  });

  it('shows progress, then an error without a partial file when a page fails', async () => {
    let fail!: (reason: unknown) => void;
    mocks.api.journal
      .mockResolvedValueOnce(page([recent], 0, 50))
      .mockResolvedValueOnce(page([recent], 0, 50))
      .mockImplementationOnce(() => new Promise((_, reject) => (fail = reject)));
    const view = await openJournal();
    await exportButton(view).trigger('click');
    await flushPromises();
    expect(exportButton(view).attributes('aria-busy')).toBe('true');
    expect(progress(view)!.text()).toContain('Lessons loaded: 1');

    fail(new ApiError(503, 'http_error', 'Unavailable'));
    await flushPromises();
    expect(files).toEqual([]);
    expect(progress(view)).toBeUndefined();
    expect(view.get('[role="alert"]').text()).toContain(i18n.global.t('education.error'));
    expect(exportButton(view).attributes('aria-busy')).toBeUndefined();
  });

  it('stops on request and when the page closes', async () => {
    let next!: (value: unknown) => void;
    mocks.api.journal
      .mockResolvedValueOnce(page([recent], 0, 50))
      .mockImplementation(() => new Promise((resolve) => (next = resolve)));
    const view = await openJournal();
    await exportButton(view).trigger('click');
    await flushPromises();
    await view
      .findAll('button')
      .find((button) => button.text() === 'Cancel')!
      .trigger('click');
    expect((mocks.api.journal.mock.calls[1]![3] as AbortSignal).aborted).toBe(true);
    next(page([recent], 0, null));
    await flushPromises();
    expect(files).toEqual([]);
    expect(exportButton(view).attributes('aria-busy')).toBeUndefined();

    await exportButton(view).trigger('click');
    await flushPromises();
    view.unmount();
    wrapper = undefined;
    expect((mocks.api.journal.mock.calls[2]![3] as AbortSignal).aborted).toBe(true);
    next(page([recent], 0, null));
    await flushPromises();
    expect(files).toEqual([]);
  });
});
