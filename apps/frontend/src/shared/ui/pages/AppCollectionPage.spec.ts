import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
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
    const wrapper = mountCollection(
      {},
      { toolbar: '<div>Toolbar</div>', default: '<p>Rows</p>' },
    );
    expect(wrapper.get('h1').text()).toBe('People');
    expect(wrapper.text()).toContain('Toolbar');
    expect(wrapper.text()).toContain('Rows');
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

  it('emits retry from the error state and forwards pagination events', async () => {
    const error = mountCollection({ error: 'Boom' });
    await error.get('button').trigger('click');
    expect(error.emitted('retry')).toHaveLength(1);

    const paged = mountCollection({ offset: 25, limit: 25, total: 100 });
    const third = paged.findAll('button').find((button) => button.text() === '3')!;
    await third.trigger('click');
    expect(paged.emitted('update:offset')).toEqual([[50]]);
    await paged.get('button[aria-label="Next"]').trigger('click');
    expect(paged.emitted('next')).toHaveLength(1);
  });

  it('removes stale rows and actions when access is lost, even if a request is still loading', async () => {
    const wrapper = mountCollection(
      { total: 100 },
      { 'header-actions': '<button>Create</button>', toolbar: '<input />', default: '<p>Private rows</p>' },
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
