import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { h } from 'vue';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppScrollArea from './AppScrollArea.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

describe('AppScrollArea', () => {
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
