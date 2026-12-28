import { flushPromises, mount } from '@vue/test-utils';
import { expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import { actT } from '../activityI18n';
import AssessmentRunnerPlugin from './AssessmentRunnerPlugin.vue';

it('keeps ordering focus on a moved answer, exposes flags and respects read-only mode', async () => {
  const wrapper = mount(AssessmentRunnerPlugin, {
    attachTo: document.body,
    props: {
      isOnline: true,
      exercise: {
        questions: [
          {
            id: 'order',
            questionType: 'ordering',
            points: 1,
            content: { items: ['First', 'Second', 'Third'] },
          },
          { id: 'truth', questionType: 'true_false', points: 1, content: {} },
        ],
      },
    },
    global: { plugins: [i18n] },
  });
  try {
    const flag = wrapper.get('.uact-assess__qhead button');
    expect(flag.text()).toBe(actT('flagQuestion'));
    await flag.trigger('click');
    expect(flag.text()).toBe(actT('unflagQuestion'));
    expect(wrapper.get('[aria-current="step"]').attributes('aria-label')).toContain(
      actT('flaggedLabel'),
    );
    expect(
      wrapper.get('[aria-label="First"] [data-move="-1"]').attributes('disabled'),
    ).toBeDefined();
    const down = wrapper.get<HTMLButtonElement>('[aria-label="First"] [data-move="1"]');
    expect(down.attributes('aria-label')).toBe(actT('moveDown'));
    down.element.focus();
    await down.trigger('click');
    await flushPromises();
    expect(document.activeElement).toBe(
      wrapper.get('[aria-label="First"] [data-move="1"]').element,
    );
    await wrapper.get('[aria-label="First"] [data-move="1"]').trigger('click');
    await flushPromises();
    expect(document.activeElement).toBe(
      wrapper.get('[aria-label="First"] [data-move="-1"]').element,
    );
    expect(wrapper.emitted('update:submission')?.at(-1)).toEqual([
      { answers: { order: ['Second', 'Third', 'First'] } },
      { flagged: { order: true }, currentIndex: 0 },
    ]);
    await wrapper.setProps({
      readonly: true,
      evaluation: {
        breakdown: [
          {
            questionId: 'truth',
            correct: false,
            partial: true,
            pointsEarned: 0.25,
            maxPoints: 1,
            comment: 'Partial explanation',
          },
        ],
      },
    });
    expect(wrapper.text()).not.toContain('Partial explanation');
    expect(wrapper.find('[data-move]').exists()).toBe(false);
    expect(wrapper.find('.uact-assess__qhead button').exists()).toBe(false);
    await wrapper.findAll('.uact-assess__pill')[1]!.trigger('click');
    expect(wrapper.text()).toContain(actT('questionType_true_false'));
    const feedback = wrapper.get('.uact-assess__feedback');
    expect(feedback.text()).toContain('Partial explanation');
    expect(feedback.text()).toContain(actT('partialCreditBadge'));
    expect(feedback.text()).not.toContain(actT('incorrectLabel'));
    expect(feedback.text()).toMatch(/0[.,]25 \/ 1/);
    expect(wrapper.text()).toContain(actT('trueLabel'));
  } finally {
    wrapper.unmount();
  }
});

it('restores answers without re-saving server data and emits only a local edit', async () => {
  const wrapper = mount(AssessmentRunnerPlugin, {
    props: {
      isOnline: true,
      exercise: {
        questions: [{ id: 'text', questionType: 'short_text', points: 1, content: {} }],
      },
    },
    global: { plugins: [i18n] },
  });
  try {
    await wrapper.setProps({ initialAnswers: { text: 'server' } });
    const input = wrapper.get<HTMLInputElement>('input');
    expect(input.element.value).toBe('server');
    expect(wrapper.emitted('update:submission')).toBeUndefined();
    await input.setValue('local');
    expect(wrapper.emitted('update:submission')).toEqual([
      [{ answers: { text: 'local' } }, { flagged: {}, currentIndex: 0 }],
    ]);
  } finally {
    wrapper.unmount();
  }
});
