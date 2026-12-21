import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { i18n } from '@/shared/i18n';
import type { Student } from './educationTypes';
import { educationApi } from './api';
import PeopleView from './PeopleView.vue';

vi.mock('./workspace', () => ({
  useEducationWorkspace: () => ({ organizationId: 'school-a', revision: 0 }),
}));

afterEach(() => {
  coreAdminSession.clear();
  vi.restoreAllMocks();
});

it('opens a searched student page from the URL and resets its offset for a new name', async () => {
  coreAdminSession.set({
    accessToken: 'teacher',
    refreshToken: 'refresh',
    sessionId: 'teacher',
    accessExpiresAt: '',
    sessionExpiresAt: '',
  });
  const student = (name: string, id: string): Student => ({
    id,
    name,
    personId: id,
    createdAt: '2026-03-08T12:00:00Z',
  });
  const list = vi
    .spyOn(educationApi, 'students')
    .mockResolvedValueOnce({
      items: [student('Alpha student', 'alpha'), student('', 'private-student')],
      limit: 50,
      offset: 50,
      nextOffset: null,
    })
    .mockResolvedValueOnce({
      items: [student('Beta student', 'beta')],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/people', component: PeopleView },
      { path: '/students/:id', component: { render: () => null } },
      { path: '/devices', component: { render: () => null } },
    ],
  });
  await router.push('/people?search=alpha&offset=50');
  const wrapper = mount(PeopleView, { global: { plugins: [router, createPinia(), i18n] } });
  try {
    await flushPromises();
    expect(list).toHaveBeenNthCalledWith(1, 'school-a', 50, expect.any(AbortSignal), 'alpha');
    expect(wrapper.text()).toContain('Alpha student');
    expect(wrapper.get('a[href="/students/private-student"]').text()).toBe(
      i18n.global.t('common.nameMissing'),
    );
    expect(wrapper.text()).not.toContain('private-student');
    const field = wrapper.get<HTMLInputElement>('#education-people-search');
    await field.setValue('beta');
    await field.trigger('keydown', { key: 'Enter' });
    await flushPromises();
    expect(router.currentRoute.value.query).toEqual({ search: 'beta' });
    expect(list).toHaveBeenNthCalledWith(2, 'school-a', 0, expect.any(AbortSignal), 'beta');
    expect(wrapper.text()).toContain('Beta student');
    expect(wrapper.text()).not.toContain('Alpha student');
  } finally {
    wrapper.unmount();
  }
});
