import { flushPromises, mount } from '@vue/test-utils';
import { nextTick, ref } from 'vue';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { ApiError } from '@/shared/api/errors';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { actT } from '../activityI18n';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import QuestionBankDrawer from './QuestionBankDrawer.vue';
import { activityApi, type UniversalQuestionBankItem } from '../activityApi';
import { useAssessmentQuestions } from '../composables/useAssessmentQuestions';
import type { AssessmentQuestion } from '../assessmentTypes';

vi.mock('@/modules/activity/activityApi', () => ({
  activityApi: {
    listQuestionBank: vi.fn(),
    importQuestionBank: vi.fn(),
    archiveQuestionBankItem: vi.fn(),
  },
}));

async function flush(): Promise<void> {
  await flushPromises();
  await nextTick();
}

const question: UniversalQuestionBankItem = {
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
  explanation: '',
  defaultPoints: 1,
  archivedAt: null,
  updatedAt: '2026-01-01T00:00:00Z',
};

function mountDrawer() {
  return mount(QuestionBankDrawer, {
    props: { open: true, organizationId: 'org-1' },
    global: { plugins: [i18n] },
    attachTo: document.body,
  });
}

const initialPage = { offset: 0, limit: 50, nextOffset: null };

function deferredQuestions() {
  let resolve!: (value: { items: UniversalQuestionBankItem[] }) => void;
  const promise = new Promise<{ items: UniversalQuestionBankItem[] }>((accept) => {
    resolve = accept;
  });
  return { promise: promise.then((value) => ({ ...initialPage, ...value })), resolve };
}

