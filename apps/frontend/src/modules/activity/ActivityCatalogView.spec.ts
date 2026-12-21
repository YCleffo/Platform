import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { formatPercent } from '@/shared/formatting/number';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { createPinia, disposePinia } from 'pinia';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { actT } from './activityI18n';
import ActivityStudioView from './ActivityStudioView.vue';
import { activityApi, type ActivityItem } from './activityApi';
import ActivityCatalogView from './ActivityCatalogView.vue';

const item: ActivityItem = {
  id: 'item',
  authorPersonId: 'teacher',
  title: 'First page',
  description: '',
  pluginCode: 'platform-typing',
  pluginTitle: 'Typing',
  category: 'typing',
  status: 'PUBLISHED',
  visibility: 'organization',
  tags: [],
  activeVersionId: 'v1',
  versionNumber: 1,
  timeLimitSeconds: null,
  passingScorePercent: 60,
  maxAttempts: 2,
  updatedAt: '2026-12-12T00:00:00Z',
};

let pinia: ReturnType<typeof createPinia>;
beforeEach(() => {
  coreAdminSession.set({
    accessToken: 'access',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'activities',
  });
  pinia = createPinia();
  const auth = useAdminAuthStore(pinia);
  auth.status = 'authenticated';
  auth.identity = {
    account: { id: 'account', personId: 'teacher' },
    roles: [],
    permissions: ['activity.use'],
    locale: 'en-US',
    timezone: 'UTC',
    sessionId: 'activities',
  };
  vi.spyOn(workspaceApi, 'listOperations').mockResolvedValue({
    items: [],
    activeCount: 0,
    total: 0,
  });
  useOperationsCenter(pinia).setOrganizationId('org');
});
afterEach(() => {
  disposePinia(pinia);
  coreAdminSession.clear();
  vi.restoreAllMocks();
});

it('shows published percentage points and follows the server offset without refetching analytics', async () => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/activities', component: ActivityCatalogView }],
  });
  await router.push('/activities');
  const analytics = vi.spyOn(activityApi, 'analytics').mockResolvedValue({
    summary: {
      totalAttempts: 3,
      completedAttempts: 2,
      passedAttempts: 1,
      averagePercentage: '72.25',
      bestPercentage: '88.5',
    },
    recentAttempts: [],
  });
  const list = vi
    .spyOn(activityApi, 'listActivities')
    .mockResolvedValueOnce({ items: [item], offset: 0, limit: 24, nextOffset: 24 })
    .mockResolvedValueOnce({
      items: [{ ...item, id: 'next', title: 'Next page' }],
      offset: 24,
      limit: 24,
      nextOffset: null,
    });
  const wrapper = mount(ActivityCatalogView, { global: { plugins: [pinia, i18n, router] } });
  try {
    await flushPromises();
    const page = wrapper.getComponent(AppCollectionPage);
    expect(page.props('nextOffset')).toBe(24);
    expect(wrapper.text()).toContain('First page');
    expect(wrapper.text()).toContain(actT('runNow'));
    expect(wrapper.text()).not.toContain(actT('newActivity'));
    expect(wrapper.text()).not.toContain(actT('openStudio'));
    expect(wrapper.text()).not.toContain(actT('duplicate'));
    expect(wrapper.findAll('.app-metric-card__value').map((e) => e.element.textContent)).toEqual([
      '3',
      '2',
      formatPercent(72.25, i18n.global.locale.value),
      formatPercent(88.5, i18n.global.locale.value),
    ]);
    page.vm.$emit('update:offset', 24);
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith(
      'org',
      { offset: 24, limit: 24 },
      expect.any(AbortSignal),
    );
    expect(page.props('nextOffset')).toBeNull();
    expect(wrapper.text()).toContain('Next page');
    expect(wrapper.text()).not.toContain('First page');
    expect(analytics).toHaveBeenCalledOnce();
  } finally {
    wrapper.unmount();
  }
});

async function studio(id?: string) {
  const auth = useAdminAuthStore(pinia);
  auth.identity!.permissions.push('activity.create');
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      {
        path: '/activities/studio',
        name: 'universal-activity-studio',
        component: ActivityStudioView,
      },
      {
        path: '/activities/studio/:activityId',
        name: 'universal-activity-studio-edit',
        component: ActivityStudioView,
        props: true,
      },
    ],
  });
  await router.push(id ? '/activities/studio/' + id : '/activities/studio');
  const wrapper = mount(RouterView, { global: { plugins: [pinia, i18n, router] } });
  await flushPromises();
  return { wrapper, auth, router, ops: useOperationsCenter(pinia) };
}

