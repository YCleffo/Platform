import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import AppEmptyState from './AppEmptyState.vue';

describe('AppEmptyState', () => {
  it('renders title, description and an action slot', () => {
    const wrapper = mount(AppEmptyState, {
      props: { title: 'Nothing yet', description: 'Create the first record' },
      slots: { default: '<button>Create</button>' },
    });
    expect(wrapper.text()).toContain('Nothing yet');
    expect(wrapper.text()).toContain('Create the first record');
    expect(wrapper.get('button').text()).toBe('Create');
  });

  it('supports a semantic heading level for page-level empty states', () => {
    const wrapper = mount(AppEmptyState, {
      props: { title: 'No results', headingLevel: 2 },
    });
    expect(wrapper.get('h2').text()).toBe('No results');
  });
});
