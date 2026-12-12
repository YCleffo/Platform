import { mount } from '@vue/test-utils';
import { nextTick, ref } from 'vue';
import { describe, expect, it } from 'vitest';
import type { AssessmentQuestion } from '@/modules/activity/assessmentTypes';
import { i18n } from '@/shared/i18n';
import { useAssessmentQuestions } from '../../composables/useAssessmentQuestions';
import AssessmentAnswerOptionsEditor from './AssessmentAnswerOptionsEditor.vue';

function mountEditor(type: AssessmentQuestion['type'], answerKey: AssessmentQuestion['answerKey']) {
  const questions = ref<AssessmentQuestion[]>([
    {
      id: 'question',
      type,
      prompt: 'Choose an answer',
      points: 1,
      answerKey,
      options: [
        { id: 'first', label: 'First answer' },
        { id: 'second', label: 'Second answer' },
      ],
    },
  ]);
  const question = questions.value[0]!;
  const wrapper = mount(AssessmentAnswerOptionsEditor, {
    props: { question, isReadOnly: false, actions: useAssessmentQuestions(questions, ref(false)) },
    global: { plugins: [i18n], stubs: { Teleport: true } },
  });
  return { question, wrapper };
}

describe('AssessmentAnswerOptionsEditor', () => {
  it('reads and writes the correct option id for a single-choice answer', async () => {
    const { question, wrapper } = mountEditor('single_choice', 'first');
    try {
      const trigger = wrapper.get('#asm-correct-question');
      expect(trigger.text()).toContain('First answer');
      await trigger.trigger('click');
      expect(wrapper.get('[data-menu-id="first"]').attributes('aria-checked')).toBe('true');
      expect(wrapper.get('[data-menu-id="second"]').attributes('aria-checked')).toBe('false');
      await wrapper.get('[data-menu-id="second"]').trigger('click');
      expect(question.answerKey).toBe('second');
      expect(trigger.text()).toContain('Second answer');
      question.answerKey = 'first';
      await nextTick();
      expect(trigger.text()).toContain('First answer');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps at least one answer checked when editing a multi-choice question', async () => {
    const { question, wrapper } = mountEditor('multi_choice', ['first']);
    try {
      const [first, second] = wrapper.findAll<HTMLInputElement>('input[type="checkbox"]');
      expect(first?.element.checked).toBe(true);
      expect(first?.element.disabled).toBe(true);
      await second!.setValue(true);
      expect(question.answerKey).toEqual(['first', 'second']);
      expect(first?.element.disabled).toBe(false);
      await first!.setValue(false);
      expect(question.answerKey).toEqual(['second']);
      expect(second?.element.checked).toBe(true);
      expect(second?.element.disabled).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });
});