it('preserves the server content and revision when editing metadata, then drops the form when access is revoked', async () => {
  const existing = {
    ...item,
    status: 'DRAFT' as const,
    content: { tasks: [1] },
    config: { mode: 'custom' },
  };
  const get = vi.spyOn(activityApi, 'getActivity').mockResolvedValue(existing);
  const update = vi
    .spyOn(activityApi, 'updateActivity')
    .mockResolvedValue({ ...existing, title: 'Revised' });
  const { wrapper, auth } = await studio(existing.id);
  try {
    expect(get).toHaveBeenCalledOnce();
    await wrapper.get('input#uact-title').setValue('Revised');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(update).toHaveBeenCalledOnce();
    expect(update).toHaveBeenCalledWith('org', 'item', {
      title: 'Revised',
      description: '',
      passingScorePercent: 60,
      timeLimitSeconds: null,
      publish: false,
      expectedUpdatedAt: existing.updatedAt,
    });
    auth.identity!.permissions = ['activity.use'];
    await flushPromises();
    expect(wrapper.find('form').exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
});

it('loads an existing assessment once and keeps the original timer, visibility and answer keys on a title edit', async () => {
  const existing = {
    ...item,
    pluginCode: 'platform-assessment',
    status: 'DRAFT' as const,
    timeLimitSeconds: 30,
    visibility: 'private',
    config: { examOnly: false },
    content: {
      questions: [
        {
          id: 'one',
          type: 'short_text',
          points: 2,
          prompt: 'Question A',
          answerKey: 'value',
          explanation: 'why',
        },
      ],
    },
  };
  const get = vi.spyOn(activityApi, 'getActivity').mockResolvedValue(existing);
  const update = vi
    .spyOn(activityApi, 'updateActivity')
    .mockResolvedValue({ ...existing, title: 'Renamed' });
  const { wrapper } = await studio(existing.id);
  try {
    expect(get).toHaveBeenCalledOnce();
    expect(wrapper.findAll('.edu-question-card')).toHaveLength(1);
    const title = wrapper
      .findAll('input')
      .find((input) => (input.element as HTMLInputElement).value === existing.title);
    expect(title).toBeDefined();
    await title!.setValue('Renamed');
    const save = wrapper.findAll('button').find((btn) => btn.text() === actT('saveDraft'));
    await save!.trigger('click');
    await flushPromises();
    expect(update).toHaveBeenCalledOnce();
    expect(update).toHaveBeenCalledWith(
      'org',
      existing.id,
      expect.objectContaining({
        title: 'Renamed',
        timeLimitSeconds: 30,
        expectedUpdatedAt: existing.updatedAt,
      }),
    );
    const changes = update.mock.calls[0]![2];
    expect(changes).not.toHaveProperty('content');
    expect(changes).not.toHaveProperty('visibility');
    expect(changes.config).not.toHaveProperty('examOnly');
    expect(changes.config).not.toHaveProperty('openPractice');
  } finally {
    wrapper.unmount();
  }
});

it('does not edit an unauthorized assessment or accept a stale response after changing organizations', async () => {
  let complete!: (item: ActivityItem) => void;
  const get = vi
    .spyOn(activityApi, 'getActivity')
    .mockReturnValueOnce(
      new Promise((resolve) => {
        complete = resolve;
      }),
    )
    .mockResolvedValueOnce({ ...item, authorPersonId: 'other', title: 'Private' });
  const { wrapper, ops } = await studio(item.id);
  try {
    const signal = get.mock.calls[0]![2];
    ops.setOrganizationId('other-org');
    await flushPromises();
    expect(signal?.aborted).toBe(true);
    expect(get).toHaveBeenLastCalledWith('other-org', item.id, expect.any(AbortSignal));
    complete(item);
    await flushPromises();
    expect(wrapper.find('form').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Private');
    expect(wrapper.text()).not.toContain(item.title);
  } finally {
    wrapper.unmount();
  }
});

it('ignores a delayed save from the previous organization instead of redirecting a fresh editor', async () => {
  vi.spyOn(activityApi, 'listPlugins').mockResolvedValue({
    items: [
      {
        code: item.pluginCode,
        title: item.pluginTitle,
        category: item.category,
        version: 1,
        capabilities: [],
        configSchema: {},
        defaultConfig: {},
      },
    ],
  });
  let complete!: (item: ActivityItem) => void;
  const create = vi.spyOn(activityApi, 'createActivity').mockReturnValueOnce(
    new Promise((resolve) => {
      complete = resolve;
    }),
  );
  const { wrapper, ops, router } = await studio();
  try {
    await wrapper.get('input#uact-title').setValue('Pending');
    const form = wrapper.get('form');
    await form.trigger('submit');
    await form.trigger('submit');
    expect(create).toHaveBeenCalledOnce();
    ops.setOrganizationId('other-org');
    await flushPromises();
    expect((wrapper.get('input#uact-title').element as HTMLInputElement).value).toBe('');
    complete(item);
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('universal-activity-studio');
    expect(wrapper.text()).not.toContain('Pending');
  } finally {
    wrapper.unmount();
  }
});
