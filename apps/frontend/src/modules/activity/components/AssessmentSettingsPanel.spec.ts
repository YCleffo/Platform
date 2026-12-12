import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AssessmentSettingsPanel from './AssessmentSettingsPanel.vue';

describe('AssessmentSettingsPanel', () => {
  it('uses shared settings controls and preserves the editable and read-only values', async () => {
    const wrapper = mount(AssessmentSettingsPanel, {
      global: { plugins: [i18n] },
      props: {
        isReadOnly: false,
        passingScorePercent: 70,
        timeLimitMinutes: 30,
        maxAttempts: 2,
        gradingPolicy: 'highest',
        revealAnswersPolicy: 'never',
        shuffleQuestions: false,
        shuffleOptions: true,
        openPractice: false,
      },
    });
    try {
      expect(wrapper.findComponent(AppSettingsSection).exists()).toBe(true);
      await wrapper.get('#asm-reveal-policy').trigger('click');
      const revealMenu = document.getElementById('asm-reveal-policy-menu');
      expect(revealMenu?.querySelector('[data-menu-id="deadline"]')).toBeTruthy();
      const timeLimit = wrapper.get<HTMLInputElement>('#asm-time');
      const questions = wrapper.get<HTMLInputElement>('#asm-shuffle-questions');
      expect(questions.attributes('role')).toBe('switch');
      expect(wrapper.get<HTMLInputElement>('#asm-shuffle-options').element.checked).toBe(true);
      await timeLimit.setValue('');
      await questions.setValue(true);
      expect(wrapper.emitted('update:timeLimitMinutes')).toEqual([[null]]);
      expect(wrapper.emitted('update:shuffleQuestions')).toEqual([[true]]);

      await wrapper.setProps({ isReadOnly: true });
      expect(timeLimit.element.disabled).toBe(true);
      expect(questions.element.disabled).toBe(true);
      expect(wrapper.get<HTMLButtonElement>('#asm-grading').element.disabled).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });
});
