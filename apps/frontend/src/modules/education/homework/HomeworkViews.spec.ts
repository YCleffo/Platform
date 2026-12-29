import { createActivityWorkspacePinia } from '@/test/activityWorkspace';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, reactive, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { activityApi, type ActivityItem } from '@/modules/activity/activityApi';
import { actT } from '@/modules/activity/activityI18n';
import ActivityRunnerView from '@/modules/activity/ActivityRunnerView.vue';
import { i18n } from '@/shared/i18n';
import type { Group, Page } from '../educationTypes';
import { educationApi } from '../api';
import { studentSession } from '../student/session';
import { studentPortalApi } from '../student/api';
import { homeworkApi, type HomeworkAnswer, type SubmissionState } from './api';
import StudentHomeworkView from './StudentHomeworkView.vue';
import HomeworkReviewView from './HomeworkReviewView.vue';
import HomeworkForm from './HomeworkForm.vue';

const state = vi.hoisted(() => ({ route: undefined as unknown, workspace: undefined as unknown }));
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => state.route,
}));
vi.mock('../workspace', () => ({ useEducationWorkspace: () => state.workspace }));
vi.mock('../i18n', () => ({
  useEducationI18n: () => ({ t: (key: string) => key, locale: ref('en'), students: String }),
}));
vi.mock('./api', () => ({
  homeworkApi: {
    studentDetail: vi.fn(),
    draft: vi.fn(),
    submit: vi.fn(),
    answer: vi.fn(),
    review: vi.fn(),
    create: vi.fn(),
    update: vi.fn(),
    attachActivity: vi.fn(),
  },
}));
const id = '01900000-0000-7000-8000-000000000001',
  org = '01900000-0000-7000-8000-000000000002';
const now = '2026-11-13T12:00:00Z';
const button = defineComponent({
  props: ['disabled', 'loading', 'type'],
  emits: ['click'],
  template:
    '<button :type="type ?? \'button\'" :disabled="disabled || loading" @click="$emit(\'click\')"><slot /></button>',
});
const confirm = defineComponent({
  name: 'AppConfirmDialog',
  props: ['modelValue', 'busy'],
  emits: ['confirm', 'update:modelValue'],
  template:
    '<button v-if="modelValue" data-confirm :disabled="busy" @click="$emit(\'confirm\')">Confirm</button>',
});
const dropdown = defineComponent({
  props: ['modelValue', 'disabled', 'options'],
  emits: ['update:modelValue'],
  template:
    '<select :value="modelValue" :disabled="disabled" @change="$emit(\'update:modelValue\', $event.target.value)"><option value=""></option><option v-for="option in options" :key="option.value" :value="option.value">{{ option.label }}</option></select>',
});
const stubs = {
  AppButton: button,
  AppConfirmDialog: confirm,
  AppDropdown: dropdown,
  HomeworkFiles: true,
  HomeworkAnswerHistory: true,
  RouterLink: { template: '<a><slot /></a>' },
};
const wrappers: VueWrapper[] = [];
function open(
  component: typeof StudentHomeworkView | typeof HomeworkReviewView | typeof HomeworkForm,
) {
  const wrapper = mount(component, { global: { plugins: [i18n], stubs } });
  wrappers.push(wrapper);
  return wrapper;
}
function findButton(wrapper: VueWrapper, label: string) {
  const result = wrapper.findAll('button').find((item) => item.text() === label);
  expect(result).toBeDefined();
  return result!;
}
function answer(status: SubmissionState = 'IN_PROGRESS'): HomeworkAnswer {
  return {
    now,
    assignment: {
      id,
      organizationId: org,
      title: 'Explain loops',
      description: 'Private learner assignment',
      instructions: 'Show an example.',
      type: 'text',
      groupId: id,
      studentIds: [],
      lessonId: null,
      dueAt: '2099-11-14T12:00:00Z',
      allowLate: false,
      activityCode: null,
      activityConfig: { timeLimitSeconds: 30, language: 'en' },
      maxAttempts: 3,
      attemptPolicy: 'latest',
      status: 'PUBLISHED',
      version: 2,
      createdAt: now,
      files: [],
    },
    recipient: { studentId: id, name: 'Private learner' },
    submission: {
      id,
      recipientId: id,
      studentId: id,
      personId: id,
      state: status,
      version: 3,
      text: 'Saved answer',
      currentVersion: {
        id,
        sequence: 1,
        assignmentVersion: 2,
        text: 'Submitted answer',
        submittedAt: now,
        late: false,
        activityAttemptId: null,
        files: [],
      },
      versions: [],
      reviews: [],
      files: [],
      selectedActivityAttemptId: null,
      activityResult: null,
    },
  };
}
beforeEach(() => {
  vi.clearAllMocks();
  vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(() => {});
  const codes = [
    'platform-typing',
    'platform-logic',
    'platform-assessment',
    'platform-math-sprint',
  ];
  vi.spyOn(activityApi, 'listModules').mockResolvedValue({
    items: codes.map((code) => ({ code, enabled: true, available: true })),
    canManage: false,
  });
  vi.spyOn(studentPortalApi, 'activities').mockResolvedValue({
    items: codes.map((code, index) => ({
      id: id.slice(0, -1) + (index + 1),
      code,
      enabled: true,
      name: code,
      kind:
        code === 'platform-typing'
          ? 'typing'
          : code === 'platform-assessment'
            ? 'test'
            : 'web-game',
      contractVersion: 1,
      config: {},
      metrics: [],
      requiredPermission: 'education.activities.use',
    })),
  });
  state.route = reactive({ params: { id }, query: {} });
  state.workspace = reactive({
    organizationId: org,
    header: { timezone: 'UTC' },
    refreshHeader: vi.fn().mockResolvedValue(undefined),
  });
  coreAdminSession.set({
    accessToken: 'qa',
    refreshToken: 'qa',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'qa',
  });
  createActivityWorkspacePinia();
  studentSession.organizationId = org;
  vi.mocked(homeworkApi.studentDetail).mockResolvedValue(answer());
  vi.mocked(homeworkApi.answer).mockResolvedValue(answer('SUBMITTED'));
});
afterEach(() => {
  wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
  coreAdminSession.clear();
  studentSession.organizationId = '';
  studentSession.timezone = 'UTC';
});

