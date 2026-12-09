import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { computed, shallowRef } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import type { Student } from './api';
import GroupView from './GroupView.vue';

const mocks = vi.hoisted(() => ({
  auth: { can: vi.fn((_: string): boolean => true) },
  api: { removeGroupStudent: vi.fn(), transferStudent: vi.fn() },
  workspace: { organizationId: 'school', revision: 1, refreshHeader: vi.fn() },
}));
const alice = { id: 'alice-uid', personId: 'a', name: 'Alice' };
const maria = { id: 'maria-uid', personId: 'm', name: 'Maria' };
const unnamed = { id: 'unnamed-uid', personId: 'x' };
const roster = shallowRef<Student[]>([]);
const archived = shallowRef(false);
const targets = shallowRef<{ id: string; name: string }[]>([]);
const refresh = vi.fn<() => Promise<void>>();

vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => mocks.auth }));
vi.mock('./workspace', () => ({ useEducationWorkspace: () => mocks.workspace }));
vi.mock('./api', () => ({ educationApi: mocks.api }));
vi.mock('./resources', async (importOriginal) => ({
  ...(await importOriginal<typeof import('./resources')>()),
  useEducationResource: () => ({
    data: computed(() => ({
      group: { id: 'group', name: 'Group A', archivedAt: archived.value ? '2026-12-09' : null },
      groups: { items: targets.value },
      roster: { items: roster.value, nextOffset: null },
    })),
    loading: false,
    error: shallowRef(null),
    refresh,
  }),
}));

const routes = [
  { path: '/groups/:id', name: 'education-group', component: GroupView },
  { path: '/groups/:id/attendance', name: 'education-group-attendance', component: GroupView },
  { path: '/groups/:id/journal', name: 'education-group-journal', component: GroupView },
  { path: '/groups/:id/activities', name: 'education-group-activities', component: GroupView },
  { path: '/homework', name: 'education-homework', component: GroupView },
  { path: '/students/:id', component: GroupView },
  { path: '/people', component: GroupView },
];

function get<T extends HTMLElement>(selector: string): T {
  const element = document.querySelector<T>(selector);
  if (!element) throw new Error(`Missing element: ${selector}`);
  return element;
}
function buttonWithin(container: string, text: string): HTMLButtonElement {
  const button = [...get(container).querySelectorAll<HTMLButtonElement>('button')].find(
    (node) => node.textContent?.trim() === text,
  );
  if (!button) throw new Error(`Missing button: ${text}`);
  return button;
}
let wrapper: VueWrapper | undefined;
async function open(): Promise<VueWrapper> {
  const router = createRouter({ history: createMemoryHistory(), routes });
  await router.push('/groups/group');
  await router.isReady();
  wrapper = mount(GroupView, {
    attachTo: document.body,
    global: {
      plugins: [router, i18n],
      stubs: { GroupCurriculumPanel: true, GroupTeachersPanel: true },
    },
  });
  await flushPromises();
  return wrapper;
}

beforeEach(() => {
  i18n.global.locale.value = 'en';
  mocks.auth.can.mockReset().mockReturnValue(true);
  mocks.api.removeGroupStudent.mockReset();
  roster.value = [alice, maria, unnamed];
  targets.value = [{ id: 'other', name: 'Group B' }];
  archived.value = false;
  refresh.mockReset().mockResolvedValue();
});
afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
});

describe('group roster commands', () => {
  it('keeps the group navigation as real routes and gates add/menu by authorized state', async () => {
    const mounted = await open();
    expect(mounted.get('a[aria-current="page"]').attributes('href')).toBe('/groups/group');
    for (const href of [
      '/groups/group/attendance',
      '/groups/group/journal',
      '/groups/group/activities',
      '/homework?groupId=group',
    ]) {
      expect(mounted.find(`a[href="${href}"]`).exists()).toBe(true);
    }
    expect(mounted.get('a[href="/students/new?group=group"]').text()).toBe('Add student');
    expect(mounted.find('button[aria-label="Actions for unnamed-uid"]').exists()).toBe(true);
    archived.value = true;
    await flushPromises();
    expect(mounted.find('button[aria-label="Actions for Maria"]').exists()).toBe(false);
    expect(mounted.find('a[href*="/students/new"]').exists()).toBe(false);
  });

  it('hides protected group links and commands without the matching permission', async () => {
    mocks.auth.can.mockImplementation((permission) => permission === 'education.activities.manage');
    const mounted = await open();
    expect(mounted.find('a[href="/groups/group/journal"]').exists()).toBe(false);
    expect(mounted.find('a[href="/groups/group/activities"]').exists()).toBe(true);
    expect(mounted.find('button[aria-label="Actions for Maria"]').exists()).toBe(false);
  });

  it('acts on the keyed student after a different order and a reduced roster, once even after double click', async () => {
    await open();
    roster.value = [maria, unnamed, alice]; // reordered server response
    await flushPromises();
    get('button[aria-label="Actions for Maria"]').click();
    await flushPromises();
    roster.value = [maria, alice]; // another row dropped while the menu stayed open
    await flushPromises();
    get('[data-menu-id="remove"]').click();
    await flushPromises();
    expect(get('[role="dialog"]').textContent).toContain('Remove Maria from the group?');
    let complete: (() => void) | undefined;
    mocks.api.removeGroupStudent.mockReturnValue(
      new Promise<void>((resolve) => {
        complete = resolve;
      }),
    );
    refresh.mockImplementation(async () => {
      roster.value = [alice];
    });
    const confirm = buttonWithin('[role="dialog"]', 'Remove');
    confirm.click();
    confirm.click();
    expect(mocks.api.removeGroupStudent).toHaveBeenCalledExactlyOnceWith(
      'school',
      'group',
      maria.id,
    );
    complete?.();
    await flushPromises();
    expect(document.activeElement).toBe(get('button[aria-label="Actions for Alice"]'));
  });

  it('keeps an unsuccessful command on the same student and focuses the heading if there is no next row', async () => {
    roster.value = [maria];
    await open();
    mocks.api.removeGroupStudent
      .mockRejectedValueOnce(new ApiError(409, 'conflict', 'Try again'))
      .mockResolvedValueOnce(undefined);
    refresh.mockImplementation(async () => {
      roster.value = [];
    });
    get('button[aria-label="Actions for Maria"]').click();
    await flushPromises();
    get('[data-menu-id="remove"]').click();
    await flushPromises();
    buttonWithin('[role="dialog"]', 'Remove').click();
    await flushPromises();
    expect(get('[role="dialog"] [role="alert"]').textContent).not.toBe('');
    expect(get('[role="dialog"]').textContent).toContain('Remove Maria from the group?');
    buttonWithin('[role="dialog"]', 'Remove').click();
    await flushPromises();
    expect(mocks.api.removeGroupStudent.mock.calls).toEqual([
      ['school', 'group', maria.id],
      ['school', 'group', maria.id],
    ]);
    expect(document.activeElement?.textContent).toBe('Group roster');
  });
});
