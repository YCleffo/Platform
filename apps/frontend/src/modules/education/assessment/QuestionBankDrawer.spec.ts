import { flushPromises, mount } from '@vue/test-utils';
import { nextTick, ref } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import QuestionBankDrawer from './QuestionBankDrawer.vue';
import { activityApi } from '@/modules/activity/activityApi';
import { useAssessmentQuestions } from '@/modules/activity/composables/useAssessmentQuestions';
import type { AssessmentQuestion } from '../activityTypes';

vi.mock('../i18n', () => ({
  useEducationI18n: () => ({ t: (key: string) => key, locale: { value: 'en' } }),
}));

vi.mock('@/modules/activity/activityApi', () => ({
  activityApi: { listQuestionBank: vi.fn() },
}));

async function flush(): Promise<void> {
  await flushPromises();
  await nextTick();
}

describe('QuestionBankDrawer', () => {
  beforeEach(() => {
    vi.mocked(activityApi.listQuestionBank).mockResolvedValue({
      items: [
        {
          id: 'q-1',
          category: 'algorithms',
          tags: [],
          difficulty: 2,
          questionType: 'single_choice',
          content: {
            prompt: 'Pick one',
            options: [
              { id: 'a', label: 'A' },
              { id: 'b', label: 'B' },
            ],
          },
          answerKey: 'b',
          defaultPoints: 1,
          createdAt: '2026-01-01T00:00:00Z',
          updatedAt: '2026-01-01T00:00:00Z',
        },
      ],
    } as never);
  });

  it('uses the shared dialog lifecycle, focuses search and emits close on Escape', async () => {
    const wrapper = mount(QuestionBankDrawer, {
      props: { open: true, organizationId: 'org-1' },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      await flush();
      expect(document.querySelector('[role="dialog"]')).not.toBeNull();
      expect(document.activeElement?.id).toBe('question-bank-search');
      expect(document.body.style.overflow).toBe('hidden');
      expect(document.body.textContent).toContain('Pick one');

      document.activeElement!.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
      );
      await nextTick();
      expect(wrapper.emitted('close')).toHaveLength(1);

      await wrapper.setProps({ open: false });
      await flush();
      expect(document.body.style.overflow).toBe('');
      expect(document.querySelector('[role="dialog"]')?.getAttribute('aria-hidden') ?? 'true').toBe(
        'true',
      );
    } finally {
      wrapper.unmount();
    }
  });

  it('preserves the correct option with fresh IDs on import and on duplication', async () => {
    const wrapper = mount(QuestionBankDrawer, {
      props: { open: true, organizationId: 'org-1' },
      global: { plugins: [i18n] },
      attachTo: document.body,
    });
    try {
      await flush();
      document.querySelector<HTMLButtonElement>('.edu-bank-item button')!.click();
      const imported = wrapper.emitted<[AssessmentQuestion]>('select')?.[0]?.[0];
      expect(imported).toBeDefined();
      const questions = ref([imported!]);
      useAssessmentQuestions(questions, ref(false)).duplicateQuestion(0);
      const duplicate = questions.value[1]!;

      expect(new Set(['q-1', imported!.id, duplicate.id]).size).toBe(3);
      const ids = [
        'a',
        'b',
        ...imported!.options!.map((option) => option.id),
        ...duplicate.options!.map((option) => option.id),
      ];
      expect(new Set(ids).size).toBe(6);
      expect(imported!.answerKey).toBe(imported!.options![1]!.id);
      expect(duplicate.answerKey).toBe(duplicate.options![1]!.id);
      expect(duplicate.options!.map((option) => option.label)).toEqual(['A', 'B']);
    } finally {
      wrapper.unmount();
    }
  });
});
