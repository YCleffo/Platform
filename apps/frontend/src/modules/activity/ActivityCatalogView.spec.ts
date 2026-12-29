import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { formatPercent } from '@/shared/formatting/number';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { createPinia, disposePinia } from 'pinia';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { actT } from './activityI18n';
import ActivityStudioView from './ActivityStudioView.vue';
import {
  activityApi,
  type ActivityAttempt,
  type ActivityItem,
  type QuizProgress,
} from './activityApi';
import ActivityCatalogView from './ActivityCatalogView.vue';
import ActivityModulesView from './ActivityModulesView.vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import ActivityRunnerView from './ActivityRunnerView.vue';
import { ApiError } from '@/shared/api/errors';

const item: ActivityItem = {
  id: 'item',
  authorPersonId: 'teacher',
  title: 'First page',
  description: '',
  pluginCode: 'platform-typing',
  pluginTitle: 'Typing',
  category: 'typing',
  status: 'PUBLISHED',
  visibility: 'organization',
  tags: [],
  activeVersionId: 'v1',
  versionNumber: 1,
  timeLimitSeconds: null,
  passingScorePercent: 60,
  maxAttempts: 2,
  updatedAt: '2026-12-12T00:00:00Z',
};

let pinia: ReturnType<typeof createPinia>;
function changeModule(code: string, enabled: boolean) {
  const subscribe = vi.mocked(realtimeClient.subscribe);
  const handler = subscribe.mock.calls.find(([channel]) => channel === 'org:org')![1];
  handler({
    organizationId: 'org',
    channel: 'org:org',
    eventType: 'activity.modules.changed',
    seq: enabled ? 2 : 1,
    eventId: 'event',
    aggregateType: 'activity_module',
    aggregateId: code,
    actorAccountId: 'account',
    actorPersonId: 'teacher',
    targetPersonIds: null,
    createdAt: '2026-12-12T00:00:00Z',
    payload: { code, enabled },
  });
  return flushPromises();
}

beforeEach(() => {
  vi.spyOn(realtimeClient, 'subscribe');
  coreAdminSession.set({
    accessToken: 'access',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'activities',
  });
  pinia = createPinia();
  const auth = useAdminAuthStore(pinia);
  auth.status = 'authenticated';
  auth.identity = {
    account: { id: 'account', personId: 'teacher' },
    roles: [],
    permissions: ['activity.use'],
    locale: 'en-US',
    timezone: 'UTC',
    sessionId: 'activities',
  };
  vi.spyOn(workspaceApi, 'listOperations').mockResolvedValue({
    items: [],
    activeCount: 0,
    total: 0,
  });
  useOperationsCenter(pinia).setOrganizationId('org');
  useOperationsCenter(pinia).capabilities = {
    modules: { activity: true },
    features: { 'activity.platform-typing': true },
    limits: {},
  };
  vi.spyOn(activityApi, 'listModules').mockResolvedValue({
    canManage: false,
    items: [{ code: 'platform-typing', enabled: true, available: true }],
  });
});
afterEach(() => {
  disposePinia(pinia);
  coreAdminSession.clear();
  vi.restoreAllMocks();
});

