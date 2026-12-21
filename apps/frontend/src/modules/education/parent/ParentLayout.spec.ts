import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { defineComponent, reactive, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { i18n } from '@/shared/i18n';
import { parentApi, type ParentChild, type ParentContext } from './api';
import { parentChildKey, useParentWorkspace } from './workspace';
import ParentLayout from './ParentLayout.vue';
import EducationPortalLayout from '../EducationPortalLayout.vue';

const state = vi.hoisted(() => ({ route: undefined as unknown, push: vi.fn(), replace: vi.fn() }));
vi.mock('vue-router', () => ({
  useRoute: () => state.route,
  useRouter: () => ({ hasRoute: () => true, push: state.push, replace: state.replace }),
  RouterLink: {
    name: 'RouterLink',
    props: ['to'],
    template: '<a><slot /></a>',
  },
}));
const grants = ref<string[]>([]);
vi.mock('@/core/admin/adminAuthStore', () => ({
  useAdminAuthStore: () => ({
    isAuthenticated: true,
    can: (key: string) => grants.value.includes(key),
    logout: vi.fn(),
  }),
}));
vi.mock('@/app/theme', () => ({ useTheme: () => ({ isDark: ref(false), toggleTheme: vi.fn() }) }));
vi.mock('../i18n', () => ({
  useEducationI18n: () => ({ t: (key: string) => key, locale: ref('en') }),
}));
vi.mock('./api', () => ({ parentApi: { context: vi.fn() } }));
vi.mock('@/modules/workspace/useOperationsCenter', () => ({
  useOperationsCenter: () => ({
    contextLoaded: true,
    availableModules: ['chat', 'notifications'],
    notificationsAvailable: true,
    setOrganizationId: vi.fn(),
  }),
}));
const first: ParentChild = {
  id: '01900000-0000-7000-8000-000000000001',
  personId: '01900000-0000-7000-8000-000000000002',
  name: 'Child A',
  organizationId: '01900000-0000-7000-8000-000000000003',
  organizationName: 'School A',
  groups: [],
};
const second: ParentChild = {
  ...first,
  id: '01900000-0000-7000-8000-000000000004',
  name: 'Child B',
  organizationId: '01900000-0000-7000-8000-000000000005',
  organizationName: 'School B',
};
const context: ParentContext = {
  personId: first.personId,
  displayName: 'Guardian',
  locale: 'en',
  timezone: 'UTC',
  children: [first, second],
};
const dropdown = defineComponent({
  props: ['modelValue', 'options', 'label'],
  emits: ['update:modelValue'],
  template:
    '<select :aria-label="label" :value="modelValue" @change="$emit(\'update:modelValue\', $event.target.value)"><option value=""></option><option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option></select>',
});
const wrappers: VueWrapper[] = [];
function open() {
  const wrapper = mount(ParentLayout, {
    global: {
      plugins: [i18n],
      stubs: {
        AppWorkspaceSection: { template: '<main><slot name="page-context" /><slot /></main>' },
        AppDropdown: dropdown,
        RouterLink: { template: '<a><slot /></a>' },
        RouterView: true,
      },
    },
  });
  wrappers.push(wrapper);
  return wrapper;
}
beforeEach(() => {
  vi.clearAllMocks();
  grants.value = [];
  setActivePinia(createPinia());
  coreAdminSession.set({
    accessToken: 'access',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'qa',
  });
  state.route = reactive({
    path: '/parent/homework',
    fullPath: '/parent/homework',
    meta: { parentSection: 'homework' },
    query: { child: second.id, organization: second.organizationId },
  });
  vi.mocked(parentApi.context).mockResolvedValue(context);
});
afterEach(() => {
  wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
  coreAdminSession.clear();
});

describe('parent child navigation', () => {
  it('keeps names and family tools scoped to the selected child and effective grants', async () => {
    state.route = reactive({
      path: '/parent/messages',
      fullPath: '/parent/messages',
      name: 'education-parent-messages',
      meta: { parentSection: 'messages' },
      query: { child: first.id, organization: first.organizationId },
    });
    vi.mocked(parentApi.context).mockResolvedValueOnce({
      ...context,
      displayName: '',
      children: [{ ...first, name: '' }, second],
    });
    const wrapper = open();
    await flushPromises();
    const portal = wrapper.getComponent(EducationPortalLayout);
    const missing = i18n.global.t('common.nameMissing');
    expect(portal.props('identity')).toBe(missing);
    expect(portal.props('selector')?.options[0]?.label).toBe(`${missing} · School A`);
    expect(wrapper.text()).not.toContain(first.id);
    expect(wrapper.text()).not.toContain(first.personId);
    expect(wrapper.find('router-view-stub').exists()).toBe(false);
    expect(wrapper.text()).toContain(i18n.global.t('common.accessDeniedTitle'));
    expect(portal.props('items').some((item) => item.routeName === 'messages')).toBe(false);
    grants.value = ['chat.use', 'notifications.use'];
    await flushPromises();
    expect(wrapper.find('router-view-stub').exists()).toBe(true);
    expect(portal.props('items').find((item) => item.routeName === 'messages')?.to).toEqual({
      path: '/parent/messages',
      query: { child: first.id, organization: first.organizationId },
    });
    expect(
      portal.props('groups')[0]?.links.find((item) => item.routeName === 'notifications')?.to,
    ).toEqual({
      path: '/parent/notifications',
      query: { child: first.id, organization: first.organizationId },
    });
    grants.value = ['notifications.use'];
    await flushPromises();
    expect(wrapper.find('router-view-stub').exists()).toBe(false);
    expect(useParentWorkspace().child?.id).toBe(first.id);
  });
  it('honors a cross-organization notification link before rendering child content', async () => {
    const wrapper = open();
    await flushPromises();
    expect(useParentWorkspace().selectedKey).toBe(parentChildKey(second));
    expect((wrapper.find('select').element as HTMLSelectElement).value).toBe(
      parentChildKey(second),
    );
    expect(wrapper.find('router-view-stub').exists()).toBe(true);
  });
  it('keeps the mounted child view during an unchanged background context refresh', async () => {
    const wrapper = open();
    await flushPromises();
    const workspace = useParentWorkspace();
    const routeView = wrapper.get('router-view-stub').element;
    const revision = workspace.revision;
    let resolveContext!: (value: ParentContext) => void;
    vi.mocked(parentApi.context).mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          resolveContext = resolve;
        }),
    );

    const refresh = workspace.loadContext(parentChildKey(second));
    await flushPromises();
    expect(wrapper.get('router-view-stub').element).toBe(routeView);
    expect(workspace.child?.id).toBe(second.id);
    resolveContext({ ...context, children: [first, { ...second, name: 'Updated child name' }] });
    await refresh;
    await flushPromises();
    expect(workspace.child?.name).toBe('Updated child name');
    expect(workspace.revision).toBe(revision);
    expect(wrapper.get('router-view-stub').element).toBe(routeView);
  });
  it('removes the mounted child view if background revalidation denies the context', async () => {
    const wrapper = open();
    await flushPromises();
    expect(wrapper.find('router-view-stub').exists()).toBe(true);
    const workspace = useParentWorkspace();
    vi.mocked(parentApi.context).mockRejectedValueOnce(new Error('Access denied'));

    await workspace.loadContext(parentChildKey(second));
    await flushPromises();
    expect(workspace.child).toBeNull();
    expect(workspace.context).toBeNull();
    expect(wrapper.find('router-view-stub').exists()).toBe(false);
  });
  it('keeps the newer authorized child route when an older context request completes', async () => {
    const route = state.route as { query: { child: string; organization: string } };
    route.query = { child: first.id, organization: first.organizationId };
    let resolveContext!: (value: ParentContext) => void;
    const pending = new Promise<ParentContext>((resolve) => {
      resolveContext = resolve;
    });
    vi.mocked(parentApi.context).mockReturnValueOnce(pending);
    const wrapper = open();

    route.query = { child: second.id, organization: second.organizationId };
    resolveContext({ ...context, children: [second] });
    await flushPromises();

    expect(useParentWorkspace().child?.id).toBe(second.id);
    expect(wrapper.find('router-view-stub').exists()).toBe(true);
  });
  it('keeps another child hidden when the requested child is inaccessible', async () => {
    state.route = reactive({
      path: '/parent/homework',
      fullPath: '/parent/homework',
      meta: { parentSection: 'homework' },
      query: { child: 'unlinked-child', organization: second.organizationId },
    });
    const wrapper = open();
    await flushPromises();
    expect(useParentWorkspace().selectedKey).toBe('');
    expect(useParentWorkspace().child).toBeNull();
    expect(wrapper.find('router-view-stub').exists()).toBe(false);
    expect(wrapper.text()).toContain('education.parentChildUnavailable');
  });
  it('drops message links on a child switch and retains the old child when navigation is cancelled', async () => {
    state.route = reactive({
      path: '/parent/messages',
      fullPath: '/parent/messages',
      meta: { parentSection: 'messages' },
      query: {
        child: second.id,
        organization: second.organizationId,
        thread: 'old-room',
        messageId: 'old-message',
      },
    });
    state.push.mockResolvedValueOnce({ type: 4 });
    const wrapper = open();
    await flushPromises();
    await wrapper.find('select').setValue(parentChildKey(first));
    await flushPromises();
    expect(state.push.mock.calls[0]?.[0]).toStrictEqual({
      path: '/parent/messages',
      query: { child: first.id, organization: first.organizationId },
    });
    expect(useParentWorkspace().child?.id).toBe(second.id);
  });

  it('updates navigation history on a child change and follows Back to the earlier child', async () => {
    const wrapper = open();
    await flushPromises();
    await wrapper.find('select').setValue(parentChildKey(first));
    await flushPromises();
    expect(state.push).toHaveBeenCalledWith({
      path: '/parent/homework',
      query: { child: first.id, organization: first.organizationId },
    });
    expect(useParentWorkspace().child?.id).toBe(first.id);
    (state.route as { query: { child: string; organization: string } }).query = {
      child: first.id,
      organization: first.organizationId,
    };
    await flushPromises();
    (state.route as { query: { child: string; organization: string } }).query = {
      child: second.id,
      organization: second.organizationId,
    };
    await flushPromises();
    expect(useParentWorkspace().child?.id).toBe(second.id);
  });
});