describe('QuestionBankDrawer', () => {
  beforeEach(() => {
    vi.mocked(activityApi.importQuestionBank).mockReset();
    vi.mocked(activityApi.listQuestionBank)
      .mockReset()
      .mockResolvedValue({ ...initialPage, items: [question] });
  });

  it('requests a bank page and resets the offset on search', async () => {
    const list = vi.mocked(activityApi.listQuestionBank).mockImplementation(async (_, params) => ({
      items: [question],
      offset: params?.offset ?? 0,
      limit: 50,
      nextOffset: params?.offset ? null : 50,
    }));
    const wrapper = mountDrawer();
    try {
      await flush();
      wrapper.getComponent(AppPagination).vm.$emit('update:offset', 50);
      await flush();
      expect(list.mock.lastCall?.[1]).toMatchObject({ offset: 50, limit: 50 });
      const search = document.querySelector<HTMLInputElement>('#question-bank-search')!;
      search.value = 'Pick';
      search.dispatchEvent(new Event('input', { bubbles: true }));
      await flush();
      expect(list.mock.lastCall?.[1]).toMatchObject({ q: 'Pick', offset: 0, limit: 50 });
      expect(list).toHaveBeenCalledTimes(3);
    } finally {
      wrapper.unmount();
    }
  });

  it('imports a confirmed JSON batch from an empty bank and reports skipped duplicates', async () => {
    vi.mocked(activityApi.listQuestionBank).mockResolvedValueOnce({ ...initialPage, items: [] });
    const send = vi.mocked(activityApi.importQuestionBank).mockResolvedValue({
      items: [question],
      importedCount: 1,
      skippedCount: 1,
    });
    const wrapper = mountDrawer();
    try {
      await flush();
      const panel = wrapper.getComponent(AppDisclosure);
      await panel.get('button').trigger('click');
      const items = [question, question];
      panel
        .getComponent(AppFileDropzone)
        .vm.$emit('select', [new File([JSON.stringify({ items })], 'bank.json')]);
      await flush();
      expect(send).not.toHaveBeenCalled();
      const submit = panel
        .findAllComponents(AppButton)
        .find((button) => button.props('leadingIcon') === 'upload')!;
      void submit.trigger('click');
      await submit.trigger('click');
      await flush();
      expect(send).toHaveBeenCalledTimes(1);
      expect(send).toHaveBeenCalledWith('org-1', items, expect.anything());
      expect(panel.get('[role="status"]').text()).toBe(
        actT('bankImportResult', { added: 1, skipped: 1 }),
      );
      expect(activityApi.listQuestionBank).toHaveBeenCalledTimes(2);
      expect(document.body.textContent).toContain('Pick one');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps failed rows identifiable and discards a pending import when the organization changes', async () => {
    const send = vi
      .mocked(activityApi.importQuestionBank)
      .mockRejectedValueOnce(new ApiError(422, 'invalid_answer_key', '', null, { itemNumber: 2 }))
      .mockReturnValueOnce(new Promise(() => {}));
    const wrapper = mountDrawer();
    try {
      await flush();
      const panel = wrapper.getComponent(AppDisclosure);
      await panel.get('button').trigger('click');
      const input = panel.getComponent(AppFileDropzone);
      for (const data of [
        '{',
        '{"items":[]}',
        JSON.stringify({ items: Array(201).fill(question) }),
      ]) {
        input.vm.$emit('select', [new File([data], 'bank.json')]);
        await flush();
        expect(input.props('error')).toBe(actT('bankInvalidFile'));
        expect(send).not.toHaveBeenCalled();
      }
      input.vm.$emit('select', [
        new File([JSON.stringify({ items: [question, {}] })], 'bank.json'),
      ]);
      await flush();
      const submit = panel
        .findAllComponents(AppButton)
        .find((button) => button.props('leadingIcon') === 'upload')!;
      await submit.trigger('click');
      await flush();
      expect(input.props('error')).toBe(actT('bankInvalidItem', { num: 2 }));
      await submit.trigger('click');
      const signal = send.mock.calls[1]![2];
      await wrapper.setProps({ organizationId: 'org-2' });
      await flush();
      expect(signal.aborted).toBe(true);
      expect(wrapper.getComponent(AppFileDropzone).props('modelValue')).toBeNull();
      expect(wrapper.getComponent(AppFileDropzone).props('error')).toBe('');
    } finally {
      wrapper.unmount();
    }
  });

  it('offers only question types supported by the assessment constructor', async () => {
    vi.mocked(activityApi.listQuestionBank).mockResolvedValueOnce({
      ...initialPage,
      items: [
        question,
        {
          ...question,
          id: 'q-unsupported',
          questionType: 'practice_plugin_question',
          content: { prompt: 'Unsupported question' },
        },
      ],
    });
    const wrapper = mountDrawer();
    try {
      await flush();
      const dialog = document.querySelector('[role="dialog"]');
      expect(dialog?.textContent).toContain('Pick one');
      expect(dialog?.textContent).not.toContain('Unsupported question');
    } finally {
      wrapper.unmount();
    }
  });

  it('uses the shared dialog lifecycle, focuses search and emits close on Escape', async () => {
    const wrapper = mountDrawer();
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
    const wrapper = mountDrawer();
    try {
      await flush();
      await wrapper.getComponent(AppItemList).get('.app-item-list__row button').trigger('click');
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

  it('aborts superseded requests and ignores a late response from another organization', async () => {
    const first = deferredQuestions();
    const second = deferredQuestions();
    const pendingSearch = deferredQuestions();
    const list = vi
      .mocked(activityApi.listQuestionBank)
      .mockReturnValueOnce(first.promise)
      .mockReturnValueOnce(second.promise)
      .mockReturnValueOnce(pendingSearch.promise);
    const wrapper = mountDrawer();
    try {
      const firstSignal = list.mock.calls[0]?.[2];
      await wrapper.setProps({ organizationId: 'org-2' });
      expect(firstSignal?.aborted).toBe(true);

      first.resolve({ items: [question] });
      await flush();
      expect(document.querySelector('.app-content-state__loading')).not.toBeNull();
      expect(document.body.textContent).not.toContain('Pick one');

      second.resolve({ items: [{ ...question, content: { prompt: 'Current organization' } }] });
      await flush();
      expect(document.querySelector('.app-item-list')?.textContent).toContain(
        'Current organization',
      );

      const search = document.querySelector<HTMLInputElement>('#question-bank-search')!;
      search.value = 'new query';
      search.dispatchEvent(new Event('input', { bubbles: true }));
      await flush();
      expect(list).toHaveBeenLastCalledWith(
        'org-2',
        { q: 'new query', difficulty: undefined, offset: 0, limit: 50 },
        expect.anything(),
      );
      const searchSignal = list.mock.calls[2]?.[2];
      await wrapper.setProps({ open: false });
      expect(searchSignal?.aborted).toBe(true);
      pendingSearch.resolve({ items: [question] });
      await flush();
      expect(document.body.textContent).not.toContain('Pick one');
    } finally {
      wrapper.unmount();
    }
  });

  it('archives once, keeps the query and restores from the archive without inserting the question', async () => {
    let archived = false;
    vi.mocked(activityApi.listQuestionBank).mockImplementation(async (_, params) => ({
      ...initialPage,
      items: !!params?.archived === archived ? [question] : [],
    }));
    const change = vi
      .mocked(activityApi.archiveQuestionBankItem)
      .mockImplementation(async (_, id, restore) => {
        archived = !restore;
        return { id, archived };
      });
    const wrapper = mountDrawer();
    try {
      await flush();
      const search = document.querySelector<HTMLInputElement>('#question-bank-search')!;
      search.value = 'Pick';
      search.dispatchEvent(new Event('input', { bubbles: true }));
      await flush();
      const button = (command: 'archive' | 'restore') =>
        wrapper
          .getComponent(AppItemList)
          .findAllComponents(AppButton)
          .find((action) => action.props('label') === actT(command))!;
      const archive = button('archive');
      void archive.trigger('click');
      await archive.trigger('click');
      await flush();
      expect(change).toHaveBeenCalledTimes(1);
      expect(change).toHaveBeenCalledWith('org-1', 'q-1', false);
      expect(document.activeElement).toBe(search);
      expect(document.body.textContent).not.toContain('Pick one');
      document.querySelector<HTMLInputElement>('#question-bank-archived')!.click();
      await flush();
      expect(activityApi.listQuestionBank).toHaveBeenLastCalledWith(
        'org-1',
        expect.objectContaining({ archived: true, q: 'Pick' }),
        expect.anything(),
      );
      expect(wrapper.getComponent(AppItemList).text()).not.toContain(actT('addQuestion'));
      await button('restore').trigger('click');
      await flush();
      expect(change).toHaveBeenLastCalledWith('org-1', 'q-1', true);
      expect(wrapper.emitted('select')).toBeUndefined();
      expect(document.body.textContent).not.toContain('Pick one');
    } finally {
      wrapper.unmount();
    }
  });

  it('does not expose a late archive error to another organization', async () => {
    let reject!: (error: Error) => void;
    vi.mocked(activityApi.archiveQuestionBankItem).mockReturnValueOnce(
      new Promise((_, fail) => {
        reject = fail;
      }),
    );
    const wrapper = mountDrawer();
    try {
      await flush();
      await wrapper
        .getComponent(AppItemList)
        .findAllComponents(AppButton)
        .find((action) => action.props('label') === actT('archive'))!
        .trigger('click');
      await wrapper.setProps({ organizationId: 'org-2' });
      await flush();
      reject(new ApiError(403, 'access_denied', 'Denied'));
      await flush();
      expect(document.querySelector('[role="alert"]')).toBeNull();
      expect(document.body.textContent).toContain('Pick one');
    } finally {
      wrapper.unmount();
    }
  });

  it('announces a failed request and can retry through the shared error state', async () => {
    const list = vi
      .mocked(activityApi.listQuestionBank)
      .mockRejectedValueOnce(new ApiError(503, 'service_unavailable', 'Internal details'));
    const wrapper = mountDrawer();
    try {
      await flush();
      const error = document.querySelector('.app-error[role="alert"]');
      expect(error?.textContent).toContain(i18n.global.t('errors.generic'));
      expect(error?.textContent).not.toContain('Internal details');
      expect(document.querySelector('.app-item-list')).toBeNull();
      await wrapper.getComponent(AppErrorState).get('button').trigger('click');
      await flush();
      expect(list).toHaveBeenCalledTimes(2);
      expect(document.querySelector('.app-error')).toBeNull();
      expect(document.querySelector('.app-item-list')?.textContent).toContain('Pick one');
    } finally {
      wrapper.unmount();
    }
  });
});