it('offers only the available module entry points, even when the catalog is empty', async () => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/activities', component: ActivityCatalogView },
      { path: '/activities/mafia', component: { template: '<div />' } },
      {
        path: '/activities/:activityId/run',
        name: 'universal-activity-run',
        component: { template: '<div />' },
      },
    ],
  });
  const modules = vi.mocked(activityApi.listModules);
  const options = {
    canManage: false,
    items: [
      { code: 'platform-cps', enabled: true, available: true },
      { code: 'platform-mafia', enabled: true, available: true },
      { code: 'platform-typing', enabled: false, available: true },
    ],
  };
  modules.mockResolvedValue(options);
  vi.spyOn(activityApi, 'analytics').mockResolvedValue({
    summary: {
      totalAttempts: 0,
      completedAttempts: 0,
      passedAttempts: 0,
      averagePercentage: null,
      bestPercentage: null,
    },
    recentAttempts: [],
  });
  vi.spyOn(activityApi, 'listActivities').mockResolvedValue({
    items: [],
    offset: 0,
    limit: 24,
    nextOffset: null,
  });
  const bootstrap = vi
    .spyOn(activityApi, 'bootstrapPlugin')
    .mockResolvedValue({ ...item, pluginCode: 'platform-cps' });
  await router.push('/activities');
  const wrapper = mount(ActivityCatalogView, { global: { plugins: [pinia, i18n, router] } });
  try {
    await flushPromises();
    expect(wrapper.text()).toContain(actT('cpsTest'));
    expect(wrapper.text()).toContain(actT('mafiaGame'));
    expect(wrapper.text()).not.toContain(actT('typingTrainer'));
    expect(wrapper.text()).not.toContain(actT('activityModules'));
    modules.mockResolvedValue({ ...options, items: options.items.slice(0, 1) });
    await changeModule('platform-mafia', false);
    expect(wrapper.text()).not.toContain(actT('mafiaGame'));
    await wrapper
      .findAll('button')
      .find((button) => button.text() === actT('cpsTest'))!
      .trigger('click');
    await flushPromises();
    expect(bootstrap).toHaveBeenCalledWith('org', 'platform-cps');
    expect(router.currentRoute.value.path).toBe('/activities/item/run');
  } finally {
    wrapper.unmount();
  }
});

it('requires confirmation before closing Mafia rooms and ignores a late result for another organization', async () => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/activities', component: ActivityCatalogView },
      { path: '/activities/modules', component: ActivityModulesView },
    ],
  });
  const mafia = { code: 'platform-mafia', enabled: true, available: true };
  const modules = { canManage: true, items: [mafia] };
  vi.mocked(activityApi.listModules).mockResolvedValue(modules);
  let resolveSave!: (value: typeof modules) => void;
  const save = vi
    .spyOn(activityApi, 'setModule')
    .mockReturnValue(new Promise((resolve) => (resolveSave = resolve)));
  await router.push('/activities/modules');
  const wrapper = mount(ActivityModulesView, {
    attachTo: document.body,
    global: { plugins: [pinia, i18n, router] },
  });
  try {
    await flushPromises();
    const checkbox = wrapper.get<HTMLInputElement>('input[role="switch"]');
    await checkbox.setValue(false);
    expect(save).not.toHaveBeenCalled();
    expect(document.body.textContent).toContain(actT('disableMafiaMessage'));
    const button = [...document.querySelectorAll('button')].find(
      (el) => el.textContent?.trim() === actT('disableModule'),
    );
    button!.click();
    await flushPromises();
    expect(save).toHaveBeenCalledWith('org', 'platform-mafia', false);
    useOperationsCenter(pinia).setOrganizationId('second-org');
    await flushPromises();
    resolveSave({ canManage: true, items: [{ ...mafia, enabled: false }] });
    await flushPromises();
    expect(wrapper.get<HTMLInputElement>('input[role="switch"]').element.checked).toBe(true);
    expect(activityApi.listModules).toHaveBeenLastCalledWith('second-org', expect.any(AbortSignal));
  } finally {
    wrapper.unmount();
  }
});

it('offers only the current participant assignments for a controlled item', async () => {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/activities', component: ActivityCatalogView },
      {
        path: '/activities/:activityId/run',
        name: 'universal-activity-run',
        component: ActivityRunnerView,
      },
    ],
  });
  await router.push('/activities');
  vi.spyOn(activityApi, 'listActivities').mockResolvedValue({
    items: [{ ...item, canStartOpenPractice: false }],
    limit: 24,
    offset: 0,
    nextOffset: null,
  });
  vi.spyOn(activityApi, 'analytics').mockResolvedValue({
    summary: {
      totalAttempts: 0,
      completedAttempts: 0,
      passedAttempts: 0,
      averagePercentage: 0,
      bestPercentage: 0,
    },
    recentAttempts: [],
  });
  const list = vi.spyOn(activityApi, 'listAssignments').mockResolvedValue({
    items: [
      {
        id: 'course',
        activityId: item.id,
        targetType: 'person',
        targetId: 'student',
        createdAt: '2026-01-03T08:00:00Z',
        dueAt: null,
      },
    ],
    offset: 0,
    limit: 10,
    nextOffset: null,
  });
  const wrapper = mount(ActivityCatalogView, {
    attachTo: document.body,
    global: { plugins: [pinia, i18n, router] },
  });
  try {
    await flushPromises();
    expect(wrapper.find('a[href="/activities/item/run"]').exists()).toBe(false);
    await wrapper
      .findAll('button')
      .find((button) => button.text() === actT('chooseAssignment'))!
      .trigger('click');
    await flushPromises();
    expect(list).toHaveBeenCalledWith(
      'org',
      expect.objectContaining({ runnableOnly: true, activityId: 'item' }),
      expect.any(AbortSignal),
    );
    expect(document.body.textContent).toContain(actT('assignmentNoDeadline'));
    expect(
      document.querySelector('a[href="/activities/item/run?assignmentId=course"]'),
    ).not.toBeNull();
  } finally {
    wrapper.unmount();
  }
});