describe('Homework activity evidence', () => {
  it.each([
    ['unmeasured typing', { wpm: 2375, speedMeasured: false }, 'typingSpeedUnconfirmed'],
    ['measured typing', { wpm: 61.5, speedMeasured: true }, 'typingWpm'],
    ['a scored exercise', { score: 18 }, 'score'],
  ] as const)('presents %s consistently to learners and reviewers', async (_, metrics, label) => {
    const result = answer();
    result.assignment.type = 'wpm' in metrics ? 'typing' : 'activity';
    result.assignment.activityCode = 'wpm' in metrics ? 'platform-typing' : 'platform-math-sprint';
    result.recipient.activityId = 'assigned-material';
    result.recipient.activityAssignmentId = 'task';
    const evidence = { attemptId: id, accuracy: 98, errors: 2, passed: true, ...metrics };
    result.submission.activityResult = evidence;
    result.submission.selectedActivityAttemptId = id;
    const version = {
      ...result.submission.currentVersion!,
      activityAttemptId: id,
      activityResult: evidence,
    };
    const submission = {
      ...result.submission,
      state: 'SUBMITTED' as const,
      currentVersion: version,
      versions: [version],
    };
    vi.mocked(homeworkApi.studentDetail).mockResolvedValue(result);
    vi.mocked(homeworkApi.answer).mockResolvedValue({ ...result, submission });
    const learner = open(StudentHomeworkView);
    const teacher = mount(HomeworkReviewView, {
      global: { plugins: [i18n], stubs: { ...stubs, HomeworkAnswerHistory: false } },
    });
    wrappers.push(teacher);
    await flushPromises();

    expect(findButton(learner, 'education.homeworkSubmit').attributes('disabled')).toBeUndefined();
    const expected =
      label === 'typingSpeedUnconfirmed'
        ? actT(label)
        : (label === 'score' ? '18 ' : '61.5 ') + actT(label);
    for (const text of [
      learner.text(),
      teacher
        .findAll('p')
        .find((p) => p.text().includes('education.homeworkActivityResult'))
        ?.text() ?? '',
      teacher.get('.edu-homework-version').text(),
    ]) {
      expect(text).toContain(expected);
      expect(text).toContain('98%');
      expect(text).toContain('2 education.errors');
      expect(text).not.toContain('2375');
      if (label !== 'typingWpm') expect(text).not.toContain(actT('typingWpm'));
    }
  });
});

