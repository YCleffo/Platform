import { config, flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AssessmentPolicyFields from '@/modules/activity/components/AssessmentPolicyFields.vue';
import ActivityConfigFields from './ActivityConfigFields.vue';
import { i18n } from '@/shared/i18n';
import { ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { educationApi } from './api';
import { activityApi } from './activityApi';
import GroupActivitiesView from './GroupActivitiesView.vue';
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ params: { id: 'group-a' } }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}));
vi.mock('./workspace', () => ({ useEducationWorkspace: () => ({ organizationId: 'school-a' }) }));
vi.mock('@/core/admin/adminAuthStore', () => ({ useAdminAuthStore: () => ({ can: () => true }) }));
vi.mock('./i18n', () => ({
  useEducationI18n: () => ({ t: (key: string) => key, locale: ref('en') }),
}));
vi.mock('./resources', async (importOriginal) => ({
  ...(await importOriginal<typeof import('./resources')>()),
  useEducationError: () => () => 'Request failed',
}));
vi.mock('./api', () => ({
  educationApi: {
    group: vi.fn(),
    groupStudents: vi.fn(),
    activityAssignments: vi.fn(),
    groupActivityResults: vi.fn(),
    assignActivity: vi.fn(),
  },
}));
vi.mock('./activityApi', () => ({ activityApi: { catalog: vi.fn(), groupProgress: vi.fn() } }));
config.global.plugins = [i18n];
config.global.mocks = { $t: (key: string) => key };
const wrappers: VueWrapper[] = [];
const page = { items: [], limit: 50, offset: 0, nextOffset: null };
beforeEach(() => {
  vi.clearAllMocks();
  coreAdminSession.set({
    accessToken: 'teacher-a',
    refreshToken: 'refresh',
    sessionId: 'a',
    accessExpiresAt: '',
    sessionExpiresAt: '',
  });
  vi.mocked(educationApi.group).mockResolvedValue({ id: 'group-a', name: 'Group A' });
  vi.mocked(educationApi.groupStudents).mockResolvedValue({
    ...page,
    items: [{ id: 'student-a', personId: 'person-a', name: 'Ada' }],
  });
  vi.mocked(educationApi.activityAssignments).mockResolvedValue(page);
  vi.mocked(educationApi.groupActivityResults).mockResolvedValue(page);
  vi.mocked(educationApi.assignActivity).mockResolvedValue({ id: 'assigned' } as never);
  vi.mocked(activityApi.catalog).mockResolvedValue({
    items: [
      {
        id: 'typing',
        code: 'platform-typing',
        name: 'Platform Typing',
        kind: 'typing',
        enabled: true,
        contractVersion: 2,
        config: {},
        metrics: [],
        requiredPermission: 'play',
      },
      {
        id: 'logic',
        code: 'platform-logic',
        name: 'Platform Logic',
        kind: 'web-game',
        enabled: true,
        contractVersion: 1,
        config: {},
        metrics: [],
        requiredPermission: 'play',
      },
    ],
  });
  vi.mocked(activityApi.groupProgress).mockResolvedValue({
    items: [],
    from: '2026-11-01',
    to: '2026-11-14',
  });
});
afterEach(() => {
  wrappers.splice(0).forEach((w) => w.unmount());
  coreAdminSession.clear();
});
async function open() {
  const wrapper = mount(GroupActivitiesView, {
    global: { stubs: { RouterLink: true, ActivityProgressPanel: true, EducationState: true } },
  });
  wrappers.push(wrapper);
  await flushPromises();
  return wrapper;
}
describe('teacher activity assignment and period integration', () => {
  it('uses the shared assessment policies with the configured assignment inputs', async () => {
    const wrapper = mount(ActivityConfigFields, {
      props: { activityCode: 'platform-assessment', modelValue: { language: 'ru' } },
    });
    wrappers.push(wrapper);
    expect(wrapper.findComponent(AssessmentPolicyFields).exists()).toBe(true);
    const passing = wrapper.get<HTMLInputElement>('#activity-config-passing-score');
    expect(passing.element.step).toBe('5');
    await passing.setValue('85');
    await wrapper.get<HTMLInputElement>('#activity-config-shuffle-options').setValue(true);
    expect(wrapper.emitted('update:modelValue')).toEqual([
      [{ language: 'ru', passingScorePercent: 85 }],
      [{ language: 'ru', shuffleOptions: true }],
    ]);
    await wrapper.get('#activity-config-reveal-policy').trigger('click');
    const revealMenu = document.getElementById('activity-config-reveal-policy-menu');
    const policies = revealMenu?.querySelectorAll<HTMLElement>('[data-menu-id]');
    expect(Array.from(policies ?? [], (option) => option.dataset.menuId)).toEqual([
      'after_grading',
      'immediate',
      'never',
    ]);
  });

  it('assigns a server-catalog Logic activity to one group student using Logic settings', async () => {
    const wrapper = await open();
    const dropdowns = wrapper.findAllComponents(AppDropdown);
    dropdowns[0]!.vm.$emit('update:modelValue', 'platform-logic');
    dropdowns[1]!.vm.$emit('update:modelValue', 'student-a');
    await wrapper.vm.$nextTick();
    expect(wrapper.text()).toContain('education.rounds');
    expect(wrapper.text()).not.toContain('education.typingMode');
    const configFields = wrapper.findComponent(ActivityConfigFields);
    configFields.vm.$emit('update:modelValue', {
      ...configFields.props('modelValue'),
      difficulty: 3,
      rounds: 10,
      maxAttempts: 2,
    });
    await wrapper.vm.$nextTick();
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(educationApi.assignActivity).toHaveBeenCalledWith('school-a', 'platform-logic', {
      studentId: 'student-a',
      config: { language: 'ru', difficulty: 3, rounds: 10, maxAttempts: 2 },
    });
    expect(wrapper.text()).toContain('education.activityAssigned');
  });
  it('applies a valid period to both server analytics and attempt history', async () => {
    const wrapper = await open();
    const before = vi.mocked(activityApi.groupProgress).mock.calls.length;
    const inputs = wrapper.findAllComponents(AppInput);
    inputs
      .find((input) => input.props('id') === 'group-activity-period-from')!
      .vm.$emit('update:modelValue', '2026-11-01');
    inputs
      .find((input) => input.props('id') === 'group-activity-period-to')!
      .vm.$emit('update:modelValue', '2026-11-14');
    await wrapper.vm.$nextTick();
    expect(activityApi.groupProgress).toHaveBeenCalledTimes(before);
    await wrapper.findAll('form')[1]!.trigger('submit');
    await flushPromises();
    expect(activityApi.groupProgress).toHaveBeenLastCalledWith(
      'school-a',
      'group-a',
      '2026-11-01',
      '2026-11-14',
      'platform-typing',
      expect.any(AbortSignal),
    );
    expect(activityApi.groupProgress).toHaveBeenCalledTimes(before + 1);
    expect(educationApi.groupActivityResults).toHaveBeenLastCalledWith(
      'school-a',
      'group-a',
      'platform-typing',
      0,
      expect.any(AbortSignal),
      { from: '2026-11-01', to: '2026-11-14' },
    );
    const periodInputs = wrapper.findAllComponents(AppInput);
    periodInputs
      .find((input) => input.props('id') === 'group-activity-period-from')!
      .vm.$emit('update:modelValue', '2026-12-01');
    await wrapper.vm.$nextTick();
    expect(
      wrapper.findAll('form')[1]!.get('button[type="submit"]').attributes('disabled'),
    ).toBeDefined();
    await wrapper.findAll('form')[1]!.trigger('submit');
    expect(activityApi.groupProgress).toHaveBeenCalledTimes(before + 1);
  });
});