it('shows published percentage points and follows the server offset without refetching analytics', async () => {
  const previous = i18n.global.locale.value;
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/activities', component: ActivityCatalogView }],
  });
  await router.push('/activities');
  const analytics = vi.spyOn(activityApi, 'analytics').mockResolvedValue({
    summary: {
      totalAttempts: 3,
      completedAttempts: 2,
      passedAttempts: 1,
      averagePercentage: '72.25',
      bestPercentage: '88.5',
    },
    recentAttempts: [],
  });
  const list = vi
    .spyOn(activityApi, 'listActivities')
    .mockResolvedValueOnce({ items: [item], offset: 0, limit: 24, nextOffset: 24 })
    .mockResolvedValueOnce({
      items: [{ ...item, id: 'next', title: 'Next page' }],
      offset: 24,
      limit: 24,
      nextOffset: null,
    });
  const wrapper = mount(ActivityCatalogView, { global: { plugins: [pinia, i18n, router] } });
  try {
    await flushPromises();
    const page = wrapper.getComponent(AppCollectionPage);
    expect(page.props('nextOffset')).toBe(24);
    expect(wrapper.text()).toContain('First page');
    expect(wrapper.text()).toContain(actT('runNow'));
    expect(wrapper.text()).not.toContain(actT('newActivity'));
    expect(wrapper.text()).not.toContain(actT('openStudio'));
    expect(wrapper.text()).not.toContain(actT('duplicate'));
    expect(wrapper.findAll('.app-metric-card__value').map((e) => e.element.textContent)).toEqual([
      '3',
      '2',
      formatPercent(72.25, i18n.global.locale.value),
      formatPercent(88.5, i18n.global.locale.value),
    ]);
    page.vm.$emit('update:offset', 24);
    await flushPromises();
    expect(list).toHaveBeenLastCalledWith(
      'org',
      { offset: 24, limit: 24 },
      expect.any(AbortSignal),
    );
    expect(page.props('nextOffset')).toBeNull();
    expect(wrapper.text()).toContain('Next page');
    expect(wrapper.text()).not.toContain('First page');
    expect(analytics).toHaveBeenCalledOnce();
    const store = useOperationsCenter(pinia);
    store.capabilities = { modules: { activity: true }, features: {}, limits: {} };
    await flushPromises();
    expect(wrapper.text()).not.toContain('Next page');
    expect(wrapper.text()).not.toContain(actT('typingTrainer'));
    store.capabilities = {
      modules: { activity: true },
      features: { 'activity.platform-typing': true },
      limits: {},
    };
    await flushPromises();
    expect(wrapper.text()).toContain('Next page');
    expect(list).toHaveBeenCalledTimes(2);
    const language = previous === 'ru' ? 'en' : 'ru';
    const text = language === 'ru' ? 'Точность печати' : 'Typing accuracy';
    list.mockResolvedValueOnce({
      items: [{ ...item, id: 'next', title: 'Next page', description: text }],
      offset: 24,
      limit: 24,
      nextOffset: null,
    });
    i18n.global.locale.value = language;
    await flushPromises();
    expect(list).toHaveBeenCalledTimes(3);
    expect(list).toHaveBeenLastCalledWith(
      'org',
      { offset: 24, limit: 24 },
      expect.any(AbortSignal),
    );
    expect(wrapper.text()).toContain(text);
    expect(analytics).toHaveBeenCalledOnce();
  } finally {
    wrapper.unmount();
    i18n.global.locale.value = previous;
  }
});