describe('Homework learner view', () => {
  it('preserves a disabled trainer assignment without offering a runner or a submission', async () => {
    const result = answer();
    result.assignment.type = 'typing';
    result.assignment.activityCode = 'platform-typing';
    result.recipient.activityId = 'assigned-material';
    result.recipient.activityAssignmentId = 'task';
    result.submission.activityResult = {
      attemptId: 'old-attempt',
      wpm: 56,
      accuracy: 98,
      errors: 2,
      passed: true,
    };
    vi.mocked(homeworkApi.studentDetail).mockResolvedValue(result);
    vi.mocked(studentPortalApi.activities).mockResolvedValueOnce({ items: [] });
    const wrapper = open(StudentHomeworkView);
    await flushPromises();
    expect(wrapper.text()).toContain(result.assignment.title);
    expect(wrapper.text()).toContain('education.platformTyping');
    expect(wrapper.text()).toContain(actT('activityUnavailable'));
    expect(wrapper.text()).not.toContain('education.homeworkRunActivity');
    expect(wrapper.text()).not.toContain('education.homeworkSubmit');
    expect(wrapper.findComponent(ActivityRunnerView).exists()).toBe(false);
    expect(homeworkApi.attachActivity).not.toHaveBeenCalled();
  });

  it('uses the entity page and shared assignment information for the learner', async () => {
    const wrapper = open(StudentHomeworkView);
    await flushPromises();
    expect(wrapper.classes()).toContain('app-entity-page');
    expect(wrapper.findAll('h1')).toHaveLength(1);
    expect(wrapper.get('.app-page-header__status').text()).toContain(
      'education.homeworkIN_PROGRESS',
    );
    expect(wrapper.get('.app-metadata-list').text()).toContain('education.homeworkDue');
    expect(wrapper.text()).toContain('Show an example.');
  });
  it.each([
    ['platform-math-sprint', 'education.platformMathSprint', 'education.homeworkRunActivity'],
    ['platform-assessment', 'education.platformAssessment', 'education.takeAssessment'],
  ] as const)(
    'runs the assigned %s instead of redirecting to typing',
    async (code, title, start) => {
      const result = answer();
      result.assignment.type = 'activity';
      result.assignment.activityCode = code;
      result.recipient.activityId = 'assigned-material';
      result.recipient.activityAssignmentId = 'task';
      vi.mocked(homeworkApi.studentDetail).mockResolvedValue(result);
      vi.mocked(homeworkApi.attachActivity).mockResolvedValue(result);
      const wrapper = mount(StudentHomeworkView, {
        global: { plugins: [i18n], stubs: { ...stubs, ActivityRunnerView: true } },
      });
      wrappers.push(wrapper);
      await flushPromises();
      expect(wrapper.text()).toContain(title);
      await findButton(wrapper, start).trigger('click');
      const runner = wrapper.getComponent(ActivityRunnerView);
      expect(runner.props()).toMatchObject({
        organizationId: org,
        activityId: 'assigned-material',
        assignmentId: 'task',
        embedded: true,
      });
      runner.vm.$emit('finished', { attemptId: 'completed', state: 'GRADED' });
      await flushPromises();
      expect(homeworkApi.attachActivity).toHaveBeenCalledWith(org, id, 'completed');
      expect(wrapper.findComponent(ActivityRunnerView).exists()).toBe(false);
    },
  );

  it('shows submitted answers in the learner time zone', async () => {
    const result = answer();
    result.submission.versions = [result.submission.currentVersion!];
    vi.mocked(homeworkApi.studentDetail).mockResolvedValue(result);
    studentSession.timezone = 'Asia/Yekaterinburg';
    const wrapper = mount(StudentHomeworkView, {
      global: { plugins: [i18n], stubs: { ...stubs, HomeworkAnswerHistory: false } },
    });
    wrappers.push(wrapper);
    await flushPromises();

    const disclosure = wrapper.get('.edu-homework-version button[aria-expanded]');
    expect(disclosure.text()).toMatch(/5:00\sPM/);
    expect(disclosure.text()).toContain(String(result.submission.versions[0]!.sequence));
    expect(disclosure.attributes('aria-expanded')).toBe('false');
    await disclosure.trigger('click');
    expect(disclosure.attributes('aria-expanded')).toBe('true');
    expect(wrapper.get('.edu-homework-version [role="region"]').attributes('aria-hidden')).toBe(
      'false',
    );
  });

  it('requires confirmation and sends a single submit while the response is pending', async () => {
    let resolve!: (value: HomeworkAnswer) => void;
    vi.mocked(homeworkApi.submit).mockImplementation(
      () =>
        new Promise((accept) => {
          resolve = accept;
        }),
    );
    const wrapper = open(StudentHomeworkView);
    await flushPromises();
    await findButton(wrapper, 'education.homeworkSubmit').trigger('click');
    expect(homeworkApi.submit).not.toHaveBeenCalled();
    const dialog = wrapper.findComponent({ name: 'AppConfirmDialog' });
    dialog.vm.$emit('confirm');
    dialog.vm.$emit('confirm');
    await flushPromises();
    expect(homeworkApi.submit).toHaveBeenCalledTimes(1);
    expect(homeworkApi.submit).toHaveBeenCalledWith(
      org,
      id,
      3,
      expect.stringMatching(/^[0-9a-f-]{36}$/),
    );
    resolve(answer('SUBMITTED'));
    await flushPromises();
    const submittedText = wrapper.get<HTMLTextAreaElement>('#student-homework-text').element;
    expect(submittedText.readOnly).toBe(true);
    expect(submittedText.disabled).toBe(false);
    expect(wrapper.text()).toContain('education.homeworkSUBMITTED');
  });

  it('allows editing a returned answer, saves it, then enables resubmission', async () => {
    vi.mocked(homeworkApi.studentDetail).mockResolvedValue(answer('RETURNED'));
    const saved = answer('RETURNED');
    saved.submission.text = 'Improved explanation';
    saved.submission.version = 4;
    vi.mocked(homeworkApi.draft).mockResolvedValue(saved);
    const wrapper = open(StudentHomeworkView);
    await flushPromises();
    await wrapper.find('textarea').setValue('Improved explanation');
    expect(findButton(wrapper, 'education.homeworkSubmit').attributes('disabled')).toBeDefined();
    await findButton(wrapper, 'education.homeworkSaveDraft').trigger('click');
    await flushPromises();
    expect(homeworkApi.draft).toHaveBeenCalledWith(org, id, 3, 'Improved explanation');
    expect(findButton(wrapper, 'education.homeworkSubmit').attributes('disabled')).toBeUndefined();
  });

  it.each([false, true])(
    'reconciles an interrupted draft without losing the text, committed=%s',
    async (committed) => {
      const current = answer();
      const next = answer();
      if (committed) {
        next.submission.text = 'New work';
        next.submission.version++;
      }
      vi.mocked(homeworkApi.studentDetail).mockResolvedValueOnce(current).mockResolvedValue(next);
      vi.mocked(homeworkApi.draft).mockRejectedValueOnce(new NetworkError());
      const wrapper = open(StudentHomeworkView);
      await flushPromises();
      const draft = wrapper.get('textarea');
      await draft.setValue('New work');
      const before = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(before);
      expect(before.defaultPrevented).toBe(true);
      await findButton(wrapper, 'education.homeworkSaveDraft').trigger('click');
      await flushPromises();
      expect(wrapper.text()).toContain('education.homeworkUncertain');
      window.dispatchEvent(new Event('online'));
      await flushPromises();
      expect(wrapper.get('textarea').element).toBe(draft.element);
      expect((draft.element as HTMLTextAreaElement).value).toBe('New work');
      expect(wrapper.text()).not.toContain('education.homeworkUncertain');
      expect(wrapper.text().includes('education.homeworkSaved')).toBe(committed);
      expect(
        findButton(wrapper, 'education.homeworkSubmit').attributes('disabled') !== undefined,
      ).toBe(!committed);
      expect(homeworkApi.draft).toHaveBeenCalledTimes(1);
      const after = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(after);
      expect(after.defaultPrevented).toBe(!committed);
    },
  );

  it('requires an explicit choice after a competing save and clears edits on account changes', async () => {
    const other = answer();
    other.submission.text = 'Remote draft';
    other.submission.version++;
    vi.mocked(homeworkApi.studentDetail).mockResolvedValueOnce(answer()).mockResolvedValue(other);
    const wrapper = open(StudentHomeworkView);
    await flushPromises();
    await wrapper.get('textarea').setValue('My draft');
    window.dispatchEvent(new Event('focus'));
    await flushPromises();
    expect(wrapper.text()).toContain('Remote draft');
    expect(wrapper.text()).toContain('education.homeworkConflict');
    const save = findButton(wrapper, 'education.homeworkSaveDraft');
    expect(save.attributes('disabled')).toBeDefined();
    await findButton(wrapper, 'education.homeworkKeepMine').trigger('click');
    expect(save.attributes('disabled')).toBeUndefined();
    expect(wrapper.get('textarea').element.value).toBe('My draft');
    studentSession.personId = 'different-person';
    await flushPromises();
    expect(wrapper.get('textarea').element.value).toBe('Remote draft');
    expect(wrapper.text()).not.toContain('education.homeworkUnsaved');
    studentSession.personId = '';
  });

  it('displays API errors without discarding the unsent answer', async () => {
    vi.mocked(homeworkApi.draft).mockRejectedValue(
      new ApiError(422, 'education.invalid_input', 'Invalid answer'),
    );
    const wrapper = open(StudentHomeworkView);
    await flushPromises();
    await wrapper.find('textarea').setValue('Keep my unsent work');
    await findButton(wrapper, 'education.homeworkSaveDraft').trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('education.invalid');
    expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe(
      'Keep my unsent work',
    );
  });

  it('removes the previous learner answer immediately on logout', async () => {
    const wrapper = open(StudentHomeworkView);
    await flushPromises();
    expect(wrapper.text()).toContain('Private learner assignment');
    coreAdminSession.clear();
    await flushPromises();
    expect(wrapper.text()).not.toContain('Private learner assignment');
    expect(wrapper.find('textarea').exists()).toBe(false);
  });
});

