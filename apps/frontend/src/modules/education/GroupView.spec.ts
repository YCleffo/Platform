import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { defineComponent, h, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/errors';
import { i18n } from '@/shared/i18n';
import type { Group, Student } from './educationTypes';
import GroupView from './GroupView.vue';

const mocks = vi.hoisted(() => ({
  auth: { can: vi.fn((_: string): boolean => true) },
  api: {
    group: vi.fn(),
    groupStudents: vi.fn(),
    updateGroup: vi.fn(),
    removeGroupStudent: vi.fn(),
    transferStudent: vi.fn(),
  },
  workspace: { organizationId: 'school', revision: 1, refreshHeader: vi.fn() },
}));
const alice = { id: 'alice-uid', personId: 'a', name: 'Alice' };
const maria = { id: 'maria-uid', personId: 'm', name: 'Maria' };
const unnamed = { id: 'unnamed-uid', personId: 'x' };
const roster = ref<Student[]>([]);
const group = ref<Group>({ id: 'group', name: 'Group A', studentCount: 3 });

vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => mocks.auth }));
vi.mock('./workspace', () => ({ useEducationWorkspace: () => mocks.workspace }));
vi.mock('./api', () => ({ educationApi: mocks.api }));
const fixtureChild = { render: () => h('p', { 'data-group-child': '' }, 'Subpage') };
const groupPicker = defineComponent({
  emits: ['update:selection'],
  setup:
    (_props, { emit }) =>
    () =>
      h(
        'button',
        {
          type: 'button',
          onClick: () => emit('update:selection', { id: 'other-group', name: 'Other group' }),
        },
        'Select fixture group',
      ),
});
const routes = [
  {
    path: '/groups/:id',
    name: 'education-group',
    component: GroupView,
    children: [
      { path: 'attendance', name: 'education-group-attendance', component: fixtureChild },
      { path: 'journal', name: 'education-group-journal', component: fixtureChild },
      { path: 'activities', name: 'education-group-activities', component: fixtureChild },
    ],
  },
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
let router: ReturnType<typeof createRouter>;
async function open(): Promise<VueWrapper> {
  router = createRouter({ history: createMemoryHistory(), routes });
  await router.push('/groups/group');
  await router.isReady();
  wrapper = mount(RouterView, {
    attachTo: document.body,
    global: {
      plugins: [router, i18n],
      stubs: {
        GroupCurriculumPanel: true,
        GroupTeachersPanel: true,
        GroupLinksPanel: true,
        EducationGroupPicker: groupPicker,
      },
    },
  });
  await flushPromises();
  return wrapper;
}

beforeEach(() => {
  i18n.global.locale.value = 'en';
  mocks.auth.can.mockReset().mockReturnValue(true);
  mocks.api.removeGroupStudent.mockReset();
  mocks.api.transferStudent.mockReset();
  mocks.api.group.mockReset().mockImplementation(async () => group.value);
  mocks.api.groupStudents.mockReset().mockImplementation(async (_org, _group, offset = 0) => ({
    items: roster.value,
    offset,
    limit: 50,
    nextOffset: null,
  }));
  mocks.api.updateGroup.mockReset().mockImplementation(async (_org, _id, name) => {
    group.value = { ...group.value, name };
    return group.value;
  });
  roster.value = [alice, maria, unnamed];
  group.value = { id: 'group', name: 'Group A', studentCount: 3 };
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
    const missing = i18n.global.t('common.nameMissing');
    expect(mounted.get('a[href="/students/unnamed-uid"]').text()).toBe(missing);
    expect(mounted.find(`button[aria-label="Actions for ${missing}"]`).exists()).toBe(true);
    expect(mounted.text()).not.toContain('unnamed-uid');
    group.value.archivedAt = '2026-12-09';
    await flushPromises();
    expect(mounted.find('button[aria-label="Actions for Maria"]').exists()).toBe(false);
    expect(mounted.find('a[href*="/students/new"]').exists()).toBe(false);
  });

  it('distinguishes students who share a name without rendering their private keys', async () => {
    roster.value = [alice, { ...maria, name: alice.name }];
    const mounted = await open();
    expect(mounted.get('a[href="/students/alice-uid"]').text()).toBe('Alice (1)');
    expect(mounted.get('a[href="/students/maria-uid"]').text()).toBe('Alice (2)');
    expect(mounted.text()).not.toContain('-uid');
  });

  it('keeps the same shell and group request when navigating the group tabs', async () => {
    const mounted = await open();
    const heading = mounted.get('h1').element;
    const navigation = mounted.get('nav').element;
    await router.push('/groups/group/attendance');
    await flushPromises();
    expect(mounted.find('[data-group-child]').exists()).toBe(true);
    expect(mounted.findAll('h1')).toHaveLength(1);
    expect(mounted.get('h1').element).toBe(heading);
    expect(mounted.get('nav').element).toBe(navigation);
    expect(mounted.get('nav a[aria-current="page"]').attributes('href')).toBe(
      '/groups/group/attendance',
    );
    expect(mounted.find('[data-student-id]').exists()).toBe(false);
    expect(mocks.api.group).toHaveBeenCalledOnce();
  });

  it('only shows the rename field after the explicit command, then renders saved name in the same header', async () => {
    const mounted = await open();
    expect(document.getElementById('education-group-name')).toBeNull();
    get('button[aria-label="Group actions"]').click();
    await flushPromises();
    get('[data-menu-id="rename"]').click();
    await flushPromises();
    const input = get<HTMLInputElement>('#education-group-name');
    expect(input.value).toBe('Group A');
    input.value = 'Renamed eastern class';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    await flushPromises();
    expect(input.form).not.toBeNull();
    input.form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await flushPromises();
    expect(mocks.api.updateGroup).toHaveBeenCalledExactlyOnceWith(
      'school',
      'group',
      'Renamed eastern class',
    );
    expect(mounted.get('h1').text()).toBe('Renamed eastern class');
  });

  it('hides protected group links and commands without the matching permission', async () => {
    mocks.auth.can.mockImplementation((permission) => permission === 'education.activities.manage');
    const mounted = await open();
    expect(mounted.find('a[href="/groups/group/journal"]').exists()).toBe(false);
    expect(mounted.find('a[href="/groups/group/activities"]').exists()).toBe(true);
    expect(mounted.find('button[aria-label="Actions for Maria"]').exists()).toBe(false);
  });

  it('submits the shared transfer form only after selecting a target and preserves the student key', async () => {
    await open();
    mocks.api.transferStudent.mockImplementation(async () => {
      roster.value = [alice];
    });
    get('button[aria-label="Actions for Maria"]').click();
    await flushPromises();
    get('[data-menu-id="transfer"]').click();
    await flushPromises();
    const form = get<HTMLFormElement>('[role="dialog"] form');
    const submit = get<HTMLButtonElement>('[role="dialog"] [type="submit"]');
    expect(submit.form).toBe(form);
    expect(submit.disabled).toBe(true);
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    expect(mocks.api.transferStudent).not.toHaveBeenCalled();
    get('#education-transfer-target').click();
    await flushPromises();
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await flushPromises();
    expect(mocks.api.transferStudent).toHaveBeenCalledExactlyOnceWith(
      'school',
      'group',
      maria.id,
      'other-group',
    );
    expect(document.activeElement).toBe(get('button[aria-label="Actions for Alice"]'));
  });

  it('acts on the keyed student after a different order and a reduced roster, once even after double click', async () => {
    await open();
    roster.value.splice(0, 3, maria, unnamed, alice); // current server page order changes
    await flushPromises();
    get('button[aria-label="Actions for Maria"]').click();
    await flushPromises();
    roster.value.splice(1, 1); // another row dropped while the menu stayed open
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
    const confirm = buttonWithin('[role="dialog"]', 'Remove from group');
    confirm.click();
    confirm.click();
    expect(mocks.api.removeGroupStudent).toHaveBeenCalledExactlyOnceWith(
      'school',
      'group',
      maria.id,
    );
    roster.value = [alice];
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
    get('button[aria-label="Actions for Maria"]').click();
    await vi.waitFor(() =>
      expect(document.querySelector('[data-menu-id="remove"]')).not.toBeNull(),
    );
    get('[data-menu-id="remove"]').click();
    await flushPromises();
    roster.value = [];
    buttonWithin('[role="dialog"]', 'Remove from group').click();
    await flushPromises();
    expect(get('[role="dialog"] [role="alert"]').textContent).not.toBe('');
    expect(get('[role="dialog"]').textContent).toContain('Remove Maria from the group?');
    buttonWithin('[role="dialog"]', 'Remove from group').click();
    await flushPromises();
    expect(mocks.api.removeGroupStudent.mock.calls).toEqual([
      ['school', 'group', maria.id],
      ['school', 'group', maria.id],
    ]);
    expect(document.activeElement?.textContent).toBe('Group roster');
  });
});