async function studio(id?: string, plugin?: string) {
  const auth = useAdminAuthStore(pinia);
  auth.identity!.permissions.push('activity.create');
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      {
        path: '/activities/studio',
        name: 'universal-activity-studio',
        component: ActivityStudioView,
      },
      {
        path: '/activities/studio/:activityId',
        name: 'universal-activity-studio-edit',
        component: ActivityStudioView,
        props: true,
      },
    ],
  });
  await router.push({
    path: id ? '/activities/studio/' + id : '/activities/studio',
    query: plugin ? { plugin } : {},
  });
  const wrapper = mount(RouterView, { global: { plugins: [pinia, i18n, router] } });
  await flushPromises();
  return { wrapper, auth, router, ops: useOperationsCenter(pinia) };
}

it('suspends a disabled quiz editor and restores its unsaved question when the module returns', async () => {
  const quiz = {
    code: 'platform-quiz',
    title: 'Quiz',
    category: 'quiz',
    version: 1,
    capabilities: [],
    configSchema: {},
    defaultConfig: {},
  };
  const plugins = vi.spyOn(activityApi, 'listPlugins').mockResolvedValue({ items: [quiz] });
  const { wrapper } = await studio(undefined, quiz.code);
  try {
    await wrapper.get('#asm-title').setValue('Draft');
    await wrapper.get('[id^="asm-prompt-"]').setValue('Unsaved question');
    plugins.mockResolvedValue({ items: [] });
    await changeModule(quiz.code, false);
    expect(wrapper.text()).toContain(actT('activityUnavailable'));
    expect(wrapper.find('#asm-title').exists()).toBe(false);
    plugins.mockResolvedValue({ items: [quiz] });
    await changeModule(quiz.code, true);
    expect(wrapper.get<HTMLInputElement>('#asm-title').element.value).toBe('Draft');
    expect(wrapper.get<HTMLInputElement>('[id^="asm-prompt-"]').element.value).toBe(
      'Unsaved question',
    );
  } finally {
    wrapper.unmount();
  }
});

it('creates and previews a topic board in the shared constructor with an explicit correct answer', async () => {
  vi.spyOn(activityApi, 'listPlugins').mockResolvedValue({
    items: ['platform-assessment', 'platform-quiz'].map((code) => ({
      code,
      title: code,
      category: 'quiz',
      version: 1,
      capabilities: [],
      configSchema: {},
      defaultConfig: {},
    })),
  });
  const create = vi.spyOn(activityApi, 'createActivity').mockResolvedValue({
    ...item,
    pluginCode: 'platform-quiz',
  });
  vi.spyOn(activityApi, 'getActivity').mockResolvedValue({
    ...item,
    pluginCode: 'platform-quiz',
  });
  const { wrapper } = await studio(undefined, 'platform-quiz');
  const button = (key: Parameters<typeof actT>[0]) =>
    wrapper.findAll('button').find((item) => item.text() === actT(key))!;
  try {
    await wrapper.get('#asm-title').setValue('Quiz');
    await wrapper.get('[id^="asm-topic-"]').setValue('Numbers');
    await wrapper.get('[id^="asm-prompt-"]').setValue('One plus one');
    const options = wrapper.findAll('[id^="asm-option-"]');
    expect(options).toHaveLength(4);
    for (const [index, option] of options.entries()) await option.setValue(String(index + 1));
    await button('publishQuiz').trigger('click');
    expect(wrapper.text()).toContain(actT('validationAnswerRequired', { num: 1 }));
    expect(create).not.toHaveBeenCalled();
    const selectCorrect = () => {
      const correct = wrapper
        .findAllComponents(AppDropdown)
        .find(
          (field) =>
            field.attributes('id')?.startsWith('asm-correct-') ||
            field.find('[id^="asm-correct-"]').exists(),
        )!;
      const id = wrapper.findAll('[id^="asm-option-"]')[1]!.attributes('id')!.split('opt_').at(-1);
      correct.vm.$emit('update:modelValue', 'opt_' + id);
    };
    selectCorrect();
    await button('addQuestion').trigger('click');
    await flushPromises();
    await wrapper.get('input[id^="asm-final-"]').setValue(true);
    await wrapper.get('[id^="asm-prompt-"]').setValue('Two plus zero');
    for (const [index, option] of wrapper.findAll('[id^="asm-option-"]').entries()) {
      await option.setValue(String(index + 1));
    }
    selectCorrect();
    await button('assessmentPreview').trigger('click');
    expect(wrapper.text()).toContain('Numbers');
    expect(wrapper.text()).toContain(actT('quizFinal'));
    expect(create).not.toHaveBeenCalled();
    await button('exitPreview').trigger('click');
    await button('publishQuiz').trigger('click');
    await flushPromises();
    expect(create).toHaveBeenCalledWith(
      'org',
      expect.objectContaining({
        pluginCode: 'platform-quiz',
        title: 'Quiz',
        publish: true,
        maxAttempts: 0,
        timeLimitSeconds: null,
        config: expect.objectContaining({ shuffleOptions: true, openPractice: true }),
        content: {
          questions: [
            expect.objectContaining({ topic: 'Numbers', points: 100, final: false }),
            expect.objectContaining({ points: 1000, final: true }),
          ],
        },
      }),
    );
  } finally {
    wrapper.unmount();
  }
});

