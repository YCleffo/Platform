import { afterEach, describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { nextTick } from 'vue';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { createAppRouter } from '@/app/router';
import { educationRoutes } from '@/modules/education/routes';
import { i18n } from '@/shared/i18n';
import PublicLayout from './PublicLayout.vue';

const router = createRouter({
  history: createMemoryHistory(),
  routes: [{ path: '/', name: 'catalog', component: { template: '<div>Catalog</div>' } }],
});

describe('PublicLayout', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  it.each([false, true])(
    'presents the available workflows without signing in (Education %s)',
    async (education) => {
      const pinia = createPinia();
      setActivePinia(pinia);
      const appRouter = createAppRouter(createMemoryHistory(), education ? educationRoutes : []);
      const original = i18n.global.locale.value;
      i18n.global.locale.value = 'ru';
      await appRouter.push('/platform');
      const wrapper = mount(RouterView, {
        attachTo: document.body,
        global: { plugins: [pinia, appRouter, i18n] },
      });
      try {
        expect(wrapper.findAll('main')).toHaveLength(1);
        expect(wrapper.findAll('h1').map((el) => el.text())).toEqual(['Общее пространство']);
        expect(wrapper.find('.app-auth-frame__card').exists()).toBe(false);
        for (const target of ['login', 'register', 'catalog', 'plans', 'legal']) {
          const { href } = appRouter.resolve({ name: target });
          expect(wrapper.find(`a[href="${href}"]`).exists(), target).toBe(true);
        }
        const tabs = wrapper.findAll('[role="tab"]');
        expect(tabs.map((tab) => tab.text())).toEqual(
          education ? ['Команда', 'Встреча', 'Занятие'] : ['Команда', 'Встреча'],
        );
        expect(wrapper.text().includes(i18n.global.t('platform.school'))).toBe(education);
        const headings = () =>
          wrapper.findAll('[role="tabpanel"]:not([hidden]) h2').map((el) => el.text());
        expect(headings()).toEqual(['Чаты', 'Диск', 'Поиск']);
        await tabs[0]!.trigger('keydown', { key: 'ArrowRight' });
        expect(tabs[1]!.attributes('aria-selected')).toBe('true');
        expect(headings()).toEqual(['Календарь', 'Звонок', 'Итоги']);
        if (education) {
          await tabs[2]!.trigger('click');
          expect(headings()).toEqual(['Расписание', 'Задания', 'Журнал']);
        }
        i18n.global.locale.value = 'en';
        await nextTick();
        expect(wrapper.get('h1').text()).toBe('Shared workspace');
        expect(headings()).toEqual(
          education ? ['Schedule', 'Assignments', 'Journal'] : ['Calendar', 'Call', 'Decisions'],
        );
        expect(appRouter.currentRoute.value.fullPath).toBe('/platform');
      } finally {
        wrapper.unmount();
        i18n.global.locale.value = original;
      }
    },
  );

  it('does not intercept contextmenu events so browser context menu remains available on login', async () => {
    const wrapper = mount(PublicLayout, {
      attachTo: document.body,
      global: {
        plugins: [router, i18n],
      },
    });

    try {
      const card = wrapper.get('.app-auth-frame__card').element;
      const event = new MouseEvent('contextmenu', { bubbles: true, cancelable: true });
      card.dispatchEvent(event);

      // Default browser behavior MUST NOT be prevented on auth/login pages
      expect(event.defaultPrevented).toBe(false);
      // No custom context menu should be rendered
      expect(document.querySelector('.app-context-menu')).toBeNull();
      expect(document.querySelector('[data-menu-id="settings"]')).toBeNull();
    } finally {
      wrapper.unmount();
    }
  });
});
