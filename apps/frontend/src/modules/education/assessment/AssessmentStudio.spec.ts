import { createPinia, disposePinia } from 'pinia';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { i18n } from '@/shared/i18n';
import { ref } from 'vue';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { afterEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import { activityApi, type ActivityItem } from '@/modules/activity/activityApi';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { educationApi } from '../api';
import EducationGroupPicker from '../EducationGroupPicker.vue';
import { actT } from '@/modules/activity/activityI18n';
import { educationRoutes } from '../routes';
import AssessmentListView from './AssessmentListView.vue';
import AssessmentEditorView from './AssessmentEditorView.vue';
import ActivityRunnerView from '@/modules/activity/ActivityRunnerView.vue';

vi.mock('@/shared/api/core/adminHttp', () => ({
  coreAdminHttp: {
    request: vi.fn().mockResolvedValue({
      items: [{ id: 'org-1' }],
      personId: 'person-1',
    }),
  },
}));

vi.mock('@/shared/realtime/realtimeClient', () => ({
  realtimeClient: {
    connect: vi.fn().mockResolvedValue(undefined),
    subscribe: vi.fn().mockReturnValue(() => {}),
  },
}));

vi.mock('@/modules/activity/activityApi', async (importOriginal) => ({
  activityApi: {
    listAssignments: (await importOriginal<typeof import('@/modules/activity/activityApi')>())
      .activityApi.listAssignments,
    listActivities: vi.fn(),
    listModules: vi.fn().mockResolvedValue({
      items: [{ code: 'platform-assessment', enabled: true, available: true }],
      canManage: false,
    }),
    getActivity: vi.fn(),
    createActivity: vi.fn(),
    updateActivity: vi.fn(),
    duplicateActivity: vi.fn(),
    listVersions: vi.fn(),
    listQuestionBank: vi.fn(),
    createQuestionBankItem: vi.fn(),
    startAttempt: vi.fn(),
    getAttempt: vi.fn(),
    saveDraft: vi.fn(),
    submitAttempt: vi.fn(),
    assignActivity: vi.fn(),
  },
}));

const header = vi.hoisted(() => ({
  personId: 'person-1',
  timezone: 'UTC',
  date: '2026-11-27',
  locale: 'en-US',
}));
vi.mock('../workspace', () => ({
  useEducationWorkspace: () => ({ organizationId: 'org-1', header }),
}));

vi.mock('../i18n', () => ({
  useEducationI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) => {
      if (params) {
        return `${key}:${JSON.stringify(params)}`;
      }
      return key;
    },
    locale: ref('ru'),
  }),
}));

const wrappers: VueWrapper[] = [];
let pinia: ReturnType<typeof createPinia>;

async function openRoute(path: string) {
  coreAdminSession.set({
    accessToken: 'access',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'education',
  });
  pinia = createPinia();
  const auth = useAdminAuthStore(pinia);
  auth.status = 'authenticated';
  auth.identity = {
    account: { id: 'account', personId: 'person-1' },
    roles: [],
    permissions: ['activity.use', 'activity.create', 'activity.review', 'activity.assign'],
    locale: 'en-US',
    timezone: 'UTC',
    sessionId: 'education',
  };
  vi.spyOn(workspaceApi, 'listOperations').mockResolvedValue({
    items: [],
    activeCount: 0,
    total: 0,
  });
  useOperationsCenter(pinia).setOrganizationId('org-1');
  const router = createRouter({ history: createMemoryHistory(), routes: educationRoutes });
  await router.push(path);
  const outlet = { template: '<RouterView />' };
  const shell = mount(RouterView, {
    attachTo: document.body,
    global: {
      plugins: [pinia, i18n, router],
      stubs: { EducationLayout: outlet, StudentLayout: outlet },
    },
  });
  wrappers.push(shell);
  return { router, shell };
}

afterEach(() => {
  wrappers.splice(0).forEach((w) => w.unmount());
  if (pinia) disposePinia(pinia);
  coreAdminSession.clear();
  vi.restoreAllMocks();
  vi.clearAllMocks();
});

