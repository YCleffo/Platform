import { describe, expect, it } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { h, nextTick, ref } from 'vue';
import { createI18n } from 'vue-i18n';
import { createMemoryHistory, createRouter, useRoute } from 'vue-router';
import en from '@/shared/i18n/messages/en';
import { provideHeaderSearch, useHeaderSearch } from '@/shared/navigation/headerSearch';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppCollectionPage from './AppCollectionPage.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

function mountCollection(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
  return mount(AppCollectionPage, {
    props: { title: 'People', label: 'People', ...props },
    slots,
    global: { plugins: [i18n] },
  });
}

describe('AppCollectionPage', () => {
  it('renders title, toolbar and content', () => {
    const wrapper = mountCollection({}, { toolbar: '<div>Toolbar</div>', default: '<p>Rows</p>' });
    expect(wrapper.get('h1').text()).toBe('People');
    expect(wrapper.text()).toContain('Toolbar');
    expect(wrapper.text()).toContain('Rows');
  });

  it('shares collection layout with a compact embedded preview without an extra heading', async () => {
    const wrapper = mountCollection(
      {
        headingLevel: 2,
        showHeader: false,
        compact: true,
        compactStates: true,
        showPagination: false,
      },
      { default: '<article>Preview rows</article>', footer: '<button>Open history</button>' },
    );
    expect(wrapper.classes()).toContain('app-page-content');
    expect(wrapper.classes()).toContain('app-page--compact');
    expect(wrapper.find('h1,h2').exists()).toBe(false);
    expect(wrapper.get('.app-page__footer').text()).toBe('Open history');
    expect(wrapper.find('.app-pagination').exists()).toBe(false);
    await wrapper.setProps({ showHeader: true, showPagination: true, total: 40 });
    expect(wrapper.get('h2').text()).toBe('People');
    expect(wrapper.get('.app-page__footer').find('.app-pagination').exists()).toBe(true);
    expect(wrapper.get('.app-page__footer').text()).toContain('Open history');
    await wrapper.setProps({ accessDenied: true });
    expect(wrapper.find('.app-page__footer').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Preview rows');
    wrapper.unmount();
  });

  it('constrains the body without moving the toolbar into it', async () => {
    const wrapper = mountCollection(
      {},
      { toolbar: '<button>Filter</button>', default: '<article>Rows</article>' },
    );
    const toolbar = wrapper.get('.app-page__toolbar');
    const filter = toolbar.get('button').element;
    expect(wrapper.find('.app-page__contained-body').exists()).toBe(false);
    await wrapper.setProps({ containedBody: true });
    const body = wrapper.get('.app-page__contained-body');
    expect(body.text()).toBe('Rows');
    expect(body.element.contains(filter)).toBe(false);
    expect(toolbar.get('button').element).toBe(filter);
    wrapper.unmount();
  });

  it('hides idle pagination but lets users return from an out-of-range page', async () => {
    const wrapper = mountCollection({ empty: 'No records', total: 0 });
    expect(wrapper.find('.app-pagination').exists()).toBe(false);
    expect(wrapper.find('.app-page__footer').exists()).toBe(false);
    await wrapper.setProps({ empty: null, total: 20 });
    expect(wrapper.find('.app-page__footer').exists()).toBe(false);
    await wrapper.setProps({ empty: 'No records', offset: 60, total: 20 });
    await wrapper.get('.app-pagination button').trigger('click');
    expect(wrapper.emitted('update:offset')).toEqual([[0]]);
    wrapper.unmount();
  });

  it('shows a search-empty state and emits clear-search', async () => {
    const wrapper = mountCollection({
      searchActive: true,
      searchEmpty: 'No matches',
      empty: 'No records',
    });
    expect(wrapper.text()).toContain('No matches');
    await wrapper.get('button').trigger('click');
    expect(wrapper.emitted('clear-search')).toHaveLength(1);
  });

  it('moves one local field to the mobile header and routes its empty result with the same query', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/people', name: 'people', component: { render: () => null } },
        { path: '/search', name: 'search', component: { render: () => null } },
      ],
    });
    await router.push('/people');
    const mobile = ref(false);
    const query = ref('');
    const Lookup = {
      setup() {
        const header = useHeaderSearch()!;
        return () =>
          h(
            AppCollectionPage,
            {
              title: 'People',
              searchActive: Boolean(query.value.trim()),
              searchEmpty: 'No matches',
            },
            {
              toolbar: () =>
                h(AppSearchField, {
                  id: 'test-local-search',
                  label: 'Search people',
                  headerSearch: 'local',
                  modelValue: query.value,
                  'onUpdate:modelValue': (value: string) => {
                    query.value = value;
                  },
                }),
              default: () => h('p', 'Page results'),
              navigation: () => h('button', { onClick: () => header.open() }, 'Open search'),
            },
          );
      },
    };
    const wrapper = mount(
      {
        setup() {
          const panel = provideHeaderSearch(
            useRoute(),
            () => true,
            () => mobile.value,
          );
          return () => h('div', [h('header', { ref: panel.target }), h(Lookup)]);
        },
      },
      { attachTo: document.body, global: { plugins: [i18n, router] } },
    );
    try {
      await nextTick();
      const field = wrapper.get<HTMLInputElement>('.app-page__toolbar input[type="search"]');
      expect(wrapper.find('[data-testid="search-empty-global"]').exists()).toBe(false);
      await wrapper.get('button').trigger('click');
      expect(document.activeElement).toBe(field.element);
      mobile.value = true;
      await nextTick();
      expect(wrapper.find('.app-page__toolbar input[type="search"]').exists()).toBe(false);
      expect(wrapper.findAll('input[type="search"]')).toHaveLength(1);
      await wrapper.get('header input[type="search"]').setValue('  missing person  ');
      const action = wrapper.get('.app-empty [data-testid="search-empty-global"]');
      expect(action.text()).toBe('Go to global search');
      await action.trigger('click');
      await flushPromises();
      expect(router.currentRoute.value.name).toBe('search');
      expect(router.currentRoute.value.query.q).toBe('missing person');
    } finally {
      wrapper.unmount();
    }
  });

  it('emits retry from the error state and forwards pagination events', async () => {
    const error = mountCollection({ error: 'Boom' });
    await error.get('button').trigger('click');
    expect(error.emitted('retry')).toHaveLength(1);

    const paged = mountCollection({ offset: 25, limit: 25, total: 100 });
    const third = paged.findAll('button').find((button) => button.text() === '3')!;
    await third.trigger('click');
    expect(paged.emitted('update:offset')).toEqual([[50]]);
    await paged.setProps({ offset: 50, nextOffset: 80 });
    await paged.get('button[aria-label="Next"]').trigger('click');
    expect(paged.emitted('update:offset')).toEqual([[50], [80]]);
    expect(paged.emitted('next')).toBeUndefined();
  });

  it('removes stale rows and actions when access is lost, even if a request is still loading', async () => {
    const wrapper = mountCollection(
      { total: 100 },
      {
        'header-actions': '<button>Create</button>',
        toolbar: '<input />',
        default: '<p>Private rows</p>',
      },
    );
    const heading = wrapper.get('h1').element;
    expect(wrapper.text()).toContain('Private rows');
    await wrapper.setProps({ accessDenied: true, loading: true, accessDeniedMessage: 'No access' });
    expect(wrapper.get('h1').element).toBe(heading);
    expect(wrapper.get('[role="alert"]').text()).toContain('No access');
    expect(wrapper.text()).not.toContain('Private rows');
    expect(wrapper.find('input').exists()).toBe(false);
    expect(wrapper.find('button').exists()).toBe(false);
    expect(wrapper.find('[role="status"]').exists()).toBe(false);
  });

  it('keeps creation overlays mounted when a collection is empty, but not on access denial', async () => {
    const wrapper = mountCollection(
      { empty: 'No records' },
      { default: '<p>Rows</p>', overlays: '<dialog>New record</dialog>' },
    );
    expect(wrapper.text()).toContain('No records');
    expect(wrapper.text()).not.toContain('Rows');
    expect(wrapper.get('dialog').text()).toBe('New record');
    await wrapper.setProps({ accessDenied: true });
    expect(wrapper.find('dialog').exists()).toBe(false);
  });
});
