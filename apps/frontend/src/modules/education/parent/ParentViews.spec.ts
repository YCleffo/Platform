import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { defineComponent, reactive } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import {
  notificationsApi,
  type NotificationItem,
  type NotificationListResponse,
} from '@/shared/api/notificationsApi';
import { i18n } from '@/shared/i18n';
import { addCalendarDays, monthEnd, monthStart, zonedDay } from '@/shared/formatting/calendar';
import AppDateRangeField from '@/shared/ui/fields/AppDateRangeField.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { parentApi, type FamilyList, type ParentChild, type ParentHomework } from './api';
import { parentChildKey, useParentWorkspace } from './workspace';
import PortalSectionView from '../portal/PortalSectionView.vue';
import StudentFamilyPanel from './StudentFamilyPanel.vue';

const state = vi.hoisted(() => ({ route: undefined as unknown, teacher: undefined as unknown }));
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => state.route,
  useRouter: () => ({ resolve: vi.fn(), push: vi.fn() }),
}));
vi.mock('@/shared/realtime/realtimeClient', () => ({
  realtimeClient: {
    connect: vi.fn().mockResolvedValue(undefined),
    disconnect: vi.fn(),
    subscribe: vi.fn(() => vi.fn()),
    onStatusChange: vi.fn(() => vi.fn()),
  },
}));
vi.mock('../workspace', () => ({ useEducationWorkspace: () => state.teacher }));
vi.mock('./api', () => ({
  parentApi: {
    context: vi.fn(),
    home: vi.fn(),
    schedule: vi.fn(),
    diary: vi.fn(),
    homework: vi.fn(),
    progress: vi.fn(),
    guardians: vi.fn(),
    history: vi.fn(),
    candidates: vi.fn(),
    addGuardian: vi.fn(),
    relationship: vi.fn(),
    familyAction: vi.fn(),
    invite: vi.fn(),
  },
}));
vi.mock('@/shared/api/notificationsApi', () => ({
  notificationsApi: { list: vi.fn(), markRead: vi.fn() },
}));
const child: ParentChild = {
  id: '01900000-0000-7000-8000-000000000001',
  personId: '01900000-0000-7000-8000-000000000002',
  name: 'Child A',
  organizationId: '01900000-0000-7000-8000-000000000003',
  organizationName: 'School A',
  groups: [],
};
const guardian = '01900000-0000-7000-8000-000000000004';
const now = '2026-11-14T12:00:00Z';
function notice(
  id: string,
  kind: string,
  overrides: Partial<NotificationItem> = {},
): NotificationItem {
  return {
    id,
    category: 'homework',
    kind,
    title: '',
    body: '',
    roomId: null,
    messageId: null,
    resourceType: null,
    resourceId: null,
    resourcePath: null,
    parentStudentId: id,
    priority: 'normal',
    payload: {},
    createdAt: now,
    readAt: null,
    ...overrides,
  };
}
function inbox(...items: NotificationItem[]): NotificationListResponse {
  return { items, offset: 0, hasMore: false, unreadCount: items.length };
}
const wrappers: VueWrapper[] = [];
const dropdown = defineComponent({
  props: ['modelValue', 'options', 'label'],
  emits: ['update:modelValue'],
  template:
    '<select :aria-label="label" :value="modelValue" @change="$emit(\'update:modelValue\', $event.target.value)"><option value=""></option><option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option></select>',
});
function open(component: typeof PortalSectionView | typeof StudentFamilyPanel, props = {}) {
  const wrapper = mount(component, {
    props,
    attachTo: document.body,
    global: {
      plugins: [i18n],
      stubs: { RouterLink: { template: '<a><slot /></a>' }, AppDropdown: dropdown },
    },
  });
  wrappers.push(wrapper);
  return wrapper;
}
function family(canManage = true, canConfirm = false): FamilyList {
  return {
    items: [
      {
        personId: guardian,
        name: 'Guardian A',
        relationship: 'mother',
        status: 'pending',
        confirmedAt: null,
        revokedAt: null,
        account: null,
        invitation: null,
      },
    ],
    canManage,
    canConfirm,
  };
}
beforeEach(() => {
  vi.clearAllMocks();
  setActivePinia(createPinia());
  coreAdminSession.set({
    accessToken: 'access',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'qa',
  });
  i18n.global.locale.value = 'en';
  state.route = reactive({ meta: { parentSection: 'homework' }, query: {} });
  state.teacher = reactive({
    organizationId: child.organizationId,
    revision: 0,
    header: { timezone: 'UTC' },
    reset: vi.fn(),
  });
  const workspace = useParentWorkspace();
  workspace.context = {
    personId: guardian,
    displayName: 'Guardian A',
    locale: 'en',
    timezone: 'UTC',
    children: [child],
  };
  workspace.selectedKey = parentChildKey(child);
  vi.mocked(parentApi.history).mockResolvedValue({
    items: [],
    limit: 50,
    offset: 0,
    nextOffset: null,
  });
});
afterEach(() => {
  wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
  coreAdminSession.clear();
});

