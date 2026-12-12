import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import AppToolbar from './AppToolbar.vue';

describe('AppToolbar', () => {
  it('renders filter, action and summary regions', () => {
    const wrapper = mount(AppToolbar, {
      slots: {
        filters: '<input aria-label="Search" />',
        actions: '<button>Refresh</button>',
        summary: '<span>12 results</span>',
      },
    });
    expect(wrapper.find('.app-toolbar__filters input').exists()).toBe(true);
    expect(wrapper.get('button').text()).toBe('Refresh');
    expect(wrapper.text()).toContain('12 results');
  });

  it('moves one navigation region after the action buttons on a narrow layout', async () => {
    const wrapper = mount(AppToolbar, {
      props: { inlineFilters: true },
      slots: {
        filters: '<input aria-label="Search" />',
        navigation: '<nav>Pages</nav>',
        actions: '<button>Refresh</button>',
      },
    });
    expect(wrapper.text()).toBe('PagesRefresh');
    await wrapper.setProps({ navigationBelow: true });
    expect(wrapper.text()).toBe('RefreshPages');
    expect(wrapper.findAll('nav')).toHaveLength(1);
  });
});
