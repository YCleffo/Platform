import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppEntityPage from './AppEntityPage.vue';
import AppCollectionPage from './AppCollectionPage.vue';
import AppFormPage from './AppFormPage.vue';
import AppPage from './AppPage.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

function mountPage(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
  return mount(AppPage, {
    props,
    slots,
    global: { plugins: [i18n] },
  });
}

describe('AppPage', () => {
  it('renders header, default content and footer slots', () => {
    const wrapper = mountPage(
      { width: 'narrow' },
      {
        header: '<h1>Page</h1>',
        default: '<p>Body</p>',
        footer: '<p>Footer</p>',
      },
    );
    expect(wrapper.classes()).toContain('app-page--narrow');
    expect(wrapper.get('h1').text()).toBe('Page');
    expect(wrapper.text()).toContain('Body');
    expect(wrapper.text()).toContain('Footer');
  });

  it('renders embedded forms and collections without their own page frame', () => {
    const wrapper = mountPage({ embedded: true, width: 'narrow' }, { default: '<p>Section</p>' });
    expect(wrapper.classes()).toContain('app-page-content');
    expect(wrapper.classes()).not.toContain('app-page');
    expect(wrapper.classes()).not.toContain('app-page--narrow');
    expect(wrapper.text()).toContain('Section');
    const form = mount(AppFormPage, {
      slots: { default: '<input aria-label="Name">' },
      global: { plugins: [i18n] },
    });
    expect(form.classes()).toContain('app-page-content');
    expect(form.find('form').exists()).toBe(true);
    const collection = mount(AppCollectionPage, {
      props: { title: 'Records', headingLevel: 2 },
      global: { plugins: [i18n] },
    });
    expect(collection.classes()).toContain('app-page-content');
    expect(collection.get('h2').text()).toBe('Records');
  });

  it('replaces content with a labelled loading state', () => {
    const wrapper = mountPage({ loading: true }, { default: '<p>Body</p>' });
    expect(wrapper.text()).not.toContain('Body');
    expect(wrapper.get('[role="status"]').attributes('aria-label')).toBe('Loading…');
  });

  it('renders the error state and emits retry from the canonical action', async () => {
    const wrapper = mountPage({ error: 'Request failed' });
    expect(wrapper.text()).toContain('Request failed');
    await wrapper.get('button').trigger('click');
    expect(wrapper.emitted('retry')).toHaveLength(1);
  });

  it('renders a custom empty slot instead of the default empty state', () => {
    const wrapper = mountPage({ empty: 'Nothing' }, { empty: '<p>Custom empty</p>' });
    expect(wrapper.text()).toContain('Custom empty');
    expect(wrapper.text()).not.toContain('Nothing');
  });

  it('mounts an empty-state action after loading completes', async () => {
    const wrapper = mountPage(
      { empty: 'No entries', loading: true },
      { 'empty-action': '<button>Add the first entry</button>' },
    );
    expect(wrapper.get('[role="status"]').find('.app-skeleton').exists()).toBe(true);
    expect(wrapper.find('button').exists()).toBe(false);

    await wrapper.setProps({ loading: false });
    expect(wrapper.get('.app-empty').get('button').text()).toBe('Add the first entry');
  });
});

describe('shared page states', () => {
  it('prioritizes a denied context over loading and suppresses every resource region', async () => {
    const page = mountPage(
      {},
      {
        header: '<h1>Documents</h1><a href="/home">Back to workspace</a>',
        navigation: '<nav>Private navigation</nav>',
        toolbar: '<button>Private filter</button>',
        default: '<article>Private body</article>',
        error: '<button>Private retry</button>',
        overlays: '<dialog open>Private dialog</dialog>',
        footer: '<button>Private pager</button>',
      },
    );
    const header = page.get('h1').element;
    await page.setProps({ loading: true, errorKind: 'access-denied' });
    expect(page.get('[role="alert"]').text()).toBe('Access denied');
    expect(page.get('a').attributes('href')).toBe('/home');
    expect(page.get('h1').element).toBe(header);
    expect(page.find('[role="status"]').exists()).toBe(false);
    expect(page.text()).not.toContain('Private');
  });

  it.each([
    [AppFormPage, { title: 'Edit' }],
    [AppSettingsPage, { title: 'Settings', active: 'account', items: [], label: 'Settings' }],
  ] as const)('removes form and settings actions in a terminal state', async (component, props) => {
    const page = mount(component, {
      props: { ...props, errorKind: 'access-denied', description: 'Private description' },
      slots: {
        actions: '<button>Private action</button>',
        'header-actions': '<button>Private header action</button>',
        status: '<span>Private status</span>',
        default: '<input aria-label="Private data">',
      },
      global: { plugins: [i18n] },
    });
    expect(page.get('[role="alert"]').text()).toBe('Access denied');
    expect(page.find('input, button').exists()).toBe(false);
    expect(page.text()).not.toContain('Private');
  });

  it('updates page content without remounting the header and navigation', async () => {
    const page = mount(AppPage, {
      props: { loading: true },
      slots: {
        header: '<span>Always visible</span>',
        navigation: '<nav>Links</nav>',
        default: '<article>Data</article>',
      },
      global: { plugins: [i18n] },
    });
    const navigation = page.get('nav').element;
    expect(page.get('[role="status"]').attributes('aria-label')).toBe('Loading…');
    expect(page.find('article').exists()).toBe(false);
    await page.setProps({ loading: false, error: 'Could not load', errorKind: 'network' });
    expect(page.get('[role="alert"]').text()).toContain('Could not load');
    await page.get('button').trigger('click');
    expect(page.emitted('retry')).toHaveLength(1);
    await page.setProps({ error: null, errorKind: undefined, empty: 'No entries' });
    expect(page.text()).toContain('No entries');
    await page.setProps({ empty: null });
    expect(page.get('article').text()).toBe('Data');
    expect(page.get('nav').element).toBe(navigation);
  });

  it('removes entity data and controls in terminal states', async () => {
    const entity = mount(AppEntityPage, {
      props: { title: 'Organization' },
      slots: {
        actions: '<button>Edit</button>',
        meta: '<span>Private code</span>',
        default: '<p>Private contact</p>',
        aside: '<p>Private history</p>',
      },
      global: { plugins: [i18n] },
    });
    const heading = entity.get('h1').element;
    expect(entity.get('aside').text()).toBe('Private history');
    await entity.setProps({ accessDenied: true, loading: true });
    expect(entity.get('[role="alert"]').text()).toBe('Access denied');
    expect(entity.text()).not.toContain('Private');
    expect(entity.find('button').exists()).toBe(false);
    expect(entity.get('h1').element).toBe(heading);
    await entity.setProps({ accessDenied: false, notFound: true });
    expect(entity.get('[role="status"]').text()).toBe('Not found');
  });
});
