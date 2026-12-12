import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppMfaFields from './AppMfaFields.vue';

describe('AppMfaFields', () => {
  it('focuses the code only after it becomes available, without stealing focus on later updates', async () => {
    const other = document.createElement('button');
    document.body.append(other);
    const wrapper = mount(AppMfaFields, {
      attachTo: document.body,
      global: { plugins: [i18n] },
      props: {
        totpId: 'test-totp',
        recoveryId: 'test-recovery',
        code: '',
        recovery: '',
        mode: 'totp',
        disabled: true,
      },
    });
    try {
      const input = wrapper.get('input').element;
      await nextTick();
      expect(document.activeElement).not.toBe(input);
      await wrapper.setProps({ disabled: false });
      expect(document.activeElement).toBe(input);

      await wrapper.setProps({ disabled: true });
      other.focus();
      await wrapper.setProps({ disabled: false });
      expect(document.activeElement).toBe(other);
    } finally {
      wrapper.unmount();
      other.remove();
    }
  });
});