it('reconciles an accepted quiz answer after a lost response and submits only the saved board', async () => {
  const questions = ['first', 'last'].map((id, index) => ({
    id,
    points: index ? 1000 : 100,
    questionType: 'single_choice',
    content: {
      prompt: id,
      options: [
        { id: 'a', label: 'Yes' },
        { id: 'b', label: 'No' },
      ],
    },
  }));
  const progress: QuizProgress = { started: false, teams: [], scores: [0], played: [] };
  const base: ActivityAttempt = {
    id: 'attempt',
    activityId: 'item',
    versionId: 'v1',
    assignmentId: null,
    participantPersonId: 'teacher',
    state: 'IN_PROGRESS',
    revision: 1,
    seed: 1,
    pluginCode: 'platform-quiz',
    activityTitle: 'Quiz',
    config: {},
    exercise: {
      questions,
      board: { first: { topic: 'Numbers', final: false }, last: { topic: '', final: true } },
    },
    answers: {},
    quiz: progress,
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
  };
  const started = { ...progress, started: true };
  const first: QuizProgress = {
    ...started,
    scores: [100],
    played: [{ questionId: 'first', team: null, optionId: 'a', correct: true, points: 100 }],
  };
  const complete: QuizProgress = {
    ...first,
    played: [
      ...first.played,
      { questionId: 'last', team: null, optionId: null, correct: false, points: 0 },
    ],
  };
  const savedAnswers = { teams: [], choices: { first: { team: null, optionId: 'a' } } };
  const read = vi
    .spyOn(activityApi, 'getAttempt')
    .mockResolvedValueOnce(base)
    .mockResolvedValue({ ...base, revision: 3, quiz: first, answers: savedAnswers });
  const checkpoint = vi
    .spyOn(activityApi, 'saveDraft')
    .mockResolvedValueOnce({ saved: true, revision: 2, quiz: started })
    .mockRejectedValueOnce(new Error('Lost response'))
    .mockRejectedValueOnce(new ApiError(409, 'revision_conflict', ''))
    .mockResolvedValueOnce({ saved: true, revision: 4, quiz: complete });
  const submit = vi.spyOn(activityApi, 'submitAttempt').mockResolvedValue({
    ...base,
    state: 'EVALUATED',
    revision: 5,
    quiz: complete,
    rawScore: 100,
    maxScore: 1100,
    percentage: 9.09,
  });
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/activities/attempts/:attemptId', component: ActivityRunnerView, props: true },
    ],
  });
  await router.push('/activities/attempts/attempt');
  const wrapper = mount(RouterView, {
    attachTo: document.body,
    global: { plugins: [pinia, i18n, router] },
  });
  const click = async (label: string) => {
    const buttons = document.querySelectorAll<HTMLButtonElement>('[role=dialog] button');
    const button = [...(buttons.length ? buttons : document.querySelectorAll('button'))].find(
      (el) => el.textContent?.trim() === label,
    );
    button!.click();
    await flushPromises();
  };
  try {
    await flushPromises();
    await click(actT('quizStart'));
    expect(wrapper.text()).toContain(actT('quizFinalLocked'));
    expect(wrapper.text()).not.toContain(actT('saveDraft'));
    await wrapper.get('.quiz__board button').trigger('click');
    await flushPromises();
    document.querySelector<HTMLInputElement>('input[type=radio][value=a]')!.click();
    await flushPromises();
    await click(actT('quizAnswer'));
    expect(checkpoint).toHaveBeenLastCalledWith('org', 'attempt', {
      revision: 2,
      answers: savedAnswers,
      telemetry: {},
    });
    expect(wrapper.text()).toContain(actT('quizFinalLocked'));
    await click(actT('retrySync'));
    expect(checkpoint).toHaveBeenCalledTimes(3);
    expect(read).toHaveBeenCalledTimes(2);
    expect(wrapper.text()).not.toContain(actT('quizFinalLocked'));
    expect(document.body.textContent).toContain(actT('correctLabel'));
    await click(actT('quizBack'));
    await changeModule('platform-quiz', false);
    expect(wrapper.text()).toContain(actT('activityUnavailable'));
    expect(wrapper.find('.quiz__board').exists()).toBe(false);
    await changeModule('platform-typing', true);
    expect(read).toHaveBeenCalledTimes(2);
    await changeModule('platform-quiz', true);
    expect(read).toHaveBeenCalledTimes(3);
    expect(wrapper.text()).toContain(actT('correctLabel'));
    await wrapper
      .findAll('button')
      .find((button) => button.text().includes(actT('quizFinal')))!
      .trigger('click');
    await flushPromises();
    await click(actT('quizSkip'));
    await click(actT('quizFinish'));
    expect(submit).toHaveBeenCalledOnce();
    expect(submit).toHaveBeenCalledWith(
      'org',
      'attempt',
      expect.objectContaining({
        revision: 4,
        submission: {
          answers: {
            teams: [],
            choices: { ...savedAnswers.choices, last: { team: null, optionId: null } },
          },
        },
      }),
    );
    expect(wrapper.text()).toContain(actT('skippedLabel'));
  } finally {
    wrapper.unmount();
  }
});

