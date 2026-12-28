import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, disposePinia } from 'pinia';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { ApiError } from '@/shared/api/errors';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { i18n } from '@/shared/i18n';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { activityApi, type ActivityAttempt } from './activityApi';
import { actT } from './activityI18n';
import AssessmentRunnerPlugin from './plugins/AssessmentRunnerPlugin.vue';
import ActivityRunnerView from './ActivityRunnerView.vue';
import { loadLocalDraft } from './draftStorage';

type Answers = Record<string, string>;

const conflict = () => new ApiError(409, 'revision_conflict', '');

function attempt(revision: number, answers: Answers, state = 'IN_PROGRESS'): ActivityAttempt {
  return {
    id: 'attempt',
    activityId: 'activity',
    versionId: 'version',
    assignmentId: null,
    participantPersonId: 'student',
    pluginCode: 'platform-math-sprint',
    activityTitle: 'Sums',
    state,
    revision,
    config: {},
    exercise: { items: ['a', 'b', 'c'].map((id) => ({ id, prompt: id })) },
    answers,
    telemetry: {},
    evaluation: {},
    rawScore: null,
    maxScore: null,
    percentage: null,
    passed: null,
    startedAt: null,
    expiresAt: null,
    submittedAt: null,
    evaluatedAt: null,
    reviewNotes: null,
  } as unknown as ActivityAttempt;
}

class Tabs {
  static channels: Tabs[] = [];
  onmessage: ((event: { data: unknown }) => void) | null = null;
  postMessage = vi.fn();
  close = vi.fn();
  constructor(readonly name: string) {
    Tabs.channels.push(this);
  }
  static async notify(): Promise<void> {
    const channel = Tabs.channels.filter((item) => item.name === 'uact_attempt_attempt').at(-1)!;
    channel.onmessage?.({ data: { type: 'revision_updated', revision: 3, tabId: 'peer' } });
    await flushPromises();
  }
}

