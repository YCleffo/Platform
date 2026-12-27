// @vitest-environment happy-dom
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import { createActivityWorkspacePinia } from '@/test/activityWorkspace';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { i18n } from '@/shared/i18n';
import { coreAdminSession } from '@/core/admin/session';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import StudentActivityView from './StudentActivityView.vue';
import { studentSession } from './session';
import { studentPortalApi } from './api';
import { actT } from '@/modules/activity/activityI18n';
import LogicLabPlugin from '@/modules/activity/plugins/LogicLabPlugin.vue';

const mockQuery = ref<Record<string, string>>({});
const replaceMock = vi.fn();

vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ query: mockQuery.value }),
  useRouter: () => ({ replace: replaceMock }),
}));

vi.mock('../i18n', () => ({
  useEducationI18n: () => ({ t: (k: string) => k, locale: ref('en') }),
}));

vi.mock('./learningAssignments', () => ({
  useLearningAssignments: () => ({
    items: ref([]),
    id: ref(''),
    selected: ref(null),
    loading: ref(false),
    error: ref(null),
    allowed: ref(true),
    refresh: vi.fn(),
  }),
}));

vi.mock('./api', () => ({
  studentPortalApi: {
    home: vi.fn().mockResolvedValue({ pendingAttempts: [] }),
    activities: vi.fn().mockResolvedValue({
      items: [
        { code: 'platform-typing', enabled: true },
        { code: 'platform-logic', enabled: true },
      ],
    }),
  },
}));

vi.mock('../homework/api', () => {
  const detail = {
    assignment: {
      id: '01950000-0000-7000-8000-000000000077',
      title: 'Logic HW',
      status: 'PUBLISHED',
      type: 'activity',
      activityCode: 'platform-logic',
      maxAttempts: 3,
    },
    recipient: {
      id: '01950000-0000-7000-8000-000000000088',
      activityAssignmentId: '01950000-0000-7000-8000-000000000099',
      activityId: '01950000-0000-7000-8000-000000000098',
    },
    submission: { state: 'IN_PROGRESS' },
  };
  return {
    homeworkApi: {
      studentDetail: vi.fn().mockResolvedValue(detail),
      attachActivity: vi.fn().mockResolvedValue(detail),
    },
  };
});

vi.mock('@/modules/activity/activityApi', () => ({
  activityApi: {
    bootstrapPlugin: vi.fn().mockResolvedValue({
      id: '01950000-0000-7000-8000-000000000010',
      pluginCode: 'platform-logic',
      title: 'Logic & Patterns Lab',
    }),
  },
}));

const wrappers: Array<VueWrapper> = [];
const flush = async () => {
  await flushPromises();
  await new Promise<void>((resolve) => setTimeout(resolve, 10));
  await flushPromises();
};

let pinia: ReturnType<typeof createActivityWorkspacePinia>;
beforeEach(() => {
  studentSession.organizationId = '01950000-0000-7000-8000-000000000001';
  vi.clearAllMocks();
  vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(() => {});
  mockQuery.value = {};
  coreAdminSession.set({
    accessToken: 'token',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: '01950000-0000-7000-8000-000000000002',
  });
  pinia = createActivityWorkspacePinia();
});

afterEach(() => {
  studentSession.organizationId = '';
  while (wrappers.length) wrappers.pop()?.unmount();
  coreAdminSession.clear();
});

