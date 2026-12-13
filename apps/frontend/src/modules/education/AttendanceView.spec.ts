import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import type { AttendanceColumn } from './educationTypes';
import AttendanceView from './AttendanceView.vue';

const mocks = vi.hoisted(() => ({
  auth: { can: vi.fn<(permission: string) => boolean>() },
  api: { groupAttendance: vi.fn(), attendance: vi.fn(), participants: vi.fn() },
  workspace: {
    organizationId: 'school',
    revision: 1,
    header: { date: '2026-12-09', timezone: 'UTC' },
    estimatedNow: () => Date.parse('2026-12-09T14:00:00Z'),
  },
}));

vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => mocks.auth }));
vi.mock('./workspace', () => ({ useEducationWorkspace: () => mocks.workspace }));
vi.mock('./api', () => ({ educationApi: mocks.api }));

const lesson = {
  id: 'morning',
  title: 'Morning lesson',
  status: 'completed',
  groupId: 'group',
  groupName: 'Group A',
  startsAt: '2026-12-09T08:00:00Z',
  endsAt: '2026-12-09T09:00:00Z',
  location: '',
  studentCount: 1,
} as const;
const columns: AttendanceColumn[] = [
  { lesson, people: [{ id: 'alice', personId: 'person-a', name: 'Alice', status: 'pending' }] },
  {
    lesson: {
      ...lesson,
      id: 'noon',
      startsAt: '2026-12-09T12:00:00Z',
      endsAt: '2026-12-09T13:00:00Z',
    },
    people: [{ id: 'maria', personId: 'person-m', name: 'Maria', status: 'absent' }],
  },
  {
    lesson: { ...lesson, id: 'cancelled', title: 'Cancelled lesson', status: 'cancelled' },
    people: [{ id: 'alice', personId: 'person-a', name: 'Alice', status: 'present' }],
  },
];

let wrapper: VueWrapper | undefined;
let compact = true;
let media: EventTarget;
function editViewport(narrow: boolean): void {
  compact = narrow;
  media.dispatchEvent(new Event('change'));
}
async function open(): Promise<VueWrapper> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/groups/:id/attendance', component: AttendanceView },
      { path: '/students/:id', component: { template: '<div />' } },
      { path: '/lessons/:id/participants', component: { template: '<div />' } },
    ],
  });
  await router.push('/groups/group/attendance');
  await router.isReady();
  wrapper = mount(AttendanceView, { attachTo: document.body, global: { plugins: [router, i18n] } });
  await flushPromises();
  return wrapper;
}
async function choose(trigger: string, value: string): Promise<void> {
  const button = document.getElementById(trigger) as HTMLButtonElement | null;
  expect(button).not.toBeNull();
  button!.click();
  await flushPromises();
  const option = document.querySelector<HTMLButtonElement>(`[data-menu-id="${value}"]`);
  expect(option).not.toBeNull();
  option!.click();
  await flushPromises();
}

beforeEach(() => {
  i18n.global.locale.value = 'en';
  compact = true;
  media = Object.assign(new EventTarget(), { media: '(max-width: 767px)', onchange: null });
  Object.defineProperty(media, 'matches', { get: () => compact });
  vi.stubGlobal('matchMedia', () => media);
  mocks.auth.can.mockReset().mockReturnValue(true);
  mocks.api.groupAttendance
    .mockReset()
    .mockResolvedValue({ items: columns, nextOffset: null, limit: 50 });
  mocks.api.attendance.mockReset().mockResolvedValue(undefined);
  mocks.api.participants.mockReset();
});

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  vi.unstubAllGlobals();
});

describe('responsive attendance', () => {
  it('renders one lesson roster, writes through the same path and retains selection and result across resize', async () => {
    const view = await open();
    expect(view.find('.edu-attendance-matrix').exists()).toBe(false);
    expect(view.find('#attendance-morning-alice').exists()).toBe(true);
    expect(view.find('#attendance-noon-maria').exists()).toBe(false);
    await choose('attendance-lesson', 'noon');
    expect(view.find('#attendance-morning-alice').exists()).toBe(false);
    expect(view.get('#attendance-noon-maria').text()).toContain('Absent');
    await choose('attendance-noon-maria', 'present');
    expect(view.get('#attendance-noon-maria').text()).toContain('Present');
    expect(mocks.api.attendance).toHaveBeenCalledExactlyOnceWith(
      'school',
      'noon',
      'maria',
      'present',
    );
    editViewport(false);
    await flushPromises();
    expect(view.find('#attendance-lesson').exists()).toBe(false);
    expect(view.find('.edu-attendance-matrix').exists()).toBe(true);
    expect(view.get('thead a[href="/lessons/morning/participants"]').text()).toContain('08:00');
    expect(view.get('thead a[href="/lessons/noon/participants"]').text()).toContain('12:00');
    expect(view.get('#attendance-noon-maria').text()).toContain('Present');
    editViewport(true);
    await flushPromises();
    expect(view.get('#attendance-noon-maria').text()).toContain('Present');
    expect(mocks.api.groupAttendance).toHaveBeenCalledOnce();
    expect(mocks.api.participants).not.toHaveBeenCalled();
  });

  it('keeps read-only and cancelled statuses distinct without showing mutation controls', async () => {
    mocks.auth.can.mockReturnValue(false);
    const view = await open();
    expect(view.find('#attendance-morning-alice').exists()).toBe(false);
    expect(view.text()).toContain('Not recorded');
    await choose('attendance-lesson', 'cancelled');
    expect(view.find('#attendance-cancelled-alice').exists()).toBe(false);
    expect(view.text()).toContain('Cancelled');
    expect(mocks.api.attendance).not.toHaveBeenCalled();
  });
});
