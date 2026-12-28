import { createPinia } from 'pinia';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import { afterEach, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import ResourceTable from './ResourceTable.vue';
import { coreResources } from './catalog';

const permissions = vi.hoisted(() => new Set(['core.persons.read']));
vi.mock('@/core/admin/adminAuthStore', () => ({
  useAdminAuthStore: () => ({
    can: (permission: string) => permissions.has(permission),
    roles: [],
  }),
}));
afterEach(() => {
  vi.restoreAllMocks();
  permissions.delete('core.privacy.requests.manage');
});

it('uses an unambiguous directory caption in cells and action labels even without a display name', async () => {
  const items = ['First', 'First', ''].map((givenName, index) => ({
    id: '01900000-0000-7000-8000-00000000001' + index,
    displayName: null,
    givenName,
    familyName: givenName ? 'Last' : '',
    status: 'active',
  }));
  vi.spyOn(coreAdminHttp, 'get').mockResolvedValue({
    items,
    pagination: { total: 3, limit: 50, offset: 0 },
  });
  const wrapper = mount(ResourceTable, {
    props: { config: coreResources.find((resource) => resource.key === 'persons')! },
    global: { plugins: [createPinia(), i18n] },
  });
  try {
    await flushPromises();
    for (const item of items) {
      const row = wrapper.get(`[data-row-key="${item.id}"]`);
      const caption = item.givenName ? 'First Last · ' + item.id : item.id;
      expect(row.text()).toContain(caption);
      expect(row.get('[data-context-trigger]').attributes('aria-label')).toContain(caption);
    }
  } finally {
    wrapper.unmount();
  }
});

it.each(['resource-details', 'person.detail'])(
  'loads offline notices with both permissions via %s',
  async (action) => {
    for (const authorized of [false, true]) {
      if (authorized) permissions.add('core.privacy.requests.manage');
      const row = {
        id: '01900000-0000-7000-8000-000000000011',
        displayName: 'Synthetic',
        status: 'active',
      };
      const path = '/core/persons/' + row.id;
      const request = vi.spyOn(coreAdminHttp, 'get').mockImplementation(async (url) => {
        if (url === path) return row;
        if (url === path + '/collection-notices') return { items: [] };
        return { items: [row], pagination: { total: 1, limit: 50, offset: 0 } };
      });
      const wrapper = mount(ResourceTable, {
        attachTo: document.body,
        props: { config: coreResources.find((resource) => resource.key === 'persons')! },
        global: { plugins: [createPinia(), i18n] },
      });
      try {
        await flushPromises();
        await wrapper.get('[data-row-key] [data-context-trigger]').trigger('click');
        await new DOMWrapper(document.body)
          .get('[role="menuitem"][data-menu-id="' + action + '"]')
          .trigger('click');
        await flushPromises();
        if (action === 'person.detail') {
          wrapper.getComponent(AppFormDialog).vm.$emit('submit');
          await flushPromises();
          expect(request.mock.calls.some(([url]) => url === path)).toBe(true);
        }
        expect(
          request.mock.calls.filter(([url]) => url === path + '/collection-notices'),
        ).toHaveLength(authorized ? 1 : 0);
        expect(
          request.mock.calls.some(([url]) => url === '/auth/me/privacy/collection-notices'),
        ).toBe(false);
      } finally {
        wrapper.unmount();
        request.mockRestore();
      }
    }
  },
);
