import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { usePlatformSession } from '@/core/auth/platformSession';
import AppLayout from '@/app/layouts/AppLayout.vue';
import { defineComponent, h, nextTick, ref } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { Calendar, TransferHorizontal } from '@/shared/ui/icons';
import AppWorkspaceSidebar from '@/app/layouts/AppWorkspaceSidebar.vue';
import type { WorkspaceSidebar } from '@/app/layouts/AppWorkspaceSidebar.vue';
import type { PropType } from 'vue';
import EducationPortalLayout from './EducationPortalLayout.vue';

describe('EducationPortalLayout', () => {
  it('keeps the route query and delegates profile and session actions to the workspace shell', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAdminAuthStore();
    auth.status = 'authenticated';
    auth.identity = {
      account: { id: 'account', personId: 'parent' },
      sessionId: 'session', roles: ['education.parent'], permissions: [],
      locale: 'en-US', timezone: 'UTC',
    };
    vi.spyOn(auth, 'logout').mockResolvedValue();
    const logout = vi.spyOn(usePlatformSession(), 'logout');
    const desktop = ref(true);
    const shell = defineComponent({
      props: {
        showCoreProfile: Boolean,
        sessionAction: Object,
        sidebar: { type: Object as PropType<WorkspaceSidebar>, required: true },
      },
      emits: ['signOut'],
      setup(props, { slots }) {
        return () =>
          h('main', [
            desktop.value
              ? h(AppWorkspaceSidebar, {
                  sidebar: props.sidebar,
                  activeRoute: props.sidebar.activeRoute ?? '',
                  collapsed: false,
                })
              : null,
            slots['header-actions']?.({ desktop: desktop.value }),
            slots['page-context']?.(),
            slots.default?.({ desktop: desktop.value }),
          ]);
      },
    });
    const ready = ref(true);
    const childLabel = ref('First');
    const onSelect = vi.fn();
    const query = { child: 'child-1', organization: 'school-1' };
    const portal = defineComponent({
      setup: () => () => h(EducationPortalLayout, {
        mainId: 'parent-main',
        sidebarId: 'parent',
        home: { path: '/parent/diary', query },
        items: [
          {
            routeName: 'diary',
            label: 'Diary',
            icon: Calendar,
            to: { path: '/parent/diary', query },
          },
        ],
        groups: [
          {
            key: 'context',
            title: 'Context',
            links: [
              {
                routeName: 'education-contexts',
                label: 'Switch context',
                icon: TransferHorizontal,
              },
            ],
          },
        ],
        activeRoute: 'diary',
        label: 'Parent cabinet',
        identity: ready.value ? 'Parent' : null,
        contextReady: ready.value,
        selector: ready.value ? {
          id: 'child-picker',
          label: 'Choose a child',
          value: 'one',
          options: [{ value: 'one', label: childLabel.value }, { value: 'two', label: 'Second' }],
        } : undefined,
        onSelect,
        loading: !ready.value,
      }, {
        default: () => h(AppPage, null, { header: () => h(AppPageHeader, { title: 'Diary' }) }),
      }),
    });
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/education/contexts', name: 'education-contexts', component: {} },
        { path: '/parent/diary', component: portal, meta: { requiresEducationAuth: true } },
        ...['catalog', 'settings', 'workspace-modules', 'education-login'].map((name) => ({
          path: '/' + name, name, component: {},
        })),
        {
          path: '/parent/interface/appearance',
          name: 'parent-interface-appearance',
          component: {},
        },
      ],
    });
    await router.push({ path: '/parent/diary', query });
    const wrapper = mount(AppLayout, {
      global: {
        plugins: [pinia, router, i18n],
        stubs: {
          AppWorkspaceShell: shell,
          WorkspaceShellControls: true,
        },
      },
    });

    try {
      await flushPromises();
      expect(wrapper.get('a[aria-current="page"]').attributes('href')).toBe(
        '/parent/diary?child=child-1&organization=school-1',
      );
      expect(wrapper.get('a[href="/education/contexts"]').isVisible()).toBe(true);
      expect(wrapper.findAll('.app-page')).toHaveLength(1);
      expect(wrapper.findAll('h1').map((heading) => heading.text())).toEqual(['Diary']);
      const workspaceShell = wrapper.getComponent(shell);
      expect(workspaceShell.props('showCoreProfile')).toBe(true);
      expect(workspaceShell.props('sessionAction')).toEqual({ kind: 'signOut' });

      desktop.value = false;
      await nextTick();
      expect(wrapper.find('a[href="/education/contexts"]').exists()).toBe(false);
      const picker = wrapper.get('#child-picker');
      await picker.trigger('click');
      await flushPromises();
      expect(picker.attributes('aria-expanded')).toBe('true');
      childLabel.value = 'Updated';
      await flushPromises();
      expect(wrapper.get('#child-picker').element).toBe(picker.element);
      expect(picker.text()).toContain('Updated');
      expect(picker.attributes('aria-expanded')).toBe('true');
      const sibling = document.querySelector<HTMLElement>('[data-menu-id="two"]');
      expect(sibling).toBeTruthy();
      sibling!.click();
      await flushPromises();
      expect(onSelect).toHaveBeenCalledExactlyOnceWith('two');
      ready.value = false;
      await flushPromises();
      expect(wrapper.findAll('.app-page')).toHaveLength(1);
      expect(wrapper.findAll('h1').map((heading) => heading.text())).toEqual(['Parent cabinet']);
      workspaceShell.vm.$emit('signOut');
      expect(logout).toHaveBeenCalledTimes(1);
      expect(auth.logout).toHaveBeenCalledTimes(1);
      await flushPromises();
      expect(router.currentRoute.value.name).toBe('education-login');
    } finally {
      wrapper.unmount();
    }
  });
});
