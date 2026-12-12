import { mount } from '@vue/test-utils';
import { defineComponent, h, nextTick, ref } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import { describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import EducationPortalLayout from './EducationPortalLayout.vue';

const auth = vi.hoisted(() => ({ logout: vi.fn() }));
vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => auth }));

describe('EducationPortalLayout', () => {
  it('keeps the route query and delegates profile and session actions to the workspace shell', async () => {
    const desktop = ref(true);
    const shell = defineComponent({
      props: { showCoreProfile: Boolean, sessionAction: Object },
      emits: ['signOut'],
      setup(_, { slots }) {
        return () =>
          h('main', [
            slots['header-context']?.({ desktop: desktop.value }),
            slots['header-actions']?.({ desktop: desktop.value }),
          ]);
      },
    });
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/education/contexts', name: 'education-contexts', component: {} },
        { path: '/parent/diary', component: {} },
      ],
    });
    const query = { child: 'child-1', organization: 'school-1' };
    await router.push({ path: '/parent/diary', query });
    const wrapper = mount(EducationPortalLayout, {
      props: {
        mainId: 'parent-main',
        items: [],
        groups: [],
        activeRoute: 'diary',
        tabs: [{ value: 'diary', label: 'Diary', to: { path: '/parent/diary', query } }],
        label: 'Parent cabinet',
      },
      global: {
        plugins: [router, i18n],
        stubs: {
          AppWorkspaceShell: shell,
          WorkspaceShellControls: true,
        },
      },
    });

    try {
      expect(wrapper.get('a[aria-current="page"]').attributes('href')).toBe(
        '/parent/diary?child=child-1&organization=school-1',
      );
      expect(wrapper.get('a[href="/education/contexts"]').isVisible()).toBe(true);
      const workspaceShell = wrapper.getComponent(shell);
      expect(workspaceShell.props('showCoreProfile')).toBe(true);
      expect(workspaceShell.props('sessionAction')).toEqual({ kind: 'signOut' });
      workspaceShell.vm.$emit('signOut');
      expect(auth.logout).toHaveBeenCalledTimes(1);

      desktop.value = false;
      await nextTick();
      expect(wrapper.find('a[href="/education/contexts"]').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });
});
