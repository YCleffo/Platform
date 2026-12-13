import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import en from '@/shared/i18n/messages/en';
import AppErrorState from './AppErrorState.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });

describe('AppErrorState', () => {
  it('only offers a reconciliation action for uncertain inline failures', async () => {
    const wrapper = mount(AppErrorState, { props: { inline: true }, global: { plugins: [i18n] } });
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    await wrapper.setProps({ message: 'Invalid request' });
    expect(wrapper.text()).toBe('Invalid request');
    expect(wrapper.find('button').exists()).toBe(false);
    await wrapper.setProps({ message: 'Unknown result', retry: true, retryLabel: 'Check list' });
    expect(wrapper.get('button').text()).toBe('Check list');
    await wrapper.get('button').trigger('click');
    expect(wrapper.emitted('retry')).toHaveLength(1);
    await wrapper.setProps({ kind: 'access-denied' });
    expect(wrapper.find('button').exists()).toBe(false);
  });

  it('renders canonical access denied copy and actions', () => {
    const wrapper = mount(AppErrorState, {
      props: { kind: 'access-denied', headingLevel: 2 },
      slots: { default: '<button>Back</button>' },
      global: { plugins: [i18n] },
    });
    expect(wrapper.get('h2').text()).toBe('Access denied');
    expect(wrapper.get('button').text()).toBe('Back');
    expect(wrapper.attributes('role')).toBe('alert');
  });

  it('renders offline copy with its default message', () => {
    const wrapper = mount(AppErrorState, {
      props: { kind: 'offline' },
      global: { plugins: [i18n] },
    });
    expect(wrapper.text()).toContain('You are offline');
    expect(wrapper.text()).toContain('Check your connection');
    expect(wrapper.attributes('role')).toBe('status');
  });

  it.each([
    ['not-found', 'status'],
    ['recoverable', 'alert'],
    ['network', 'alert'],
    ['validation', 'alert'],
    ['unexpected', 'alert'],
  ] as const)('announces %s using %s', (kind, role) => {
    const wrapper = mount(AppErrorState, {
      props: { kind, message: 'Details' },
      global: { plugins: [i18n] },
    });
    expect(wrapper.attributes('role')).toBe(role);
    expect(wrapper.text()).toContain('Details');
  });
});