describe('Homework teacher form', () => {
  it('keeps the original assessment selection in a saved draft when that module is disabled', async () => {
    const assignment = answer().assignment;
    assignment.status = 'DRAFT';
    assignment.type = 'activity';
    assignment.activityCode = 'platform-assessment';
    assignment.activityConfig = { assessmentId: 'existing-test', timeLimitSeconds: 1200 };
    const original = structuredClone(assignment);
    const page = { items: [], limit: 50, offset: 0, nextOffset: null };
    vi.spyOn(educationApi, 'groups').mockResolvedValue({
      ...page,
      items: [{ id, name: 'Group', archivedAt: null }],
    });
    vi.spyOn(educationApi, 'groupStudents').mockResolvedValue(page);
    vi.spyOn(educationApi, 'schedule').mockImplementation(async (_, from, to) => ({
      from,
      to,
      timezone: 'UTC',
      lessons: [],
      events: [],
    }));
    vi.mocked(activityApi.listModules).mockResolvedValueOnce({
      items: [
        { code: 'platform-assessment', enabled: false, available: true },
        { code: 'platform-logic', enabled: true, available: true },
      ],
      canManage: false,
    });
    const list = vi.spyOn(activityApi, 'listActivities');
    const wrapper = mount(HomeworkForm, {
      props: { assignment },
      global: { plugins: [i18n], stubs },
    });
    wrappers.push(wrapper);
    await flushPromises();
    expect(
      wrapper.get<HTMLSelectElement>('select:has(option[value="platform-assessment"])').element
        .value,
    ).toBe('platform-assessment');
    expect(wrapper.find('option[value="platform-typing"]').exists()).toBe(false);
    expect(wrapper.text()).toContain(actT('activityUnavailable'));
    await wrapper.get('form').trigger('submit');
    expect(list).not.toHaveBeenCalled();
    expect(homeworkApi.update).not.toHaveBeenCalled();
    expect(assignment).toEqual(original);
  });

  it('drops individual recipients from the prior roster when switching to a group', async () => {
    const previousStudent = '01900000-0000-7000-8000-000000000003';
    (state.route as { query: object }).query = { studentId: previousStudent };
    const page = { limit: 50, offset: 0, nextOffset: null };
    const groups = vi.spyOn(educationApi, 'groups').mockResolvedValue({
      ...page,
      items: [{ id, name: 'New group', archivedAt: null }],
    });
    const students = vi.spyOn(educationApi, 'students').mockResolvedValue({
      ...page,
      items: [{ id: previousStudent, personId: 'person', name: 'Old recipient' }],
    });
    const roster = vi
      .spyOn(educationApi, 'groupStudents')
      .mockResolvedValue({ ...page, items: [] });
    const schedule = vi.spyOn(educationApi, 'schedule').mockImplementation(async (_, from, to) => ({
      from,
      to,
      timezone: 'UTC',
      lessons: [],
      events: [],
    }));
    try {
      vi.mocked(homeworkApi.create).mockResolvedValue(answer());
      const wrapper = open(HomeworkForm);
      await flushPromises();
      expect(wrapper.text()).toContain('Old recipient');
      await wrapper.get('#education-homework-group').setValue(id);
      await flushPromises();
      expect(roster).toHaveBeenCalledExactlyOnceWith(org, id, 0, expect.any(AbortSignal), '');
      expect(wrapper.text()).not.toContain('Old recipient');
      await wrapper.get('#homework-title').setValue('Practice');
      await wrapper.get('#homework-instructions').setValue('Show the solution');
      await wrapper.get('form').trigger('submit');
      expect(homeworkApi.create).toHaveBeenCalledExactlyOnceWith(
        org,
        expect.objectContaining({ groupId: id, studentIds: [] }),
      );
    } finally {
      groups.mockRestore();
      students.mockRestore();
      roster.mockRestore();
      schedule.mockRestore();
    }
  });

  it('shows only the relevant fields and selects a published assessment for homework', async () => {
    (state.route as { query: object }).query = { studentId: id };
    vi.mocked(homeworkApi.create).mockResolvedValue(answer());
    const list = vi.spyOn(activityApi, 'listActivities').mockResolvedValue({
      items: [
        {
          id: 'material',
          title: 'Quiz',
          status: 'PUBLISHED',
          pluginCode: 'platform-assessment',
          questionsCount: 2,
        } as ActivityItem,
      ],
      nextOffset: null,
      offset: 0,
      limit: 25,
    });
    const page = { items: [], limit: 50, offset: 0, nextOffset: null };
    const groups = vi.spyOn(educationApi, 'groups').mockResolvedValue(page);
    const students = vi.spyOn(educationApi, 'students').mockResolvedValue(page);
    const schedule = vi.spyOn(educationApi, 'schedule').mockImplementation(async (_, from, to) => ({
      from,
      to,
      timezone: 'UTC',
      lessons: [],
      events: [],
    }));
    try {
      const wrapper = open(HomeworkForm);
      await flushPromises();
      await wrapper.get('select:has(option[value="activity"])').setValue('activity');
      await wrapper.get('select:has(option[value="platform-typing"])').setValue('platform-typing');
      const modes = wrapper.get('#activity-config-typing-mode');
      expect(modes.get('option[value="numbers"]').text()).toBe(actT('typingNumbersAndPunctuation'));
      expect(modes.get('option[value="python"]').text()).toBe(actT('typingPython'));
      await wrapper
        .get('select:has(option[value="platform-typing"])')
        .setValue('platform-math-sprint');
      expect(wrapper.find('#activity-config-typing-mode').exists()).toBe(false);
      expect(wrapper.find('#activity-config-min-accuracy').exists()).toBe(false);
      expect(wrapper.find('option[value="platform-quiz"]').exists()).toBe(false);
      await wrapper
        .get('select:has(option[value="platform-typing"])')
        .setValue('platform-assessment');
      await flushPromises();
      expect(list).toHaveBeenCalledWith(
        org,
        expect.objectContaining({
          pluginCode: 'platform-assessment',
          status: 'PUBLISHED',
        }),
        expect.any(AbortSignal),
      );
      expect(wrapper.get<HTMLSelectElement>('#activity-config-assessment').element.value).toBe(
        'material',
      );
      expect(wrapper.find('#activity-config-attempts').exists()).toBe(false);
      expect(wrapper.find('#homework-attempts').exists()).toBe(true);
      await wrapper.get('#homework-title').setValue('Quiz');
      await wrapper.get('#homework-instructions').setValue('Answer both questions');
      await wrapper.get('form').trigger('submit');
      await flushPromises();
      const sent = vi.mocked(homeworkApi.create).mock.calls[0]?.[1];
      expect(sent?.activityCode).toBe('platform-assessment');
      expect(sent?.activityConfig).toMatchObject({ assessmentId: 'material', maxAttempts: 3 });
      expect(sent?.activityConfig).not.toHaveProperty('language');
      expect(sent?.activityConfig).not.toHaveProperty('gradingPolicy');
    } finally {
      students.mockRestore();
      schedule.mockRestore();
      groups.mockRestore();
      list.mockRestore();
    }
  });

  describe('lesson links', () => {
    const lessonId = '01900000-0000-7000-8000-000000000003';
    const other = '01900000-0000-7000-8000-000000000004';
    const timezone = 'Asia/Yekaterinburg';
    const lesson = {
      id: lessonId,
      groupId: id,
      groupName: 'First group',
      title: 'Linked class',
      startsAt: '2026-03-08T22:30:00Z',
      endsAt: '2026-03-08T23:10:00Z',
      location: 'Room',
      status: 'scheduled' as const,
      studentCount: 3,
    };
    beforeEach(() => {
      (state.route as { query: object }).query = { lessonId, groupId: id };
      (state.workspace as { header: { timezone: string } }).header.timezone = timezone;
      const page = { items: [], limit: 50, offset: 0, nextOffset: null };
      const items = [
        { id, name: 'First group', archivedAt: null },
        { id: other, name: 'Second group', archivedAt: null },
      ];
      vi.spyOn(educationApi, 'groups').mockImplementation(async (_, __, ___, filters) => ({
        ...page,
        items: items.filter((group) => !filters?.id || filters.id === group.id),
      }));
      vi.spyOn(educationApi, 'groupStudents').mockResolvedValue(page);
      vi.spyOn(educationApi, 'students').mockResolvedValue(page);
      vi.spyOn(educationApi, 'schedule').mockImplementation(async (_, from, to) => ({
        from,
        to,
        timezone,
        lessons: [],
        events: [],
      }));
      vi.mocked(homeworkApi.create).mockResolvedValue(answer());
    });
    afterEach(() => vi.restoreAllMocks());
    async function draft() {
      const wrapper = open(HomeworkForm);
      await flushPromises();
      await wrapper.get('#homework-title').setValue('My draft');
      await wrapper.get('#homework-instructions').setValue('Show the solution');
      return wrapper;
    }
    function delayLesson() {
      let resolve!: (data: typeof lesson) => void;
      vi.spyOn(educationApi, 'lesson').mockImplementationOnce(
        () =>
          new Promise((done) => {
            resolve = done;
          }),
      );
      return async () => {
        resolve(lesson);
        await flushPromises();
      };
    }

    it('verifies the lesson before saving and selects its week in organization time without overwriting edits', async () => {
      const finish = delayLesson();
      const wrapper = await draft();
      expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
      expect(educationApi.schedule).not.toHaveBeenCalled();
      await finish();
      expect(educationApi.schedule).toHaveBeenCalledExactlyOnceWith(
        org,
        '2026-03-09',
        '2026-03-15',
        expect.any(AbortSignal),
      );
      expect(wrapper.get<HTMLInputElement>('#homework-lesson-date').element.value).toBe(
        '03/09/2026',
      );
      expect(wrapper.get<HTMLSelectElement>('#homework-lesson').element.value).toBe(lessonId);
      await wrapper.get('form').trigger('submit');
      expect(homeworkApi.create).toHaveBeenCalledExactlyOnceWith(
        org,
        expect.objectContaining({ title: 'My draft', groupId: id, lessonId }),
      );
    });

    it('ignores a late reply when the teacher switches groups', async () => {
      const finish = delayLesson();
      const wrapper = await draft();
      const signal = vi.mocked(educationApi.lesson).mock.lastCall?.[2];
      await wrapper.get('#education-homework-group').setValue(other);
      expect(signal?.aborted).toBe(true);
      await finish();
      await wrapper.get('form').trigger('submit');
      expect(homeworkApi.create).toHaveBeenCalledExactlyOnceWith(
        org,
        expect.objectContaining({ title: 'My draft', groupId: other, lessonId: null }),
      );
    });

    it('exposes an error with a working retry and keeps the draft', async () => {
      const read = vi
        .spyOn(educationApi, 'lesson')
        .mockRejectedValueOnce(new NetworkError())
        .mockResolvedValueOnce(lesson);
      const wrapper = await draft();
      expect(wrapper.text()).toContain('education.homeworkUnlinkLesson');
      expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
      const failure = wrapper
        .findAllComponents({ name: 'AppContentState' })
        .find((state) => state.props('retry') && state.props('error'));
      expect(failure?.text()).toBeTruthy();
      await failure!.get('button').trigger('click');
      await flushPromises();
      expect(read).toHaveBeenCalledTimes(2);
      expect(wrapper.text()).not.toContain('education.homeworkUnlinkLesson');
      await wrapper.get('form').trigger('submit');
      expect(homeworkApi.create).toHaveBeenCalledExactlyOnceWith(
        org,
        expect.objectContaining({ title: 'My draft', groupId: id, lessonId }),
      );
    });

    it('never sends a conflicting group and lets the teacher remove just the invalid link', async () => {
      vi.spyOn(educationApi, 'lesson').mockResolvedValue({ ...lesson, groupId: other });
      const wrapper = await draft();
      expect(wrapper.text()).toContain('education.homeworkWrongLessonGroup');
      await wrapper.get('form').trigger('submit');
      expect(homeworkApi.create).not.toHaveBeenCalled();
      await findButton(wrapper, 'education.homeworkUnlinkLesson').trigger('click');
      await flushPromises();
      await wrapper.get('form').trigger('submit');
      expect(homeworkApi.create).toHaveBeenCalledExactlyOnceWith(
        org,
        expect.objectContaining({ title: 'My draft', groupId: id, lessonId: null }),
      );
    });
  });

  it('keeps the draft and enables save once a deep-linked group has been verified', async () => {
    (state.route as { query: object }).query = { groupId: id };
    const page = { items: [], limit: 50, offset: 0, nextOffset: null };
    let resolveGroup!: (value: Page<Group>) => void;
    const groups = vi
      .spyOn(educationApi, 'groups')
      .mockImplementation(async (_, __, ___, filters) =>
        filters?.id
          ? new Promise((resolve) => {
              resolveGroup = resolve;
            })
          : page,
      );
    const roster = vi.spyOn(educationApi, 'groupStudents').mockResolvedValue(page);
    const schedule = vi.spyOn(educationApi, 'schedule').mockImplementation(async (_, from, to) => ({
      from,
      to,
      timezone: 'UTC',
      lessons: [],
      events: [],
    }));
    try {
      vi.mocked(homeworkApi.create).mockResolvedValue(answer());
      const wrapper = open(HomeworkForm);
      await flushPromises();
      await wrapper.get('#homework-title').setValue('Lesson draft');
      await wrapper.get('#homework-instructions').setValue('Show the solution');
      expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
      await wrapper.get('form').trigger('submit');
      expect(homeworkApi.create).not.toHaveBeenCalled();

      resolveGroup({ ...page, items: [{ id, name: 'Selected group', archivedAt: null }] });
      await flushPromises();
      expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined();
      await wrapper.get('form').trigger('submit');
      expect(homeworkApi.create).toHaveBeenCalledExactlyOnceWith(
        org,
        expect.objectContaining({
          groupId: id,
          title: 'Lesson draft',
          instructions: 'Show the solution',
        }),
      );
    } finally {
      groups.mockRestore();
      roster.mockRestore();
      schedule.mockRestore();
    }
  });
});