describe('answers changed in two places', () => {
  let pinia: ReturnType<typeof createPinia>;
  let wrapper: VueWrapper;
  const read = vi.fn<typeof activityApi.getAttempt>();
  const save = vi.fn<typeof activityApi.saveDraft>();
  const submit = vi.fn<typeof activityApi.submitAttempt>();

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    vi.stubGlobal('indexedDB', undefined);
    vi.stubGlobal('BroadcastChannel', Tabs);
    Tabs.channels = [];
    sessionStorage.clear();
    vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(() => {});
    coreAdminSession.set({
      accessToken: 'access',
      refreshToken: 'refresh',
      accessExpiresAt: '',
      sessionExpiresAt: '',
      sessionId: 'runner',
    });
    pinia = createPinia();
    const auth = useAdminAuthStore(pinia);
    auth.status = 'authenticated';
    auth.identity = {
      account: { id: 'account', personId: 'student' },
      roles: [],
      permissions: ['activity.use'],
      locale: 'en-US',
      timezone: 'UTC',
      sessionId: 'runner',
    };
    vi.spyOn(workspaceApi, 'listOperations').mockResolvedValue({
      items: [],
      activeCount: 0,
      total: 0,
    });
    useOperationsCenter(pinia).setOrganizationId('org');
    read.mockReset();
    save.mockReset();
    submit.mockReset();
    vi.spyOn(activityApi, 'getAttempt').mockImplementation(read);
    vi.spyOn(activityApi, 'saveDraft').mockImplementation(save);
    vi.spyOn(activityApi, 'submitAttempt').mockImplementation(submit);
  });

  afterEach(() => {
    wrapper.unmount();
    disposePinia(pinia);
    coreAdminSession.clear();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.useRealTimers();
  });

  async function open(answers: Answers, initial = attempt(2, answers)): Promise<void> {
    read.mockResolvedValueOnce(initial);
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/', component: { template: '<div />' } }],
    });
    wrapper = mount(ActivityRunnerView, {
      props: { attemptId: 'attempt' },
      global: { plugins: [pinia, i18n, router] },
    });
    await flushPromises();
  }
  const shown = () =>
    wrapper.findAll<HTMLInputElement>('input[type="number"]').map((input) => input.element.value);
  const type = (index: number, value: string) =>
    wrapper.findAll('input[type="number"]')[index]!.setValue(value);
  async function autosave(): Promise<void> {
    await vi.advanceTimersByTimeAsync(800);
    await flushPromises();
  }
  const pressSubmit = async () => {
    await wrapper
      .findAll('button')
      .find((button) => button.text() === actT('submit'))!
      .trigger('click');
    await flushPromises();
  };

  function assessment(revision = 2): ActivityAttempt {
    return {
      ...attempt(revision, { q: 'true' }),
      pluginCode: 'platform-assessment',
      exercise: {
        questions: [
          { id: 'q', questionType: 'true_false', content: { prompt: 'Question' }, points: 1 },
        ],
      },
      telemetry: { flagged: { q: true, removed: true } },
    };
  }

  it('restores question flags and saves toggling the last flag without changing an answer', async () => {
    await open({}, assessment());
    const plugin = wrapper.getComponent(AssessmentRunnerPlugin);
    expect(plugin.text()).toContain(actT('unflagQuestion'));
    expect(plugin.text()).not.toContain(actT('flaggedCount') + ': 2');
    save.mockResolvedValueOnce({ saved: true, revision: 3 });
    await plugin
      .findAll('button')
      .find((b) => b.text() === actT('unflagQuestion'))!
      .trigger('click');
    await autosave();
    expect(save).toHaveBeenCalledWith(
      'org',
      'attempt',
      expect.objectContaining({
        answers: { q: 'true' },
        telemetry: expect.objectContaining({ flagged: { q: false } }),
      }),
    );
    expect(plugin.text()).toContain(actT('flagQuestion'));
  });

  it('keeps an explicit retry after an offline submission until the server confirms the submission', async () => {
    await open({}, assessment());
    window.dispatchEvent(new Event('offline'));
    const send = () =>
      wrapper
        .getComponent(AssessmentRunnerPlugin)
        .vm.$emit('submit', { answers: { q: 'true' } }, { flagged: { q: true } });
    send();
    await flushPromises();
    expect(submit).not.toHaveBeenCalled();
    expect(wrapper.text()).toContain(actT('submitPending'));
    read.mockResolvedValue(assessment());
    window.dispatchEvent(new Event('online'));
    await flushPromises();
    expect(wrapper.text()).toContain(actT('retrySubmit'));
    expect(submit).not.toHaveBeenCalled();
    submit.mockResolvedValueOnce({ ...assessment(3), state: 'PENDING_REVIEW' });
    send();
    await flushPromises();
    expect(submit).toHaveBeenCalledTimes(1);
    expect(wrapper.text()).not.toContain(actT('submitPending'));
  });

  it.each([false, true])(
    'reconciles expiry after an offline deadline with pending submission %s',
    async (pending) => {
      vi.useFakeTimers({
        toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'performance'],
      });
      await open({}, { ...assessment(), remainingSeconds: 1 });
      window.dispatchEvent(new Event('offline'));
      if (pending) {
        wrapper
          .getComponent(AssessmentRunnerPlugin)
          .vm.$emit('submit', { answers: { q: 'true' } }, {});
        await flushPromises();
        expect(wrapper.text()).toContain(actT('submitPending'));
      }
      await vi.advanceTimersByTimeAsync(2200);
      expect(read).toHaveBeenCalledTimes(1);
      expect(wrapper.text()).toContain(actT('checkResultOnline'));
      expect(wrapper.text()).not.toContain(actT('retrySubmit'));
      expect(wrapper.find('.uact-runner__timer').exists()).toBe(false);
      read.mockResolvedValueOnce({
        ...assessment(3),
        state: 'EXPIRED',
        percentage: 100,
        rawScore: 1,
        maxScore: 1,
      });
      window.dispatchEvent(new Event('online'));
      await flushPromises();
      expect(read).toHaveBeenCalledTimes(2);
      expect(wrapper.text()).toContain(actT('timeExpiredNote'));
      expect(wrapper.text()).not.toContain(actT('checkResultOnline'));
      expect(save).not.toHaveBeenCalled();
      expect(submit).not.toHaveBeenCalled();
    },
  );

  it('keeps the timeout distinct from an early submission after manual grading', async () => {
    await open(
      {},
      {
        ...assessment(5),
        state: 'EVALUATED',
        resultsPublished: false,
        resultHistory: [
          {
            id: 'timeout',
            fromState: 'IN_PROGRESS',
            toState: 'EXPIRED',
            reason: 'deadline_exceeded',
            createdAt: '2026-12-29T01:00:00Z',
            actorPersonId: 'student',
            metadata: {},
          },
        ],
      },
    );
    expect(wrapper.text()).toContain(actT('timeExpiredNote'));
    expect(wrapper.text()).toContain(actT('pendingPublicationNote'));
    expect(wrapper.find('.uact-runner__timer').exists()).toBe(false);
  });

  it('removes the stale network error after the server confirms expiry', async () => {
    vi.useFakeTimers({
      toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'performance'],
    });
    await open({}, { ...assessment(), remainingSeconds: 1 });
    read.mockRejectedValueOnce(new Error('connection lost'));
    await vi.advanceTimersByTimeAsync(2100);
    await flushPromises();
    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
    window.dispatchEvent(new Event('offline'));
    read.mockResolvedValueOnce({ ...assessment(3), state: 'EXPIRED' });
    window.dispatchEvent(new Event('online'));
    await flushPromises();
    expect(wrapper.text()).toContain(actT('timeExpiredNote'));
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
  });

  it('reconciles an accepted submission after a lost response without submitting twice', async () => {
    await open({}, assessment());
    submit.mockRejectedValueOnce(new Error('connection lost'));
    read.mockResolvedValueOnce({ ...assessment(3), state: 'PENDING_REVIEW' });
    wrapper.getComponent(AssessmentRunnerPlugin).vm.$emit('submit', { answers: { q: 'true' } }, {});
    await flushPromises();
    expect(submit).toHaveBeenCalledTimes(1);
    expect(wrapper.text()).toContain(actT('pendingReviewNote'));
    expect(wrapper.text()).not.toContain(actT('retrySubmit'));
  });

  it('hides a withdrawn review immediately, then fetches the latest result when back online', async () => {
    const result = {
      ...attempt(2, {}, 'EVALUATED'),
      percentage: 100,
      rawScore: 1,
      maxScore: 1,
      pluginCode: 'platform-assessment',
      resultsPublished: true,
      remainingSeconds: 0,
      expiresAt: '2026-10-01T10:00:00Z',
      canRevealAnswers: true,
      exercise: {
        questions: [
          { id: 'q', questionType: 'true_false', content: { prompt: 'True?' }, points: 1 },
        ],
      },
      reviewNotes: 'Overall',
      evaluation: {
        feedback: 'Overall',
        breakdown: [{ questionId: 'q', correct: true, comment: 'Question note' }],
      },
    };
    await open({}, result);
    expect(wrapper.find('.uact-runner__timer').exists()).toBe(false);
    expect(wrapper.text()).toContain('Question note');
    expect(wrapper.text()).not.toContain(actT('timeExpiredNote'));
    expect(wrapper.text()).toContain('Overall');
    const listener = vi
      .mocked(realtimeClient.subscribe)
      .mock.calls.find(([key]) => key === 'user:student')![1];
    read.mockResolvedValueOnce({
      ...result,
      revision: 3,
      resultsPublished: false,
      percentage: null,
      reviewNotes: null,
      evaluation: {},
    });
    listener({
      seq: 1,
      eventId: 'hidden',
      organizationId: 'org',
      channel: 'user:student',
      eventType: 'activity.attempt.results_unpublished',
      aggregateType: 'activity_attempt',
      aggregateId: 'attempt',
      actorAccountId: 'account',
      actorPersonId: 'teacher',
      payload: { attemptId: 'attempt' },
      targetPersonIds: ['student'],
      createdAt: new Date().toISOString(),
    });
    await flushPromises();
    expect(wrapper.text()).not.toContain('Question note');
    expect(wrapper.text()).not.toContain('Overall');
    expect(wrapper.text()).toContain(actT('pendingPublicationNote'));
    window.dispatchEvent(new Event('offline'));
    read.mockResolvedValueOnce({ ...result, revision: 4 });
    window.dispatchEvent(new Event('online'));
    await flushPromises();
    expect(wrapper.text()).toContain('Question note');
  });

  it.each(['words', 'quote'])(
    'awaits the first IME grapheme before a fast %s submission',
    async (submode) => {
      vi.spyOn(activityApi, 'analytics').mockResolvedValue({
        recentAttempts: [],
        summary: {
          totalAttempts: 0,
          completedAttempts: 0,
          passedAttempts: 0,
          averagePercentage: null,
          bestPercentage: null,
        },
      });
      const started = {
        ...attempt(2, {}),
        pluginCode: 'platform-typing',
        typingClock: { state: 'waiting' as const, elapsedMs: 0 },
        exercise: { promptText: 'abc', submode, mode: 'words', language: 'en' },
      };
      let firstSaved!: () => void;
      save.mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            firstSaved = () =>
              resolve({
                saved: true,
                revision: 3,
                typingClock: { state: 'running', elapsedMs: 0 },
              });
          }),
      );
      submit.mockResolvedValueOnce({ ...started, revision: 4, state: 'EVALUATED' });
      await open({}, started);
      const input = wrapper.get<HTMLTextAreaElement>('textarea.uact-arena__input');
      await input.trigger('compositionstart');
      input.element.value = 'pending';
      input.element.dispatchEvent(new InputEvent('input', { bubbles: true, isComposing: true }));
      await flushPromises();
      expect(save).not.toHaveBeenCalled();
      input.element.value = 'a';
      await input.trigger('compositionend');
      await input.setValue('ab');
      await input.setValue('abc');
      await flushPromises();
      expect(save).toHaveBeenCalledTimes(1);
      expect(save.mock.calls[0]![2]).toMatchObject({ revision: 2, answers: { typedText: 'a' } });
      expect(submit).not.toHaveBeenCalled();
      firstSaved();
      await flushPromises();
      expect(submit).toHaveBeenCalledTimes(1);
      expect(submit.mock.calls[0]![2]).toMatchObject({
        revision: 3,
        submission: { typedText: 'abc' },
      });
    },
  );

  it('starts with the first character, flushes pending input and locks typing until resume', async () => {
    vi.spyOn(activityApi, 'analytics').mockResolvedValue({
      recentAttempts: [],
      summary: {
        totalAttempts: 0,
        completedAttempts: 0,
        passedAttempts: 0,
        averagePercentage: null,
        bestPercentage: null,
      },
    });
    const clock = (state: 'waiting' | 'paused' | 'running', elapsedMs: number) => ({
      state,
      elapsedMs,
    });
    const started = {
      ...attempt(2, {}),
      pluginCode: 'platform-typing',
      typingClock: clock('waiting', 0),
      exercise: { promptText: 'abc def', submode: 'words', mode: 'words', language: 'en' },
    };
    save
      .mockResolvedValueOnce({
        saved: true,
        revision: 3,
        typingClock: clock('running', 0),
        expiresAt: null,
      })
      .mockResolvedValueOnce({
        saved: true,
        revision: 4,
        typingClock: clock('running', 4000),
        expiresAt: null,
      })
      .mockResolvedValueOnce({
        saved: true,
        revision: 5,
        typingClock: clock('paused', 4000),
        expiresAt: null,
      })
      .mockResolvedValueOnce({
        saved: true,
        revision: 6,
        typingClock: clock('running', 4000),
        expiresAt: null,
      });
    await open({}, started);
    const input = wrapper.get<HTMLTextAreaElement>('textarea.uact-arena__input');
    const find = (text: string) =>
      wrapper.findAll('button').find((button) => button.text() === text);
    expect(save).not.toHaveBeenCalled();
    await input.setValue('a');
    await flushPromises();
    expect(save).toHaveBeenCalledTimes(1);
    expect(save.mock.calls[0]![2]).toMatchObject({ revision: 2, answers: { typedText: 'a' } });
    await input.setValue('ab');
    await find(actT('typingPause'))!.trigger('click');
    await flushPromises();
    expect(save.mock.calls[1]![2]).toMatchObject({ revision: 3, answers: { typedText: 'ab' } });
    expect(save.mock.calls[2]![2]).toEqual({ revision: 4, typingAction: 'pause' });
    expect(input.element.disabled).toBe(true);
    await vi.advanceTimersByTimeAsync(60000);
    expect(save).toHaveBeenCalledTimes(3);
    expect(submit).not.toHaveBeenCalled();
    await find(actT('typingResume'))!.trigger('click');
    await flushPromises();
    expect(save.mock.calls[3]![2]).toEqual({ revision: 5, typingAction: 'resume' });
    expect(input.element.disabled).toBe(false);
    expect(input.element.value).toBe('ab');
  });

  it('keeps unsaved local answers and takes the other ones from the server', async () => {
    await open({ a: '1', b: '2', c: '3' });
    save
      .mockRejectedValueOnce(conflict())
      .mockResolvedValueOnce({ saved: true, revision: 4 } as never);
    read.mockResolvedValueOnce(attempt(3, { a: '1', b: '20', c: '3' }));
    await type(0, '10');
    await autosave();
    expect(shown()).toEqual(['10', '20', '3']);
    await expect(loadLocalDraft('org', 'student', 'attempt')).resolves.toMatchObject({
      revision: 3,
      answers: { a: '10', b: '20', c: '3' },
    });

    await autosave();
    expect(save).toHaveBeenLastCalledWith(
      'org',
      'attempt',
      expect.objectContaining({ revision: 3, answers: { a: '10', b: '20', c: '3' } }),
    );
    await autosave();
    expect(save).toHaveBeenCalledTimes(2);
  });

  it('prefers the unsaved answer when both sides changed it, including input during the read', async () => {
    await open({ a: '1', b: '2' });
    save.mockRejectedValueOnce(conflict()).mockResolvedValue({ saved: true, revision: 8 } as never);
    let answer!: (value: ActivityAttempt) => void;
    read.mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
    await type(0, '10');
    await autosave();
    await type(2, '30');
    answer(attempt(7, { a: '100', b: '200' }));
    await flushPromises();
    expect(shown()).toEqual(['10', '200', '30']);
    await autosave();
    expect(save).toHaveBeenLastCalledWith(
      'org',
      'attempt',
      expect.objectContaining({ revision: 7, answers: { a: '10', b: '200', c: '30' } }),
    );
  });

  it('merges a change saved by another tab and does not answer with a save of its own', async () => {
    await open({ a: '1', b: '2', c: '' });
    read.mockResolvedValueOnce(attempt(3, { a: '1', b: '20', c: '3' }));
    await Tabs.notify();
    expect(shown()).toEqual(['1', '20', '3']);
    await autosave();
    expect(save).not.toHaveBeenCalled();

    save.mockResolvedValueOnce({ saved: true, revision: 5 } as never);
    await type(0, '10');
    read.mockResolvedValueOnce(attempt(4, { a: '1', b: '20', c: '33' }));
    await Tabs.notify();
    expect(shown()).toEqual(['10', '20', '33']);
    await autosave();
    expect(save).toHaveBeenCalledExactlyOnceWith(
      'org',
      'attempt',
      expect.objectContaining({ revision: 4, answers: { a: '10', b: '20', c: '33' } }),
    );
  });

  it('does not take a saved answer for a local change', async () => {
    await open({ a: '1' });
    save.mockResolvedValueOnce({ saved: true, revision: 3 } as never);
    await type(0, '10');
    await autosave();
    read.mockResolvedValueOnce(attempt(4, { a: '100' }));
    await Tabs.notify();
    expect(shown()[0]).toBe('100');
  });

  it('asks to submit again with the merged answers', async () => {
    await open({ a: '1', b: '2', c: '3' });
    submit.mockRejectedValueOnce(conflict());
    read.mockResolvedValueOnce(attempt(3, { a: '1', b: '20', c: '3' }));
    await type(0, '10');
    await pressSubmit();
    expect(submit).toHaveBeenCalledOnce();
    expect(shown()).toEqual(['10', '20', '3']);
    await vi.advanceTimersByTimeAsync(5_000);
    expect(wrapper.get('[role="alert"]').text()).toContain(actT('submitConflict'));

    submit.mockResolvedValueOnce(attempt(4, { a: '10', b: '20', c: '3' }, 'EVALUATED'));
    await pressSubmit();
    const [rejected, accepted] = submit.mock.calls.map((call) => call[2]);
    expect(accepted).toMatchObject({
      revision: 3,
      submission: { answers: { a: '10', b: '20', c: '3' } },
    });
    expect(accepted!.idempotencyKey).not.toBe(rejected!.idempotencyKey);
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
  });

  it('shows the final answers when the attempt was submitted elsewhere', async () => {
    await open({ a: '1', b: '2', c: '3' });
    await type(0, '10');
    read.mockResolvedValueOnce(attempt(5, { a: '1', b: '20', c: '3' }, 'EVALUATED'));
    await Tabs.notify();
    expect(shown()).toEqual(['1', '20', '3']);
    await autosave();
    expect(save).not.toHaveBeenCalled();
  });
});
