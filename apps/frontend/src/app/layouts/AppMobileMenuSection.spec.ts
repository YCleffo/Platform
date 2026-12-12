import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';
import { LayoutGrid } from '@/shared/ui/icons';
import AppMobileMenuSection from './AppMobileMenuSection.vue';

describe('AppMobileMenuSection', () => {
  it('keeps the current section and closes the menu only for ordinary navigation', async () => {
    const component = { template: '<main />' };
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', name: 'home', component },
        { path: '/people', name: 'people', component },
        { path: '/people/:id', name: 'person', component },
      ],
    });
    await router.push('/people/example');
    const wrapper = mount(AppMobileMenuSection, {
      props: {
        label: 'Primary navigation',
        activeRoute: 'people',
        links: [
          { routeName: 'home', label: 'Home', icon: LayoutGrid },
          { routeName: 'people', label: 'People', icon: LayoutGrid },
          {
            routeName: 'person',
            to: { name: 'person', params: { id: 'example' } },
            label: 'Person',
            icon: LayoutGrid,
          },
        ],
      },
      global: { plugins: [router] },
    });
    try {
      const current = wrapper.findAll('a[aria-current="page"]');
      expect(current.map((link) => link.attributes('href'))).toEqual(['/people']);
      const home = wrapper.get('a[href="/"]');
      await home.trigger('click', { ctrlKey: true });
      await home.trigger('click', { metaKey: true });
      await home.trigger('click', { button: 1 });
      expect(wrapper.emitted('select')).toBeUndefined();
      expect(router.currentRoute.value.name).toBe('person');
      await home.trigger('click');
      await flushPromises();
      expect(wrapper.emitted('select')).toHaveLength(1);
      expect(router.currentRoute.value.name).toBe('home');
    } finally {
      wrapper.unmount();
    }
  });
});