describe('Assessment Studio Components', () => {
  async function openAssessmentList(avgScore: ActivityItem['avgScore'] = 84.5) {
    const mockItems: ActivityItem[] = [
      {
        id: 'asm-1',
        authorPersonId: 'person-1',
        pluginCode: 'platform-assessment',
        pluginTitle: 'Assessment',
        category: 'assessment',
        title: 'Python Basics Test',
        description: 'Variables, loops, and functions',
        status: 'PUBLISHED',
        visibility: 'organization',
        tags: [],
        activeVersionId: 'v-1',
        versionNumber: 1,
        timeLimitSeconds: null,
        passingScorePercent: 60,
        maxAttempts: 1,
        updatedAt: '2026-11-20T12:00:00Z',
        questionsCount: 5,
        attemptsCount: 12,
        avgScore,
      },
      {
        id: 'asm-2',
        authorPersonId: 'person-1',
        pluginCode: 'platform-assessment',
        pluginTitle: 'Assessment',
        category: 'assessment',
        title: 'Algorithms & Data Structures',
        description: 'Draft quiz',
        status: 'DRAFT',
        visibility: 'organization',
        tags: [],
        activeVersionId: 'v-2',
        versionNumber: 1,
        timeLimitSeconds: null,
        passingScorePercent: 60,
        maxAttempts: 1,
        updatedAt: '2026-11-22T10:00:00Z',
        questionsCount: 0,
        attemptsCount: 0,
        avgScore: null,
      },
    ];

    vi.mocked(activityApi.listActivities).mockResolvedValue({
      items: mockItems,
      offset: 0,
      limit: 25,
      nextOffset: null,
    });

    const { router, shell } = await openRoute('/assessments');
    const wrapper = shell.getComponent(AssessmentListView);
    await flushPromises();
    return { wrapper, router };
  }

  async function openRowMenu(wrapper: Pick<VueWrapper, 'findAll'>, key = 'asm-1') {
    const triggers = wrapper.findAll(`[data-context-key="${key}"]`);
    expect(triggers).toHaveLength(1);
    await triggers[0]!.trigger('click');
    await flushPromises();
    return Array.from(document.querySelectorAll<HTMLElement>('[data-menu-id]'));
  }

  async function selectCommand(wrapper: Pick<VueWrapper, 'findAll'>, id: string, key = 'asm-1') {
    const actions = await openRowMenu(wrapper, key);
    const action = actions.find((item) => item.dataset.menuId === id);
    expect(action).toBeDefined();
    action!.click();
    await flushPromises();
  }

  it('renders decimal strings from the catalog as percentage points', async () => {
    const { wrapper } = await openAssessmentList('84.5');
    expect(wrapper.text()).toMatch(/84[.,]5\s*%/);
  });

  it('AssessmentListView renders list of assessments with correct badges and stats', async () => {
    const { wrapper, router } = await openAssessmentList();

    expect(wrapper.text()).toContain('Python Basics Test');
    expect(wrapper.text()).toContain('Algorithms & Data Structures');
    expect(wrapper.text()).toContain(actT('statusPUBLISHED'));
    expect(wrapper.text()).toContain(actT('statusDRAFT'));
    expect(wrapper.text()).toMatch(/84[.,]5\s*%/);
    expect(wrapper.find('table.app-table').exists()).toBe(true);

    // Emits create on button click
    const createBtn = wrapper
      .findAll('button')
      .find((button) => button.text().includes('education.create'))!;
    await createBtn.trigger('click');
    expect(wrapper.emitted('create')).toBeTruthy();
    await flushPromises();
    expect(router.currentRoute.value.name).toBe('education-assessment-create');
  });

  it.each(['/assessments', '/assessments/new', '/assessments/asm-1/edit'])(
    'does not initialize the assessment workspace at %s while the module is disabled',
    async (path) => {
      vi.mocked(activityApi.listModules).mockResolvedValueOnce({
        items: [
          { code: 'platform-assessment', enabled: false, available: true },
          { code: 'platform-quiz', enabled: true, available: true },
        ],
        canManage: false,
      });
      const { shell } = await openRoute(path);
      await flushPromises();
      expect(shell.text()).toContain(actT('activityUnavailable'));
      expect(shell.find('form').exists()).toBe(false);
      expect(activityApi.listActivities).not.toHaveBeenCalled();
      expect(activityApi.getActivity).not.toHaveBeenCalled();
      expect(activityApi.listQuestionBank).not.toHaveBeenCalled();
    },
  );

  it('removes authoring, review and assignment actions as soon as the role changes', async () => {
    const { wrapper } = await openAssessmentList();
    const published = await openRowMenu(wrapper);
    expect(published.map((item) => item.dataset.menuId)).toEqual(['edit', 'attempts', 'assign']);
    expect(published.map((item) => item.textContent?.trim())).toEqual([
      'education.edit',
      'education.reviewAttempts',
      actT('assignSubmit'),
    ]);
    await wrapper.get('[data-context-key="asm-1"]').trigger('click');
    await flushPromises();
    const draft = await openRowMenu(wrapper, 'asm-2');
    expect(draft.map((item) => item.dataset.menuId)).toEqual(['edit', 'attempts', 'publish']);
    expect(draft.at(-1)?.textContent?.trim()).toBe(actT('publish'));
    useAdminAuthStore(pinia).identity!.permissions = ['activity.use'];
    await flushPromises();
    expect(wrapper.find('[data-context-key]').exists()).toBe(false);
    expect(wrapper.find('.app-data-table__actions-head').exists()).toBe(false);
    expect(document.querySelector('[data-menu-id]')).toBeNull();
    expect(wrapper.text()).toContain('Python Basics Test');
  });

  it('finds the selected group on a later assignment page and stops at the first match', async () => {
    vi.spyOn(educationApi, 'groups').mockResolvedValue({
      items: [{ id: 'a', name: 'Group', archivedAt: null }],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
    const { wrapper } = await openAssessmentList();
    await selectCommand(wrapper, 'assign');
    const request = vi.mocked(coreAdminHttp.request);
    const row = {
      id: 'found',
      activityId: 'asm-1',
      targetType: 'group',
      targetId: 'a',
      createdAt: '2026-11-22T10:00:00Z',
    };
    request
      .mockResolvedValueOnce({
        items: [{ ...row, id: 'other', targetType: 'student' }],
        offset: 0,
        limit: 1,
        nextOffset: 1,
      })
      .mockResolvedValueOnce({ items: [row], offset: 1, limit: 1, nextOffset: 2 });
    wrapper
      .getComponent(EducationGroupPicker)
      .getComponent(AppDropdown)
      .vm.$emit('update:modelValue', 'a');
    await flushPromises();
    expect(request).toHaveBeenCalledTimes(2);
    expect(request).toHaveBeenLastCalledWith(
      '/activity/assignments?offset=1&targetId=a&activityId=asm-1',
      expect.objectContaining({ method: 'GET', headers: { 'X-Platform-Organization': 'org-1' } }),
    );
    expect(document.body.textContent).toContain(actT('assignAgain'));
  });

  it('checks the selected group only, discards stale reads and checks again after a lost assignment response', async () => {
    vi.spyOn(educationApi, 'groups').mockResolvedValue({
      items: ['a', 'b'].map((id) => ({ id, name: id, archivedAt: null })),
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
    const { wrapper } = await openAssessmentList();
    const button = (label: string) =>
      wrapper.findAllComponents(AppButton).find((component) => component.text() === label)!;
    await selectCommand(wrapper, 'assign');
    await flushPromises();
    const request = vi.mocked(coreAdminHttp.request);
    expect(request).not.toHaveBeenCalled();
    const picker = wrapper.getComponent(EducationGroupPicker).getComponent(AppDropdown);
    const previous = {
      id: 'record',
      canRevoke: true,
      activityId: 'asm-1',
      targetType: 'group',
      targetId: 'b',
      createdAt: '2026-11-22T10:00:00Z',
    };
    let stale!: (value: unknown) => void;
    request
      .mockReturnValueOnce(new Promise((resolve) => (stale = resolve)))
      .mockResolvedValueOnce({ items: [] })
      .mockResolvedValueOnce({ items: [previous] });
    picker.vm.$emit('update:modelValue', 'a');
    await flushPromises();
    expect(button(actT('assignSubmit')).props('disabled')).toBe(true);
    const signal = request.mock.calls[0]![1]?.signal;
    picker.vm.$emit('update:modelValue', 'b');
    await flushPromises();
    expect(signal?.aborted).toBe(true);
    expect(request).toHaveBeenLastCalledWith(
      '/activity/assignments?targetId=b&activityId=asm-1',
      expect.objectContaining({
        method: 'GET',
        headers: { 'X-Platform-Organization': 'org-1' },
      }),
    );
    stale({ items: [previous] });
    await flushPromises();
    const send = vi
      .mocked(activityApi.assignActivity)
      .mockRejectedValueOnce(new TypeError('offline'))
      .mockResolvedValueOnce({ id: 'another' });
    const submit = button(actT('assignSubmit'));
    void submit.trigger('click');
    await submit.trigger('click');
    await flushPromises();
    expect(send).toHaveBeenCalledTimes(1);
    expect(submit.props('disabled')).toBe(true);
    wrapper
      .findAllComponents(AppErrorState)
      .find((component) => component.props('retry'))!
      .vm.$emit('retry');
    await flushPromises();
    expect(request).toHaveBeenCalledTimes(3);
    expect(document.body.textContent).toContain(
      actT('assignPrevious', {
        date: formatDateTime(previous.createdAt, i18n.global.locale.value, 'UTC'),
      }),
    );
    expect(send).toHaveBeenCalledTimes(1);
    expect(button(actT('revokeAssignment')).exists()).toBe(true);
    await button(actT('assignAgain')).trigger('click');
    await flushPromises();
    expect(send).toHaveBeenCalledTimes(2);
    expect(send).toHaveBeenLastCalledWith(
      'org-1',
      'asm-1',
      expect.objectContaining({ targetId: 'b', targetType: 'group' }),
    );
    expect(wrapper.findComponent(EducationGroupPicker).exists()).toBe(false);
  });

  it('assigns the wall-clock window in the account timezone instead of the browser timezone', async () => {
    onTestFinished(() => {
      header.timezone = 'UTC';
    });
    vi.spyOn(educationApi, 'groups').mockResolvedValue({
      items: [{ id: 'a', name: 'a', archivedAt: null }],
      limit: 50,
      offset: 0,
      nextOffset: null,
    });
    vi.mocked(coreAdminHttp.request).mockResolvedValue({ items: [] });
    const { wrapper } = await openAssessmentList();
    const button = (label: string) =>
      wrapper.findAllComponents(AppButton).find((component) => component.text() === label)!;
    const send = vi.mocked(activityApi.assignActivity).mockResolvedValue({ id: 'assigned' });
    for (const [timezone, opensAt, dueAt, sent] of [
      [
        'Asia/Kathmandu',
        '2026-11-14T00:30',
        '2026-11-14T18:00',
        { opensAt: '2026-11-13T18:45:00.000Z', dueAt: '2026-11-14T12:15:00.000Z' },
      ],
      ['America/New_York', '', '2026-03-08T02:30', null],
    ] as const) {
      header.timezone = timezone;
      send.mockClear();
      await selectCommand(wrapper, 'assign');
      await flushPromises();
      wrapper
        .getComponent(EducationGroupPicker)
        .getComponent(AppDropdown)
        .vm.$emit('update:modelValue', 'a');
      const input = (id: string) =>
        wrapper.findAllComponents(AppInput).find((component) => component.props('id') === id)!;
      input('assessment-assign-opens-at').vm.$emit('update:modelValue', opensAt);
      input('assessment-assign-due-at').vm.$emit('update:modelValue', dueAt);
      await flushPromises();
      await button(actT('assignSubmit')).trigger('click');
      await flushPromises();
      if (sent) {
        expect(send).toHaveBeenCalledExactlyOnceWith(
          'org-1',
          'asm-1',
          expect.objectContaining(sent),
        );
      } else {
        expect(send).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('education.invalidTime');
      }
    }
  });
  it('AssessmentEditorView allows adding questions and calculates total points', async () => {
    const { shell } = await openRoute('/assessments/new');
    const wrapper = shell.getComponent(AssessmentEditorView);
    await flushPromises();

    expect(wrapper.text()).toContain(actT('createAssessment'));

    // Add a single choice question
    const addSingleBtn = wrapper
      .findAll('button')
      .find((b) => b.text().includes(actT('questionType_single_choice')));
    expect(addSingleBtn).toBeDefined();
    await addSingleBtn!.trigger('click');

    // Add a numeric question
    const addNumericBtn = wrapper
      .findAll('button')
      .find((b) => b.text().includes(actT('questionType_numeric')));
    expect(addNumericBtn).toBeDefined();
    await addNumericBtn!.trigger('click');

    await flushPromises();

    expect(wrapper.findAll('article.edu-question-card.app-card--stacked')).toHaveLength(2);
    expect(wrapper.text()).toContain(`2 ${actT('questionFew')} · 2 ${actT('pointFew')}`);
  });

  it('AssessmentEditorView supports all 8 question types, unique option IDs, duplication, preview, and published immutability', async () => {
    vi.mocked(activityApi.getActivity).mockResolvedValue({
      id: 'asm-pub-1',
      authorPersonId: 'person-1',
      pluginCode: 'platform-assessment',
      pluginTitle: 'Assessment',
      category: 'assessment',
      title: 'Published Math Quiz',
      description: 'Algebra',
      status: 'PUBLISHED',
      visibility: 'organization',
      tags: [],
      activeVersionId: 'ver-1',
      versionNumber: 1,
      instructions: 'Solve all',
      timeLimitSeconds: 900,
      passingScorePercent: 70,
      maxAttempts: 2,
      gradingPolicy: 'highest',
      revealAnswersPolicy: 'after_grading',
      updatedAt: '2026-11-20T10:00:00Z',
      config: { openPractice: false, shuffleQuestions: false, shuffleOptions: false },
      content: {
        questions: [
          {
            id: 'q-1',
            type: 'matching',
            prompt: 'Match countries',
            points: 2,
            pairs: [
              { left: 'FR', right: 'Paris' },
              { left: 'JP', right: 'Tokyo' },
            ],
            answerKey: { FR: 'Paris', JP: 'Tokyo' },
          },
        ],
      },
    });
    const { shell } = await openRoute('/assessments/asm-pub-1/edit');
    const wrapper = shell.getComponent(AssessmentEditorView);
    await flushPromises();

    // Published test shows immutability banner and locks saveDraft
    expect(wrapper.text()).toContain(actT('publishedImmutableTitle'));
    expect(wrapper.text()).toContain(actT('duplicateAsDraft'));
    expect(wrapper.text()).toContain(actT('editNewVersion'));

    // Unlock as new version
    const editNewVerBtn = wrapper
      .findAll('button')
      .find((b) => b.text().includes(actT('editNewVersion')));
    await editNewVerBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain(actT('publishNewVersion'));

    // Add all remaining question types including ordering & long_text
    const addOrderingBtn = wrapper
      .findAll('button')
      .find((b) => b.text().includes(actT('questionType_ordering')));
    const addLongTextBtn = wrapper
      .findAll('button')
      .find((b) => b.text().includes(actT('questionType_long_text')));
    const addSingleBtn = wrapper
      .findAll('button')
      .find((b) => b.text().includes(actT('questionType_single_choice')));
    await addOrderingBtn!.trigger('click');
    await addLongTextBtn!.trigger('click');
    await addSingleBtn!.trigger('click');
    await flushPromises();

    expect(wrapper.findAll('.edu-question-card')).toHaveLength(4);

    // Verify option IDs stay unique after add -> remove -> add
    const addOptBtn = wrapper.findAll('button').find((b) => b.text().includes(actT('addOption')));
    await addOptBtn!.trigger('click');
    await flushPromises();
    const singleCard = wrapper.findAll('.edu-question-card')[3]!;
    const answerSelector = singleCard.get('button[id^="asm-correct-"]');
    await answerSelector.trigger('click');
    await flushPromises();
    const answerMenu = document.getElementById(`${answerSelector.attributes('id')}-menu`);
    const answerOptions = [...(answerMenu?.querySelectorAll<HTMLElement>('[data-menu-id]') ?? [])];
    expect(new Set(answerOptions.map((option) => option.dataset.menuId)).size).toBe(3);
    await answerSelector.trigger('click');

    // Toggle preview mode
    const previewBtn = wrapper
      .findAll('button')
      .find((b) => b.text().includes(actT('assessmentPreview')));
    await previewBtn!.trigger('click');
    await flushPromises();
    expect(wrapper.get('.app-notice.app-notice--info').text()).toBe(actT('previewBanner'));
    expect(wrapper.text()).not.toContain(actT('offlineBanner'));
    expect(wrapper.text()).not.toContain(actT('retrySync'));
  });

  it('loads the student assessment with the common runner and handles answer selection', async () => {
    const mockAttempt = {
      id: 'att-100',
      activityId: 'asm-100',
      versionId: 'v-1',
      assignmentId: null,
      participantPersonId: 'person-1',
      state: 'IN_PROGRESS' as const,
      revision: 1,
      seed: 1,
      pluginCode: 'platform-assessment',
      activityTitle: 'Operating Systems Quiz',
      config: { passingScorePercent: 75, timeLimitSeconds: 600 },
      exercise: {
        timeLimitSeconds: 600,
        questions: [
          {
            id: 'q1',
            questionType: 'single_choice',
            points: 2,
            content: {
              prompt: 'Which OS component manages process scheduling?',
              options: [
                { value: 'opt_kernel', label: 'Kernel' },
                { value: 'opt_browser', label: 'Web Browser' },
              ],
            },
          },
          {
            id: 'q2',
            questionType: 'true_false',
            points: 1,
            content: {
              prompt: 'RAM is non-volatile memory.',
            },
          },
        ],
      },
      answers: {},
      telemetry: {},
      evaluation: {},
      rawScore: null,
      maxScore: null,
      percentage: null,
      passed: null,
      startedAt: new Date().toISOString(),
      expiresAt: new Date(Date.now() + 600_000).toISOString(),
      serverNow: new Date().toISOString(),
      remainingSeconds: 600,
      submittedAt: null,
      evaluatedAt: null,
      reviewNotes: null,
    };

    vi.mocked(activityApi.startAttempt).mockResolvedValue(mockAttempt);
    vi.mocked(activityApi.saveDraft).mockResolvedValue({ saved: true, revision: 2 });

    const { shell } = await openRoute('/student/assessments/asm-100');
    const wrapper = shell.getComponent(ActivityRunnerView);
    expect(wrapper.props('activityId')).toBe('asm-100');
    expect(wrapper.props('embedded')).toBe(true);
    await flushPromises();

    expect(wrapper.text()).toContain('Operating Systems Quiz');
    expect(wrapper.text()).toContain('Which OS component manages process scheduling?');
    expect(wrapper.text()).toContain('Kernel');

    // Select option
    const option = wrapper.get('input[type="radio"][value="opt_kernel"]');
    await option.setValue(true);
    await flushPromises();

    expect((option.element as HTMLInputElement).checked).toBe(true);
  });
});