it('preserves the server content and revision when editing metadata, then drops the form when access is revoked', async () => {
  const existing = {
    ...item,
    status: 'DRAFT' as const,
    content: { tasks: [1] },
    config: { mode: 'custom' },
  };
  const get = vi.spyOn(activityApi, 'getActivity').mockResolvedValue(existing);
  const update = vi
    .spyOn(activityApi, 'updateActivity')
    .mockResolvedValue({ ...existing, title: 'Revised' });
  const { wrapper, auth } = await studio(existing.id);
  try {
    expect(get).toHaveBeenCalledOnce();
    await wrapper.get('input#uact-title').setValue('Revised');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(update).toHaveBeenCalledOnce();
    expect(update).toHaveBeenCalledWith('org', 'item', {
      title: 'Revised',
      description: '',
      passingScorePercent: 60,
      timeLimitSeconds: null,
      publish: false,
      expectedUpdatedAt: existing.updatedAt,
    });
    auth.identity!.permissions = ['activity.use'];
    await flushPromises();
    expect(wrapper.find('form').exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
});

it('loads an existing assessment once and keeps the original timer, visibility and answer keys on a title edit', async () => {
  const existing = {
    ...item,
    pluginCode: 'platform-assessment',
    status: 'DRAFT' as const,
    timeLimitSeconds: 30,
    visibility: 'private',
    config: { examOnly: false },
    content: {
      questions: [
        {
          id: 'one',
          type: 'short_text',
          points: 2,
          prompt: 'Question A',
          answerKey: 'value',
          explanation: 'why',
        },
      ],
    },
  };
  const get = vi.spyOn(activityApi, 'getActivity').mockResolvedValue(existing);
  const update = vi
    .spyOn(activityApi, 'updateActivity')
    .mockResolvedValue({ ...existing, title: 'Renamed' });
  const { wrapper } = await studio(existing.id);
  try {
    expect(get).toHaveBeenCalledOnce();
    expect(wrapper.findAll('.edu-question-card')).toHaveLength(1);
    const title = wrapper
      .findAll('input')
      .find((input) => (input.element as HTMLInputElement).value === existing.title);
    expect(title).toBeDefined();
    await title!.setValue('Renamed');
    const save = wrapper.findAll('button').find((btn) => btn.text() === actT('saveDraft'));
    await save!.trigger('click');
    await flushPromises();
    expect(update).toHaveBeenCalledOnce();
    expect(update).toHaveBeenCalledWith(
      'org',
      existing.id,
      expect.objectContaining({
        title: 'Renamed',
        timeLimitSeconds: 30,
        expectedUpdatedAt: existing.updatedAt,
      }),
    );
    const changes = update.mock.calls[0]![2];
    expect(changes).not.toHaveProperty('content');
    expect(changes).not.toHaveProperty('visibility');
    expect(changes.config).not.toHaveProperty('examOnly');
    expect(changes.config).not.toHaveProperty('openPractice');
  } finally {
    wrapper.unmount();
  }
});

it.each([
  { roles: [], editable: false },
  { roles: ['core.admin'], editable: true },
  { roles: ['core.superadmin'], editable: true },
])(
  'limits editing another author’s work to administrators ($roles)',
  async ({ roles, editable }) => {
    const auth = useAdminAuthStore(pinia);
    auth.identity!.roles = roles;
    auth.identity!.permissions.push('core.organizations.manage', 'organizations.manage');
    vi.spyOn(activityApi, 'getActivity').mockResolvedValue({ ...item, authorPersonId: 'other' });
    const { wrapper } = await studio(item.id);
    try {
      expect(wrapper.find('form').exists()).toBe(editable);
      if (editable) {
        auth.identity!.roles = [];
        await flushPromises();
        expect(wrapper.find('form').exists()).toBe(false);
      }
    } finally {
      wrapper.unmount();
    }
  },
);

it('does not edit an unauthorized assessment or accept a stale response after changing organizations', async () => {
  let complete!: (item: ActivityItem) => void;
  const get = vi
    .spyOn(activityApi, 'getActivity')
    .mockReturnValueOnce(
      new Promise((resolve) => {
        complete = resolve;
      }),
    )
    .mockResolvedValueOnce({ ...item, authorPersonId: 'other', title: 'Private' });
  const { wrapper, ops } = await studio(item.id);
  try {
    const signal = get.mock.calls[0]![2];
    ops.setOrganizationId('other-org');
    await flushPromises();
    expect(signal?.aborted).toBe(true);
    expect(get).toHaveBeenLastCalledWith('other-org', item.id, expect.any(AbortSignal));
    complete(item);
    await flushPromises();
    expect(wrapper.find('form').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Private');
    expect(wrapper.text()).not.toContain(item.title);
  } finally {
    wrapper.unmount();
  }
});

it('ignores a delayed save from the previous organization instead of redirecting a fresh editor', async () => {
  vi.spyOn(activityApi, 'listPlugins').mockResolvedValue({
    items: [
      {
        code: item.pluginCode,
        title: item.pluginTitle,
        category: item.category,
        version: 1,
        capabilities: [],
        configSchema: {},
        defaultConfig: {},
      },
    ],
  });
  let complete!: (item: ActivityItem) => void;
  const create = vi.spyOn(activityApi, 'createActivity').mockReturnValueOnce(
    new Promise((resolve) => {
      complete = resolve;
    }),
  );
  const { wrapper, ops, router } = await studio();
  try {
    await wrapper.get('input#uact-title').setValue('Pending');
    const form = wrapper.get('form');
    await form.trigger('submit');
    await form.trigger('submit');
    expect(create).toHaveBeenCalledOnce();
    ops.setOrganizationId('other-org');
    await flushPromises();
    expect((wrapper.get('input#uact-title').element as HTMLInputElement).value).toBe('');
    complete(item);
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('universal-activity-studio');
    expect(wrapper.text()).not.toContain('Pending');
  } finally {
    wrapper.unmount();
  }
});
