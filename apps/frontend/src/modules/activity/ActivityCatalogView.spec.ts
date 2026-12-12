import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { formatPercent } from '@/shared/formatting/number';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { chatApi } from '@/modules/chat/chatApi';
import { activityApi, type ActivityItem } from './activityApi';
import ActivityCatalogView from './ActivityCatalogView.vue';

it('shows published percentage points and follows the server offset without refetching analytics', async () => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/activities', component: ActivityCatalogView }],
  });
  await router.push('/activities');
  vi.spyOn(chatApi, 'listOrganizations').mockResolvedValue({
    items: [{ id: 'org', name: 'Test organization' }],
    personId: 'teacher',
  });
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
  const item: ActivityItem = {
    id: 'item',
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
  const list = vi
    .spyOn(activityApi, 'listActivities')
    .mockResolvedValueOnce({ items: [item], offset: 0, limit: 24, nextOffset: 24 })
    .mockResolvedValueOnce({
      items: [{ ...item, id: 'next', title: 'Next page' }],
      offset: 24,
      limit: 24,
      nextOffset: null,
    });
  const wrapper = mount(ActivityCatalogView, { global: { plugins: [i18n, router] } });
  try {
    await flushPromises();
    const page = wrapper.getComponent(AppCollectionPage);
    expect(page.props('nextOffset')).toBe(24);
    expect(wrapper.text()).toContain('First page');
    expect(wrapper.findAll('.uact-stat strong').map((e) => e.element.textContent)).toEqual([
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
    vi.restoreAllMocks();
  }
});
