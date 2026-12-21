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

  it('renders the shared collection heading, status, metadata and actions in reading order', () => {
    const wrapper = mount(AppCard, {
      props: { as: 'li', heading: 'Activity', headingAs: 'h2' },
      slots: {
        status: '<span>Published</span>',
        default: '<p>Description</p>',
        meta: '<p>Last result</p>',
        actions: '<button>Open</button>',
      },
    });
    const card = wrapper.get('li');
    expect(card.classes()).toContain('app-card--stacked');
    expect(card.get('header h2').text()).toBe('Activity');
    expect(card.get('header').text()).toContain('Published');
    expect(card.get('footer button').text()).toBe('Open');
    expect(Array.from(card.element.children).map((child) => child.tagName)).toEqual([
      'HEADER',
      'P',
      'DIV',
      'FOOTER',
    ]);
  });
});