describe('Student activities and assignments', () => {
  it('keeps typing closed if the organization flag is off even when the catalog still lists it', async () => {
    const { activityApi } = await import('@/modules/activity/activityApi');
    useOperationsCenter(pinia).capabilities = {
      modules: { activity: true },
      features: { 'activity.platform-typing': false },
      limits: {},
    };
    const wrapper = mount(StudentActivityView, {
      props: { plugin: 'platform-typing' },
      global: { plugins: [pinia, i18n], stubs: { RouterLink: true, ActivityRunnerView: true } },
    });
    wrappers.push(wrapper);
    await flushPromises();
    expect(wrapper.text()).toContain(actT('activityUnavailable'));
    expect(activityApi.bootstrapPlugin).not.toHaveBeenCalled();
  });

  it('rejects direct links to disabled typing without bootstrapping a practice or a homework runner', async () => {
    const { activityApi } = await import('@/modules/activity/activityApi');
    const { homeworkApi } = await import('../homework/api');
    vi.mocked(studentPortalApi.activities).mockResolvedValueOnce({ items: [] });
    mockQuery.value = { homework: '01950000-0000-7000-8000-000000000077' };
    const wrapper = mount(StudentActivityView, {
      props: { plugin: 'platform-typing' },
      global: { plugins: [i18n], stubs: { RouterLink: true, ActivityRunnerView: true } },
    });
    wrappers.push(wrapper);
    await flushPromises();
    expect(wrapper.text()).toContain(actT('activityUnavailable'));
    expect(wrapper.findComponent({ name: 'ActivityRunnerView' }).exists()).toBe(false);
    expect(homeworkApi.studentDetail).not.toHaveBeenCalled();
    mockQuery.value = {};
    await flushPromises();
    expect(activityApi.bootstrapPlugin).not.toHaveBeenCalled();
  });

  it('bootstraps canonical platform-logic item and mounts ActivityRunnerView in open practice', async () => {
    const { activityApi } = await import('@/modules/activity/activityApi');
    const wrapper = mount(StudentActivityView, {
      props: { plugin: 'platform-logic' },
      global: {
        plugins: [i18n],
        stubs: {
          RouterLink: true,
          ActivityRunnerView: {
            props: ['organizationId', 'activityId', 'assignmentId', 'initialConfig'],
            template:
              '<div data-test="canonical-runner" :data-aid="activityId" :data-asgn="assignmentId"></div>',
          },
        },
      },
    });
    wrappers.push(wrapper);
    await flush();

    expect(activityApi.bootstrapPlugin).toHaveBeenCalledWith(
      '01950000-0000-7000-8000-000000000001',
      'platform-logic',
      expect.any(AbortSignal),
    );
    const runner = wrapper.find('[data-test="canonical-runner"]');
    expect(runner.exists()).toBe(true);
    expect(runner.attributes('data-aid')).toBe('01950000-0000-7000-8000-000000000010');
    expect(wrapper.find('#logic-practice-language').exists()).toBe(true);
    await wrapper.setProps({ plugin: 'platform-typing' });
    await flushPromises();
    expect(activityApi.bootstrapPlugin).toHaveBeenLastCalledWith(
      '01950000-0000-7000-8000-000000000001',
      'platform-typing',
      expect.any(AbortSignal),
    );
    expect(wrapper.find('[data-test="canonical-runner"]').exists()).toBe(true);
    expect(wrapper.find('#logic-practice-language').exists()).toBe(false);
  });

  it('attaches finished canonical attempt to homework recipient when run inside homework mode', async () => {
    const { homeworkApi } = await import('../homework/api');
    const { activityApi } = await import('@/modules/activity/activityApi');
    mockQuery.value = { homework: '01950000-0000-7000-8000-000000000077' };

    const wrapper = mount(StudentActivityView, {
      props: { plugin: 'platform-logic' },
      global: {
        plugins: [i18n],
        stubs: {
          RouterLink: true,
          ActivityRunnerView: {
            emits: ['finished'],
            props: ['organizationId', 'activityId', 'assignmentId'],
            template:
              '<button data-test="finish-sim" :data-aid="activityId" :data-asgn="assignmentId" @click="$emit(\'finished\', { attemptId: \'01950000-0000-7000-8000-000000000123\', score: 5, maxScore: 5, percentage: 100, passed: true })">Finish</button>',
          },
        },
      },
    });
    wrappers.push(wrapper);
    await flush();

    const btn = wrapper.find('[data-test="finish-sim"]');
    expect(btn.exists()).toBe(true);
    expect(btn.attributes('data-aid')).toBe('01950000-0000-7000-8000-000000000098');
    expect(btn.attributes('data-asgn')).toBe('01950000-0000-7000-8000-000000000099');
    expect(activityApi.bootstrapPlugin).not.toHaveBeenCalled();

    await btn.trigger('click');
    await flush();

    expect(homeworkApi.attachActivity).toHaveBeenCalledWith(
      '01950000-0000-7000-8000-000000000001',
      '01950000-0000-7000-8000-000000000077',
      '01950000-0000-7000-8000-000000000123',
    );
    await wrapper.setProps({ plugin: 'platform-typing' });
    await flushPromises();
    expect(wrapper.find('[data-test="finish-sim"]').exists()).toBe(false);
    expect(wrapper.text()).toContain('education.homeworkLocked');
    expect(activityApi.bootstrapPlugin).not.toHaveBeenCalled();
  });

  it('LogicLabPlugin submits answers and renders breakdown explanations in readonly review', async () => {
    const wrapper = mount(LogicLabPlugin, {
      props: {
        exercise: {
          rounds: [{ id: 'r1', prompt: 'Continue: 2, 4, 6, ?', options: ['7', '8', '9'] }],
        },
        readonly: true,
        initialAnswers: { r1: '7' },
        evaluation: {
          breakdown: [
            {
              itemId: 'r1',
              correct: false,
              expected: '8',
              actual: '7',
              explanation: 'Each term adds +2.',
            },
          ],
        },
      },
    });
    wrappers.push(wrapper);

    expect(wrapper.text()).toContain('Each term adds +2.');
    expect(wrapper.text()).toContain('(8)');
    const verdict = wrapper.get('.uact-logic__verdict');
    expect(verdict.text()).toMatch(/Incorrect|Неверно/);
    expect(verdict.get('use').attributes('href')).toMatch(/#close$/);
  });
});