describe('parent pages', () => {
  it('paginates the last applied range, applies once, and restores schedule defaults on navigation', async () => {
    const route = reactive({ meta: { parentSection: 'diary' }, query: {} });
    state.route = route;
    vi.mocked(parentApi.diary).mockResolvedValue({
      items: [],
      limit: 50,
      offset: 0,
      nextOffset: 50,
    });
    vi.mocked(parentApi.schedule).mockResolvedValue({
      items: [],
      from: '2026-11-01',
      to: '2026-11-30',
      timezone: 'UTC',
    });
    const wrapper = open(PortalSectionView);
    await flushPromises();
    const today = zonedDay(new Date().toISOString(), 'UTC');
    expect(parentApi.diary).toHaveBeenCalledExactlyOnceWith(
      child,
      0,
      expect.any(AbortSignal),
      monthStart(today),
      monthEnd(today),
    );

    const period = wrapper.getComponent(AppDateRangeField);
    period.vm.$emit('update:from', '2026-12-01');
    period.vm.$emit('update:to', '2026-11-01');
    await wrapper.get('form').trigger('submit');
    expect(parentApi.diary).toHaveBeenCalledTimes(1);

    period.vm.$emit('update:from', '2026-11-14');
    period.vm.$emit('update:to', '2026-11-21');
    wrapper.getComponent(AppPagination).vm.$emit('update:offset', 50);
    await flushPromises();
    expect(parentApi.diary).toHaveBeenNthCalledWith(
      2,
      child,
      50,
      expect.any(AbortSignal),
      monthStart(today),
      monthEnd(today),
    );
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(parentApi.diary).toHaveBeenCalledTimes(3);
    expect(parentApi.diary).toHaveBeenNthCalledWith(
      3,
      child,
      0,
      expect.any(AbortSignal),
      '2026-11-14',
      '2026-11-21',
    );

    route.meta.parentSection = 'schedule';
    await flushPromises();
    expect(parentApi.schedule).toHaveBeenCalledExactlyOnceWith(
      child,
      today,
      addCalendarDays(today, 6),
      expect.any(AbortSignal),
    );
  });

  it('localizes family notification events without exposing their internal subject and body codes', async () => {
    state.route = reactive({ meta: { parentSection: 'notifications' }, query: {} });
    vi.mocked(notificationsApi.list).mockResolvedValue(
      inbox(
        notice(child.id, 'parent_homework_published', {
          title: 'INTERNAL_SUBJECT',
          body: 'INTERNAL_BODY',
        }),
      ),
    );
    const wrapper = open(PortalSectionView);
    await flushPromises();
    expect(wrapper.findAll('h1')).toHaveLength(1);
    expect(wrapper.get('[data-testid="notifications-center"] h1').text()).not.toBe('');
    expect(wrapper.text()).toContain('New homework was assigned.');
    expect(wrapper.get('[data-testid="notif-mark-read"]').attributes('aria-label')).toBe(
      'Mark read',
    );
    expect(wrapper.text()).not.toContain('INTERNAL_SUBJECT');
    expect(wrapper.text()).not.toContain('INTERNAL_BODY');
  });
  it('ignores stale mark-read denial after switching children', async () => {
    const workspace = useParentWorkspace();
    const second = { ...child, id: '01900000-0000-7000-8000-000000000005', name: 'Child B' };
    workspace.context = { ...workspace.context!, children: [child, second] };
    state.route = reactive({ meta: { parentSection: 'notifications' }, query: {} });
    vi.mocked(notificationsApi.list).mockImplementation(
      async (_org, _options, _signal, studentId) =>
        inbox(
          notice(
            studentId!,
            studentId === child.id ? 'parent_homework_published' : 'parent_homework_reviewed',
          ),
        ),
    );
    let reject!: (reason: unknown) => void;
    vi.mocked(notificationsApi.markRead).mockReturnValue(
      new Promise((_resolve, fail) => {
        reject = fail;
      }),
    );
    const wrapper = open(PortalSectionView);
    await flushPromises();
    await wrapper.get('[data-testid="notif-mark-read"]').trigger('click');
    const signal = vi.mocked(notificationsApi.markRead).mock.calls[0]?.[3];
    workspace.chooseChild(parentChildKey(second));
    await flushPromises();
    expect(signal?.aborted).toBe(true);
    reject(new ApiError(404, 'not_found', 'Revoked'));
    await flushPromises();
    expect(workspace.child?.id).toBe(second.id);
    expect(wrapper.text()).toContain('Homework was reviewed. The result is available in Homework.');
  });
  it('refreshes a disappeared notification while keeping the authorized child selected', async () => {
    state.route = reactive({ meta: { parentSection: 'notifications' }, query: {} });
    vi.mocked(notificationsApi.list)
      .mockResolvedValueOnce(inbox(notice(child.id, 'parent_homework_published')))
      .mockResolvedValueOnce(inbox());
    vi.mocked(notificationsApi.markRead).mockRejectedValueOnce(
      new ApiError(404, 'not_found', 'Missing notice'),
    );
    const wrapper = open(PortalSectionView);
    await flushPromises();
    await wrapper.get('[data-testid="notif-mark-read"]').trigger('click');
    await flushPromises();
    expect(useParentWorkspace().child?.id).toBe(child.id);
    expect(wrapper.text()).toContain('No notifications');
  });
  it('shows reviewed homework as read only and omits unexpected private draft fields', async () => {
    const assignment: ParentHomework & { draftText: string } = {
      id: child.id,
      title: 'Explain loops',
      description: 'Assignment',
      instructions: 'Use an example',
      type: 'text',
      dueAt: null,
      status: 'PUBLISHED',
      submissionState: 'ACCEPTED',
      submittedAt: now,
      review: {
        decision: 'accepted',
        resultStatus: 'mastered',
        comment: 'Clear explanation',
        createdAt: now,
      },
      draftText: 'Private unsent secret',
    };
    vi.mocked(parentApi.homework).mockResolvedValue({
      items: [assignment],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
    const wrapper = open(PortalSectionView);
    await flushPromises();
    expect(wrapper.text()).toContain('Explain loops');
    expect(wrapper.text()).toContain('Clear explanation');
    expect(wrapper.text()).not.toContain('Private unsent secret');
    expect(wrapper.find('textarea').exists()).toBe(false);
    expect(wrapper.find('input').exists()).toBe(false);
    expect(wrapper.html()).not.toContain('/student/documents');
  });
  it('removes rendered child data on logout even while the page remains mounted', async () => {
    vi.mocked(parentApi.homework).mockResolvedValue({
      items: [
        {
          id: child.id,
          title: 'Child A homework',
          description: '',
          instructions: '',
          type: 'text',
          dueAt: null,
          status: 'PUBLISHED',
          submissionState: 'NOT_STARTED',
          submittedAt: null,
          review: null,
        },
      ],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
    const wrapper = open(PortalSectionView);
    await flushPromises();
    expect(wrapper.text()).toContain('Child A homework');
    coreAdminSession.clear();
    await flushPromises();
    expect(wrapper.text()).not.toContain('Child A homework');
  });
  it('shows an empty state for absent assignments and a retryable error for denial', async () => {
    vi.mocked(parentApi.homework).mockResolvedValueOnce({
      items: [],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
    const wrapper = open(PortalSectionView);
    await flushPromises();
    expect(wrapper.text()).toContain('No homework matches these filters.');
    vi.mocked(parentApi.homework).mockRejectedValue(new ApiError(403, 'access_denied', 'Denied'));
    await wrapper.find('button').trigger('click');
    await flushPromises();
    expect(wrapper.text()).not.toContain('Child A homework');
    expect(useParentWorkspace().child).toBeNull();
  });
});
describe('teacher family card', () => {
  it('hides confirmation and mutations when their individual capabilities are absent', async () => {
    vi.mocked(parentApi.guardians).mockResolvedValue(family(false, false));
    const wrapper = open(StudentFamilyPanel, { studentId: child.id });
    await flushPromises();
    expect(wrapper.text()).toContain('Guardian A');
    expect(wrapper.text()).not.toContain('Confirm guardianship');
    expect(wrapper.text()).not.toContain('Add guardian');
    expect(wrapper.findAll('select')).toHaveLength(0);
  });
  it('lets a managing teacher add a pending relationship without a confirm control', async () => {
    vi.mocked(parentApi.guardians).mockResolvedValue(family(true, false));
    vi.mocked(parentApi.candidates).mockResolvedValue({
      items: [{ id: guardian, name: 'Guardian A' }],
    });
    vi.mocked(parentApi.addGuardian).mockResolvedValue({ added: true });
    const wrapper = open(StudentFamilyPanel, { studentId: child.id });
    await flushPromises();
    await wrapper.find('#family-person-search').setValue('Guardian');
    expect(wrapper.text()).not.toContain(
      'No matches. Use an existing person record in the organization.',
    );
    await wrapper.find('form').trigger('submit');
    await flushPromises();
    const selects = wrapper.findAll('select');
    await selects[1]!.setValue(guardian);
    await selects[2]!.setValue('father');
    await wrapper.findAll('form')[1]!.trigger('submit');
    await flushPromises();
    expect(parentApi.addGuardian).toHaveBeenCalledWith(
      child.organizationId,
      child.id,
      guardian,
      'father',
      expect.any(AbortSignal),
    );
    expect(wrapper.text()).toContain('Pending verification');
    expect(wrapper.text()).not.toContain('Confirm guardianship');
  });
  it('clears the previous candidate and submits only against the current search', async () => {
    vi.mocked(parentApi.guardians).mockResolvedValue(family(true, false));
    vi.mocked(parentApi.candidates)
      .mockResolvedValueOnce({ items: [{ id: guardian, name: 'Guardian A' }] })
      .mockResolvedValueOnce({ items: [] });
    const wrapper = open(StudentFamilyPanel, { studentId: child.id });
    await flushPromises();
    const search = wrapper.get('#family-person-search');
    await search.setValue('Guardian');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    await wrapper.get('#family-person').setValue(guardian);

    await search.setValue('Nobody');
    expect(wrapper.find('#family-person').exists()).toBe(false);
    expect(wrapper.text()).not.toContain(
      'No matches. Use an existing person record in the organization.',
    );
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(wrapper.text()).toContain(
      'No matches. Use an existing person record in the organization.',
    );
    expect(parentApi.addGuardian).not.toHaveBeenCalled();
  });
  it('requires the second revoke action and preserves the selected child identifier', async () => {
    vi.mocked(parentApi.guardians).mockResolvedValue(family(true, false));
    vi.mocked(parentApi.familyAction).mockResolvedValue({ revoked: true });
    const wrapper = open(StudentFamilyPanel, { studentId: child.id });
    await flushPromises();
    await wrapper.get('button[aria-haspopup="menu"]').trigger('click');
    await flushPromises();
    const item = document.querySelector<HTMLElement>('[role="menuitem"][data-menu-id="revoke"]');
    expect(item).not.toBeNull();
    item!.click();
    await flushPromises();
    expect(parentApi.familyAction).not.toHaveBeenCalled();
    const dialog = document.querySelector('[role="dialog"][aria-modal="true"]');
    expect(dialog).not.toBeNull();
    const confirmation = [...dialog!.querySelectorAll<HTMLButtonElement>('button')].find(
      (button) => button.textContent?.trim() === 'Confirm',
    );
    expect(confirmation).toBeDefined();
    confirmation!.click();
    await flushPromises();
    expect(parentApi.familyAction).toHaveBeenCalledWith(
      child.organizationId,
      child.id,
      guardian,
      'revoke',
      expect.any(AbortSignal),
    );
  });
});
