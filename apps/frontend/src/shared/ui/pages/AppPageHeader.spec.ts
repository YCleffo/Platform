import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick, ref } from 'vue';
import { createI18n } from 'vue-i18n';
import { createMemoryHistory, createRouter } from 'vue-router';
import en from '@/shared/i18n/messages/en';
import AppPageHeader from './AppPageHeader.vue';
import { registerPageHeading, shellPageLabel } from './pageHeading';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });
const router = createRouter({
  history: createMemoryHistory(),
  routes: [{ path: '/', name: 'home', component: { template: '<div />' } }],
});

function mountHeader(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
  return mount(AppPageHeader, {
    props: { title: 'Students', ...props },
    slots,
    global: { plugins: [i18n, router] },
  });
}

describe('AppPageHeader', () => {
  it('keeps the title, metadata and actions without a prose subtitle', () => {
    const wrapper = mountHeader(
      {},
      {
        status: '<span>Active</span>',
        meta: '<span>42 people</span>',
        actions: '<button>Create</button>',
      },
    );
    expect(wrapper.get('h1').text()).toBe('Students');
    expect(wrapper.find('p').exists()).toBe(false);
    expect(wrapper.text()).toContain('Active');
    expect(wrapper.text()).toContain('42 people');
    expect(wrapper.get('button').text()).toBe('Create');
  });

  it('supports a secondary heading level and a title hook', () => {
    const wrapper = mountHeader({ headingLevel: 2, titleClass: 'page-title' });
    expect(wrapper.find('h1').exists()).toBe(false);
    expect(wrapper.get('h2').classes()).toContain('page-title');
  });

  it('visually hides a redundant heading without hiding actions or optional help', () => {
    const wrapper = mountHeader(
      { titleVisuallyHidden: true, help: 'How enrollment works' },
      { actions: '<button>Create</button>' },
    );
    expect(wrapper.get('h1').text()).toBe('Students');
    expect(wrapper.get('h1').classes()).toContain('visually-hidden');
    expect(wrapper.classes()).not.toContain('visually-hidden');
    expect(wrapper.get('.app-page-header__actions').text()).toContain('Create');
    expect(wrapper.find('button[aria-label="Help: Students"]').exists()).toBe(true);
    expect(wrapper.text()).not.toContain('How enrollment works');
  });

  it('only hides the primary heading that repeats the current shell label', async () => {
    const label = ref('Students');
    const wrapper = mount(AppPageHeader, {
      props: { title: 'Students' },
      slots: { actions: '<button>Create</button>' },
      global: { plugins: [i18n, router], provide: { [shellPageLabel]: label } },
    });

    expect(wrapper.get('h1').classes()).toContain('visually-hidden');
    expect(wrapper.get('h1').attributes('aria-hidden')).toBeUndefined();
    expect(wrapper.get('button').text()).toBe('Create');

    label.value = 'Education';
    await nextTick();
    expect(wrapper.get('h1').classes()).not.toContain('visually-hidden');
  });

  it('publishes the live primary title even when the heading is visually hidden', async () => {
    const unregister = vi.fn();
    const register = vi.fn().mockReturnValue(unregister);
    const wrapper = mount(AppPageHeader, {
      props: { title: 'Students', titleVisuallyHidden: true },
      global: { plugins: [i18n, router], provide: { [registerPageHeading]: register } },
    });

    try {
      expect(register).toHaveBeenCalledOnce();
      const title = register.mock.calls[0]?.[0];
      expect(title?.value).toBe('Students');
      await wrapper.setProps({ title: 'Families' });
      expect(title?.value).toBe('Families');
      await wrapper.setProps({ headingLevel: 2 });
      expect(unregister).toHaveBeenCalledOnce();
      expect(register).toHaveBeenCalledOnce();
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps description, context and menu out of the route heading', () => {
    const wrapper = mountHeader(
      {},
      {
        description: '<p>Current enrollment</p>',
        meta: '<span>Autumn group</span>',
        menu: '<button>More</button>',
      },
    );
    expect(wrapper.findAll('h1').map((heading) => heading.text())).toEqual(['Students']);
    expect(wrapper.get('.app-page-header__description').text()).toBe('Current enrollment');
    expect(wrapper.get('.app-page-header__meta').text()).toBe('Autumn group');
    expect(wrapper.get('.app-page-header__actions button').text()).toBe('More');
  });
});
