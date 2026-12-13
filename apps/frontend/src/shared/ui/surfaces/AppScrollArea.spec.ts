import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { h } from 'vue';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppScrollArea from './AppScrollArea.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

describe('AppScrollArea', () => {
  it('uses one viewport for external vertical and horizontal rails as content grows and shrinks', async () => {
    const wrapper = mount(AppScrollArea, {
      attachTo: document.body,
      props: { horizontal: true, railInGutter: true, label: 'Audit' },
      slots: { default: ({ viewport }) => h('div', viewport) },
      global: { plugins: [i18n] },
    });
    const panel = wrapper.get<HTMLElement>('.app-scroll-area__viewport').element;
    const vertical = wrapper.get('[aria-orientation="vertical"]');
    expect(vertical.isVisible()).toBe(false);
    expect(wrapper.find('[aria-orientation="horizontal"]').exists()).toBe(false);
    let width = 800;
    Object.defineProperties(panel, {
      clientWidth: { value: 300 },
      scrollWidth: { get: () => width },
      clientHeight: { value: 100 },
      scrollHeight: { value: 250 },
    });
    panel.append(document.createElement('table'));
    await vi.waitFor(() =>
      expect(wrapper.find('[aria-orientation="horizontal"]').exists()).toBe(true),
    );
    const horizontal = wrapper.get('[aria-orientation="horizontal"]');
    for (const rail of [vertical, horizontal]) {
      expect(rail.attributes('aria-label')).toBe('Audit');
      expect(rail.attributes('aria-controls')).toBe(panel.id);
      expect(rail.isVisible()).toBe(true);
    }
    await vertical.trigger('keydown', { key: 'End' });
    await horizontal.trigger('keydown', { key: 'ArrowRight' });
    expect(panel.scrollTop).toBe(150);
    expect(panel.scrollLeft).toBe(30);
    await horizontal.trigger('keydown', { key: 'End' });
    expect(panel.scrollLeft).toBe(500);
    expect(horizontal.attributes('aria-valuenow')).toBe('100');
    width = 300;
    panel.replaceChildren();
    await vi.waitFor(() =>
      expect(wrapper.find('[aria-orientation="horizontal"]').exists()).toBe(false),
    );
    expect(vertical.isVisible()).toBe(true);
    wrapper.unmount();
  });

  it('retains the viewport when the overlay changes and releases its reference on unmount', async () => {
    const update = vi.fn();
    const wrapper = mount(AppScrollArea, {
      props: { overlay: true, label: 'Timeline', 'onUpdate:element': update },
      slots: { default: ({ viewport }) => h('div', viewport) },
      global: { plugins: [i18n] },
    });
    const panel = wrapper.get('.app-scroll-area__viewport').element;
    expect(wrapper.emitted('update:element')?.[0]).toEqual([panel]);
    expect(wrapper.get('[role="scrollbar"]').attributes('aria-controls')).toBe(panel.id);
    await wrapper.setProps({ horizontal: true });
    expect(wrapper.classes()).toContain('app-scroll-area--both');
    expect(wrapper.get('.app-scroll-area__viewport').element).toBe(panel);
    expect(wrapper.find('[role="scrollbar"]').exists()).toBe(false);
    await wrapper.setProps({ rail: false, hideScrollbar: true });
    expect(wrapper.get('.app-scroll-area__viewport').element).toBe(panel);
    expect(wrapper.find('[role="scrollbar"]').exists()).toBe(false);
    wrapper.unmount();
    expect(update).toHaveBeenLastCalledWith(null);
  });
  it('associates the adjacent rail with one persistent native viewport', async () => {
    const wrapper = mount(AppScrollArea, {
      props: { panel: true, label: 'Results', viewportId: 'results' },
      slots: { default: ({ viewport }) => h('section', viewport, [h('div', 'Items')]) },
      global: { plugins: [i18n] },
    });
    const viewport = wrapper.get('section');
    const rail = wrapper.get('[role="scrollbar"]');
    expect(rail.attributes('aria-controls')).toBe('results');
    expect(rail.element.previousElementSibling).toBe(viewport.element);
    await wrapper.setProps({ rail: false });
    expect(wrapper.find('[role="scrollbar"]').exists()).toBe(false);
    expect(wrapper.get('[data-app-scroll-panel]').element).toBe(viewport.element);
    wrapper.unmount();
  });
});
