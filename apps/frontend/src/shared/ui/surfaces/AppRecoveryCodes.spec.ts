import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppRecoveryCodes from './AppRecoveryCodes.vue';

const writeText = vi.fn<(text: string) => Promise<void>>();
const existingClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard');

beforeEach(() => {
  writeText.mockReset();
  Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
});

afterEach(() => {
  if (existingClipboard) Object.defineProperty(navigator, 'clipboard', existingClipboard);
  else Reflect.deleteProperty(navigator, 'clipboard');
});

describe('AppRecoveryCodes', () => {
  it('copies the exact list and reports completion to the enrollment dialog', async () => {
    writeText.mockResolvedValue(undefined);
    const wrapper = mount(AppRecoveryCodes, {
      props: { codes: ['fixture-one', 'fixture-two'] },
      global: { plugins: [i18n] },
    });
    try {
      const [copy, done] = wrapper.findAll('button');
      expect(
        wrapper
          .get('[data-testid="recovery-codes"]')
          .findAll('code')
          .map((node) => node.text()),
      ).toEqual(['fixture-one', 'fixture-two']);
      await copy!.trigger('click');
      await flushPromises();
      expect(writeText).toHaveBeenCalledExactlyOnceWith('fixture-one\nfixture-two');
      expect(copy!.text()).toBe(i18n.global.t('security.copied'));
      await done!.trigger('click');
      expect(wrapper.emitted('done')).toEqual([[]]);
    } finally {
      wrapper.unmount();
    }
  });

  it('ignores an earlier copy result after codes change and gives a manual-copy fallback on failure', async () => {
    let finish!: () => void;
    writeText.mockReturnValueOnce(
      new Promise<void>((resolve) => {
        finish = resolve;
      }),
    );
    writeText.mockRejectedValueOnce(new Error('Clipboard unavailable'));
    const wrapper = mount(AppRecoveryCodes, {
      props: { codes: ['previous-fixture'] },
      global: { plugins: [i18n] },
    });
    try {
      const copy = wrapper.get('button');
      await copy.trigger('click');
      expect(copy.attributes('aria-busy')).toBe('true');
      await copy.trigger('click');
      expect(writeText).toHaveBeenCalledOnce();
      await wrapper.setProps({ codes: ['current-fixture'] });
      finish();
      await flushPromises();
      expect(copy.text()).toBe(i18n.global.t('security.copyCodes'));
      await copy.trigger('click');
      await flushPromises();
      expect(writeText).toHaveBeenLastCalledWith('current-fixture');
      expect(wrapper.get('[role="alert"]').text()).toBe(
        i18n.global.t('security.copyRecoveryCodesFailed'),
      );
    } finally {
      wrapper.unmount();
    }
  });
});
