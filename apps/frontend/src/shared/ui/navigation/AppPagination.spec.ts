import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppPagination from './AppPagination.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

function mountPagination(props: Record<string, unknown>) {
  return mount(AppPagination, {
    props: { label: 'Results', ...props },
    global: { plugins: [i18n] },
  });
}

describe('AppPagination', () => {
  it('renders offset page numbers and emits the selected offset', async () => {
    const wrapper = mountPagination({ offset: 25, limit: 25, total: 100 });
    const nav = wrapper.get('nav');
    expect(nav.attributes('aria-label')).toBe('Results');
    expect(nav.text()).toContain('26–50 of 100');
    expect(wrapper.get('[aria-current="page"]').text()).toBe('2');

    await wrapper
      .findAll('button')
      .find((button) => button.text() === '3')!
      .trigger('click');
    expect(wrapper.emitted('update:offset')).toEqual([[50]]);
  });

  it('hides itself when a single page has no continuation', () => {
    const wrapper = mountPagination({ offset: 0, limit: 25, total: 10 });
    expect(wrapper.find('nav').exists()).toBe(false);
  });

  it('keeps cursor pagination honest: arrows without invented page numbers', () => {
    const wrapper = mountPagination({ offset: 20, limit: 20, hasMore: true });
    expect(wrapper.find('nav').exists()).toBe(true);
    expect(wrapper.findAll('[aria-current="page"]')).toHaveLength(0);
    expect(wrapper.findAll('.app-pagination__pages')).toHaveLength(0);
    expect(wrapper.text()).not.toContain('Page');
  });

  it('renders the page size selector when options are provided', () => {
    const wrapper = mountPagination({
      offset: 0,
      limit: 25,
      total: 100,
      pageSize: 25,
      pageSizeOptions: [15, 25, 50, 100],
    });
    const pageSize = wrapper.find('.app-pagination__page-size');
    expect(pageSize.exists()).toBe(true);
  });

  it('shows only the continuation action for cursor-backed results', async () => {
    const wrapper = mountPagination({
      mode: 'cursor',
      hasMore: true,
      nextLabel: 'Load more',
      pageSize: 25,
      pageSizeOptions: [25, 50],
    });
    expect(wrapper.findAll('button').map((button) => button.text())).toEqual(['Load more']);
    await wrapper.get('button').trigger('click');
    expect(wrapper.emitted('next')).toHaveLength(1);
    await wrapper.setProps({ loading: true });
    expect(wrapper.get('button').attributes('disabled')).toBeDefined();
    await wrapper.setProps({ loading: false, hasMore: false });
    expect(wrapper.find('nav').exists()).toBe(false);
  });

  it('omits page-size controls that cannot change the visible results', () => {
    const wrapper = mountPagination({ total: 10, pageSize: 25, pageSizeOptions: [10, 25, 50] });
    expect(wrapper.find('nav').exists()).toBe(false);
  });
});
