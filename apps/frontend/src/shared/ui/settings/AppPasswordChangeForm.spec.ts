import { mount } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { describe, expect, it } from 'vitest';
import en from '@/shared/i18n/messages/en';
import AppPasswordChangeForm from './AppPasswordChangeForm.vue';

const i18n = createI18n({ legacy: false, locale: 'en', messages: { en } });
const ids = { current: 'current', password: 'password', confirmation: 'confirmation' };

function mountForm(requireCurrent = false) {
  return mount(AppPasswordChangeForm, {
    props: { ids, requireCurrent },
    global: { plugins: [i18n] },
  });
}

describe('AppPasswordChangeForm', () => {
  it('uses the same two-step confirmation when a separate identity gate already verified the password', async () => {
    const wrapper = mountForm();
    expect(wrapper.find('#current').exists()).toBe(false);
    await wrapper.get('#password').setValue('short');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.find('#confirmation').exists()).toBe(false);
    expect(wrapper.text()).toContain(i18n.global.t('validation.passwordMin'));
    await wrapper.get('#password').setValue('Fixture-new-password');
    await wrapper.get('form').trigger('submit');
    await wrapper.get('#confirmation').setValue('different');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.emitted('submit')).toBeUndefined();
    await wrapper.get('#confirmation').setValue('Fixture-new-password');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.emitted('submit')).toEqual([
      [{ current: '', password: 'Fixture-new-password' }],
    ]);
    wrapper.vm.reset();
    await wrapper.vm.$nextTick();
    expect(wrapper.get<HTMLInputElement>('#password').element.value).toBe('');
    wrapper.unmount();
  });

  it('requires the current credential when requested, rejects reuse, retains the draft on Back, and blocks an in-flight submit', async () => {
    const wrapper = mountForm(true);
    await wrapper.get('form').trigger('submit');
    expect(wrapper.find('#current').exists()).toBe(true);
    await wrapper.get('#current').setValue('Fixture-old-password');
    await wrapper.get('form').trigger('submit');
    await wrapper.get('#password').setValue('Fixture-old-password');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.text()).toContain(i18n.global.t('validation.passwordReuse'));
    await wrapper.get('#password').setValue('Fixture-new-password');
    await wrapper.get('form').trigger('submit');
    await wrapper
      .findAll('button')
      .find((button) => button.text() === 'Back')!
      .trigger('click');
    expect(wrapper.get<HTMLInputElement>('#password').element.value).toBe('Fixture-new-password');
    await wrapper.get('form').trigger('submit');
    await wrapper.get('#confirmation').setValue('Fixture-new-password');
    await wrapper.setProps({ submitting: true });
    await wrapper.get('form').trigger('submit');
    expect(wrapper.emitted('submit')).toBeUndefined();
    await wrapper.setProps({ submitting: false });
    await wrapper.get('form').trigger('submit');
    expect(wrapper.emitted('submit')).toEqual([
      [
        {
          current: 'Fixture-old-password',
          password: 'Fixture-new-password',
        },
      ],
    ]);
    wrapper.unmount();
  });
});
