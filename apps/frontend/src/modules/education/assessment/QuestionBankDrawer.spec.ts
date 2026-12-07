import { flushPromises, mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import QuestionBankDrawer from './QuestionBankDrawer.vue';
import { activityApi } from '@/modules/activity/activityApi';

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
          answerKey: 'a',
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

      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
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
});
