import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import AppCard from './AppCard.vue';

describe('AppCard', () => {
  it('keeps a semantic container while owning the shared surface', () => {
    const wrapper = mount(AppCard, {
      props: { as: 'article', padding: 'compact' },
      attrs: { class: 'domain-card' },
      slots: { default: '<p>Body</p>' },
    });
    const card = wrapper.get('article');
    expect(card.classes()).toContain('app-card');
    expect(card.classes()).toContain('app-card--compact');
    expect(card.classes()).toContain('domain-card');
    expect(card.text()).toBe('Body');
  });

  it('supports form and list semantics without nesting invalid markup', () => {
    const form = mount(AppCard, { props: { as: 'form' }, attrs: { id: 'editor' } });
    expect(form.get('form').attributes('id')).toBe('editor');
    const item = mount(AppCard, { props: { as: 'li' } });
    expect(item.get('li').classes()).toContain('app-card');
  });
});