describe('Homework teacher review', () => {
  it('keeps unsent feedback and prevents it from being applied to the next version', async () => {
    const next = answer('RESUBMITTED');
    next.submission.version++;
    next.submission.currentVersion!.text = 'New answer';
    vi.mocked(homeworkApi.answer)
      .mockResolvedValueOnce(answer('SUBMITTED'))
      .mockResolvedValue(next);
    const wrapper = open(HomeworkReviewView);
    await flushPromises();
    await wrapper.get('textarea').setValue('For the previous version');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.find('[data-confirm]').exists()).toBe(true);
    window.dispatchEvent(new Event('focus'));
    await flushPromises();
    expect(wrapper.text()).toContain('New answer');
    expect(wrapper.find('[data-confirm]').exists()).toBe(false);
    expect(wrapper.get('textarea').element.value).toBe('For the previous version');
    expect(findButton(wrapper, 'education.homeworkAccept').attributes('disabled')).toBeDefined();
    await wrapper.get('form').trigger('submit');
    expect(homeworkApi.review).not.toHaveBeenCalled();
    await findButton(wrapper, 'education.homeworkDiscardFeedback').trigger('click');
    expect(wrapper.get('textarea').element.value).toBe('');
    expect(findButton(wrapper, 'education.homeworkAccept').attributes('disabled')).toBeUndefined();
  });

  it('requires a return comment and never sends an acceptance grade with a return', async () => {
    vi.mocked(homeworkApi.review).mockResolvedValue(answer('RETURNED'));
    vi.mocked(homeworkApi.answer)
      .mockResolvedValueOnce(answer('SUBMITTED'))
      .mockResolvedValueOnce(answer('RETURNED'));
    const wrapper = open(HomeworkReviewView);
    await flushPromises();
    await findButton(wrapper, 'education.homeworkReturn').trigger('click');
    expect(wrapper.text()).toContain('education.homeworkReturnComment');
    expect(homeworkApi.review).not.toHaveBeenCalled();
    await wrapper.find('select').setValue('mastered');
    await wrapper.find('textarea').setValue('Add a stopping condition.');
    await findButton(wrapper, 'education.homeworkReturn').trigger('click');
    wrapper.findComponent({ name: 'AppConfirmDialog' }).vm.$emit('confirm');
    await flushPromises();
    expect(homeworkApi.review).toHaveBeenCalledWith(
      org,
      id,
      expect.objectContaining({
        decision: 'returned',
        resultStatus: null,
        comment: 'Add a stopping condition.',
      }),
    );
    expect(homeworkApi.answer).toHaveBeenCalledTimes(2);
    expect(wrapper.find('form').exists()).toBe(false);
  });

  it('refreshes the server answer and workspace header after acceptance', async () => {
    vi.mocked(homeworkApi.review).mockResolvedValue(answer('REVIEWED'));
    vi.mocked(homeworkApi.answer)
      .mockResolvedValueOnce(answer('SUBMITTED'))
      .mockResolvedValueOnce(answer('REVIEWED'));
    const wrapper = open(HomeworkReviewView);
    await flushPromises();
    await wrapper.find('form').trigger('submit');
    wrapper.findComponent({ name: 'AppConfirmDialog' }).vm.$emit('confirm');
    await flushPromises();
    expect(homeworkApi.review).toHaveBeenCalledTimes(1);
    expect(homeworkApi.answer).toHaveBeenCalledTimes(2);
    expect((state.workspace as { refreshHeader: unknown }).refreshHeader).toHaveBeenCalledTimes(1);
    expect(wrapper.text()).toContain('education.homeworkREVIEWED');
    expect(wrapper.find('form').exists()).toBe(false);
  });
});
