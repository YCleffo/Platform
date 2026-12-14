import { describe, expect, it, onTestFinished, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppPagination from './AppPagination.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

function mountPagination(props: Record<string, unknown>) {
  const wrapper = mount(AppPagination, {
    attachTo: document.body,
    props: { label: 'Results', ...props },
    global: { plugins: [i18n], stubs: { Teleport: true } },
  });
  onTestFinished(() => wrapper.unmount());
  const opener = wrapper.find('button[aria-haspopup="dialog"]');
  if (opener.exists()) {
    vi.spyOn(opener.element, 'getBoundingClientRect').mockReturnValue(new DOMRect(320, 80, 96, 44));
  }
  return wrapper;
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

  it('omits idle toolbar controls and restores them when a second page appears', async () => {
    const wrapper = mountPagination({
      variant: 'toolbar',
      total: 6,
      limit: 25,
      pageSize: 25,
      pageSizeOptions: [10, 25, 50],
    });
    expect(wrapper.find('nav').exists()).toBe(false);
    await wrapper.setProps({ total: 50 });
    expect(wrapper.get('button[aria-label="Go to page"]').text()).toBe('1 / 2');
    await wrapper.setProps({ total: 0 });
    expect(wrapper.find('nav').exists()).toBe(false);
    await wrapper.setProps({ mode: 'pages', pageCount: 1, total: null });
    expect(wrapper.find('nav').exists()).toBe(false);
  });

  it('can reduce the page size again without showing a pair of disabled arrows', async () => {
    const wrapper = mountPagination({
      variant: 'toolbar',
      total: 40,
      limit: 50,
      pageSize: 50,
      pageSizeOptions: [10, 25, 50],
    });
    expect(wrapper.find('.app-pagination__controls').exists()).toBe(false);
    expect(wrapper.findAll('button').map((button) => button.text())).toEqual(['50']);
    wrapper.getComponent(AppDropdown).vm.$emit('update:modelValue', '25');
    expect(wrapper.emitted('update:pageSize')).toEqual([[25]]);
    await wrapper.setProps({ limit: 25, pageSize: 25 });
    expect(wrapper.get('button[aria-label="Go to page"]').text()).toBe('1 / 2');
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
    const pageSize = wrapper.get('button[aria-haspopup="menu"]');
    expect(pageSize.text()).toBe('25');
  });

  it('blocks controls while a page request is pending and accepts a changed configured page size', async () => {
    const wrapper = mountPagination({
      variant: 'toolbar',
      offset: 25,
      limit: 25,
      total: 100,
      pageSize: 25,
      pageSizeOptions: [10, 25, 50],
      loading: true,
    });
    expect(wrapper.get('nav').attributes('aria-busy')).toBe('true');
    expect(
      wrapper
        .findAll('button')
        .every(
          (button) => button.element.disabled || button.attributes('aria-disabled') === 'true',
        ),
    ).toBe(true);
    await wrapper.get('button[aria-label="Go to page"]').trigger('click');
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    const sizeSelector = wrapper.getComponent(AppDropdown);
    sizeSelector.vm.$emit('update:modelValue', '50');
    expect(wrapper.emitted('update:pageSize')).toBeUndefined();
    await wrapper.setProps({ loading: false });
    sizeSelector.vm.$emit('update:modelValue', '18');
    sizeSelector.vm.$emit('update:modelValue', '25');
    expect(wrapper.emitted('update:pageSize')).toBeUndefined();
    sizeSelector.vm.$emit('update:modelValue', '50');
    expect(wrapper.emitted('update:pageSize')).toEqual([[50]]);
  });

  it('centers the page number between arrows before the page size in a toolbar', async () => {
    const wrapper = mountPagination({
      variant: 'toolbar',
      offset: 25,
      limit: 25,
      total: 111,
      pageSize: 25,
      pageSizeOptions: [10, 25, 50],
    });
    const buttons = wrapper.findAll('button');
    expect(buttons.map((button) => button.attributes('aria-label') ?? button.text())).toEqual([
      'Previous',
      'Go to page',
      'Next',
      '25',
    ]);
    expect(wrapper.get('[aria-live]').text()).toBe('2 / 5');
    expect(wrapper.get('button[aria-label="Go to page"]').attributes('aria-description')).toBe(
      'Page 2 of 5',
    );
    await wrapper.get('button[aria-label="Previous"]').trigger('click');
    await wrapper.get('button[aria-label="Next"]').trigger('click');
    expect(wrapper.emitted('update:offset')).toEqual([[0], [50]]);
    expect(wrapper.emitted('next')).toBeUndefined();
    await wrapper.setProps({ showNavigation: false });
    expect(wrapper.find('[aria-live]').exists()).toBe(false);
    expect(wrapper.findAll('button').map((button) => button.text())).toEqual(['25']);
  });

  it.each([
    { mode: 'offset', offset: 25, limit: 25, total: 240, event: 'update:offset', expected: 150 },
    { mode: 'pages', page: 2, pageCount: 10, event: 'update:page', expected: 7 },
  ])(
    'jumps to a valid page in $mode mode and rejects impossible values',
    async ({ event, expected, ...props }) => {
      const wrapper = mountPagination(props);
      await wrapper.get('button[aria-label="Go to page"]').trigger('click');
      expect(wrapper.find('[role="dialog"]').exists()).toBe(true);
      const field = wrapper.get('input');
      const form = wrapper.get('form');
      const caption = form.get('.app-pagination-position__caption');
      expect(caption.get('label').attributes('for')).toBe(field.attributes('id'));
      expect(caption.get('span').attributes('id')).toBe(field.attributes('aria-describedby'));
      expect(field.element.closest('.app-input__control')?.querySelector('button')).toBeNull();
      for (const invalid of ['0', '11', '2.5', '7e0', '']) {
        await field.setValue(invalid);
        await form.trigger('submit');
        expect(field.attributes('aria-invalid')).toBe('true');
      }
      expect(wrapper.emitted(event)).toBeUndefined();
      await field.setValue('7');
      await form.trigger('submit');
      expect(wrapper.emitted(event)).toEqual([[expected]]);
    },
  );

  it('anchors the editor to the position and steps through a draft before one request', async () => {
    const wrapper = mountPagination({ variant: 'toolbar', offset: 25, limit: 25, total: 100 });
    const opener = wrapper.get('button[aria-label="Go to page"]');
    expect(opener.attributes('aria-expanded')).toBe('false');
    await opener.trigger('click');
    expect(opener.attributes('aria-expanded')).toBe('true');
    expect(wrapper.getComponent(AppDialog).props('anchor')).toBe(opener.element);
    const form = wrapper.get('form');
    const field = form.get('input');
    const prev = form.get<HTMLButtonElement>('button[aria-label="Previous"]');
    const next = form.get<HTMLButtonElement>('button[aria-label="Next"]');
    expect(field.element.value).toBe('2');
    await prev.trigger('click');
    expect(field.element.value).toBe('1');
    expect(prev.element.disabled).toBe(true);
    await next.trigger('click');
    await field.trigger('keydown', { key: 'ArrowUp' });
    await field.trigger('keydown', { key: 'ArrowUp' });
    expect(field.element.value).toBe('4');
    expect(next.element.disabled).toBe(true);
    await field.trigger('keydown', { key: 'ArrowDown' });
    expect(field.element.value).toBe('3');
    expect(wrapper.emitted('update:offset')).toBeUndefined();
    await form.trigger('submit');
    expect(wrapper.emitted('update:offset')).toEqual([[50]]);
    expect(opener.attributes('aria-expanded')).toBe('false');
  });

  it.each([
    ['First page', 1],
    ['Last page', 198],
  ] as const)('goes directly to %s from the footer editor', async (label, expected) => {
    const wrapper = mountPagination({ mode: 'pages', page: 7, pageCount: 198 });
    await wrapper.get('button[aria-label="Go to page"]').trigger('click');
    await wrapper.get('input').setValue('88');
    await wrapper
      .get('form')
      .findAll('button')
      .find((button) => button.text() === label)!
      .trigger('click');
    expect(wrapper.emitted('update:page')).toEqual([[expected]]);
    expect(wrapper.find('form').exists()).toBe(false);
  });

  it('discards changes on dismissal and drops the editor when totals become unknown', async () => {
    const wrapper = mountPagination({ variant: 'toolbar', offset: 25, limit: 25, total: 50 });
    const opener = wrapper.get('button[aria-label="Go to page"]');
    await opener.trigger('click');
    expect(wrapper.get('form').text()).not.toContain('First page');
    await wrapper.get('input').setValue('1');
    await wrapper.get('button[aria-label="Close"]').trigger('click');
    await opener.trigger('click');
    expect(wrapper.get('input').element.value).toBe('2');
    await wrapper.get('input').setValue('3');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.get('input').attributes('aria-invalid')).toBe('true');
    expect(wrapper.get<HTMLButtonElement>('form button[aria-label="Next"]').element.disabled).toBe(
      true,
    );
    await wrapper.setProps({ total: null, hasMore: true });
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    expect(wrapper.find('button[aria-label="Go to page"]').exists()).toBe(false);
    expect(wrapper.emitted('update:offset')).toBeUndefined();
  });

  it('offers the last available page when the current page has just disappeared', async () => {
    const wrapper = mountPagination({ variant: 'toolbar', offset: 100, limit: 25, total: 80 });
    await wrapper.get('button[aria-label="Go to page"]').trigger('click');
    expect(wrapper.get('input').element.value).toBe('4');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.emitted('update:offset')).toEqual([[75]]);
  });

  it('does not offer an arbitrary jump when only the next offset is known', () => {
    const wrapper = mountPagination({ offset: 50, limit: 50, hasMore: true });
    expect(wrapper.find('button[aria-label="Next"]').exists()).toBe(true);
    expect(wrapper.find('button[aria-label="Go to page"]').exists()).toBe(false);
  });

  it('stops offset arrows at the bounds of a known total', async () => {
    const wrapper = mountPagination({ total: 45, offset: 0, limit: 20 });
    expect(wrapper.get('button[aria-label="Previous"]').attributes('disabled')).toBeDefined();
    await wrapper.get('button[aria-label="Next"]').trigger('click');
    expect(wrapper.emitted('update:offset')).toEqual([[20]]);
    await wrapper.setProps({ offset: 40 });
    expect(wrapper.get('button[aria-label="Next"]').attributes('disabled')).toBeDefined();
    await wrapper.get('button[aria-label="Previous"]').trigger('click');
    expect(wrapper.emitted('update:offset')).toEqual([[20], [20]]);
  });

  it('uses the server continuation for arrows and stops at an explicit final offset', async () => {
    const wrapper = mountPagination({ offset: 25, limit: 25, nextOffset: 90 });
    await wrapper.get('button[aria-label="Next"]').trigger('click');
    expect(wrapper.emitted('update:offset')).toEqual([[90]]);
    expect(wrapper.emitted('next')).toBeUndefined();

    await wrapper.setProps({ offset: 90, nextOffset: 90 });
    expect(wrapper.get('button[aria-label="Next"]').attributes('disabled')).toBeDefined();

    await wrapper.setProps({ nextOffset: null, hasMore: true, total: 150 });
    expect(wrapper.get('button[aria-label="Next"]').attributes('disabled')).toBeDefined();
    await wrapper.get('button[aria-label="Previous"]').trigger('click');
    expect(wrapper.emitted('update:offset')).toEqual([[90], [65]]);
  });

  it('emits page numbers from both arrow controls in page mode', async () => {
    const wrapper = mountPagination({
      mode: 'pages',
      page: 2,
      pageCount: 4,
      hasPrev: true,
      hasNext: true,
    });
    await wrapper.get('button[aria-label="Previous"]').trigger('click');
    await wrapper.get('button[aria-label="Next"]').trigger('click');
    expect(wrapper.emitted('update:page')).toEqual([[1], [3]]);
    expect(wrapper.emitted('update:offset')).toBeUndefined();
    await wrapper.setProps({ page: 4, pageCount: 1, hasNext: false });
    expect(wrapper.text()).not.toContain('Page 4 of 1');
    await wrapper.get('button[aria-label="Previous"]').trigger('click');
    expect(wrapper.emitted('update:page')?.at(-1)).toEqual([1]);
    await wrapper.setProps({ page: 1, hasPrev: false });
    expect(wrapper.find('nav').exists()).toBe(false);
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
