import { createActivityWorkspacePinia } from '@/test/activityWorkspace';
import { config, flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { activityApi as engineApi } from '@/modules/activity/activityApi';
import { actT } from '@/modules/activity/activityI18n';
import AssessmentPolicyFields from '@/modules/activity/components/AssessmentPolicyFields.vue';
import RevokeAssignmentButton from '@/modules/activity/components/RevokeAssignmentButton.vue';
import { ApiError } from '@/shared/api/errors';
import ActivityConfigFields from './ActivityConfigFields.vue';
import { i18n } from '@/shared/i18n';
import { ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { coreAdminSession } from '@/core/admin/session';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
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
  vi.spyOn(realtimeClient, 'subscribe').mockReturnValue(() => {});
  coreAdminSession.set({
    accessToken: 'teacher-a',
    refreshToken: 'refresh',
    sessionId: 'a',
    accessExpiresAt: '',
    sessionExpiresAt: '',
  });
  createActivityWorkspacePinia();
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
    ...page,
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
    global: { stubs: { RouterLink: true, ActivityProgressPanel: true } },
  });
  wrappers.push(wrapper);
  await flushPromises();
  return wrapper;
}
describe('teacher activity assignment and period integration', () => {
  it('only loads enabled exercises when the default typing trainer is switched off', async () => {
    vi.mocked(activityApi.catalog).mockResolvedValueOnce({
      items: [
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
    const wrapper = await open();
    const picker = wrapper
      .findAllComponents(AppDropdown)
      .find((field) => field.find('#group-activity').exists());
    expect(picker?.props()).toMatchObject({
      options: [{ value: 'platform-logic', label: 'Platform Logic' }],
      modelValue: 'platform-logic',
    });
    expect(educationApi.groupActivityResults).toHaveBeenCalledExactlyOnceWith(
      'school-a',
      'group-a',
      'platform-logic',
      0,
      expect.any(AbortSignal),
      expect.any(Object),
    );
    expect(vi.mocked(activityApi.groupProgress).mock.calls.map((call) => call[4])).toEqual([
      'platform-logic',
    ]);
  });

  it('requests group assignments on demand without loading the roster to find recipients', async () => {
    vi.mocked(educationApi.groupStudents).mockResolvedValue({ ...page, nextOffset: 50 });
    vi.mocked(educationApi.activityAssignments).mockResolvedValue({
      ...page,
      nextOffset: 50,
      items: [
        {
          id: 'assignment',
          canRevoke: true,
          activityId: 'typing',
          activityName: 'Typing',
          activityCode: 'platform-typing',
          groupId: null,
          groupName: null,
          studentId: 'later',
          studentName: 'Page Two',
          studentPersonId: 'person',
          config: {},
          completion: null,
          createdAt: '2026-11-01',
          opensAt: null,
          dueAt: null,
        },
      ],
    });
    const wrapper = await open();
    expect(educationApi.activityAssignments).not.toHaveBeenCalled();
    const disclosure = wrapper
      .findAllComponents(AppDisclosure)
      .find((el) => el.props('label') === 'education.activityAssignments')!;
    disclosure.vm.$emit('update:modelValue', true);
    await flushPromises();
    expect(educationApi.activityAssignments).toHaveBeenCalledWith(
      'school-a',
      0,
      expect.any(AbortSignal),
      'group-a',
    );
    const table = disclosure.getComponent(AppDataTable);
    expect(table.text()).toContain('Page Two');
    const revoke = vi.spyOn(engineApi, 'revokeAssignment').mockResolvedValue({
      id: 'assignment',
      status: 'CANCELLED',
      revokedAt: '2026-11-14T10:00:00Z',
    });
    await table
      .findAll('button')
      .find((button) => button.text().includes(actT('revokeAssignment')))!
      .trigger('click');
    expect(revoke).not.toHaveBeenCalled();
    const dialog = table.getComponent(AppConfirmDialog);
    expect(dialog.props('modelValue')).toBe(true);
    dialog.vm.$emit('confirm');
    dialog.vm.$emit('confirm');
    await flushPromises();
    expect(revoke).toHaveBeenCalledExactlyOnceWith('school-a', 'assignment');
    expect(educationApi.activityAssignments).toHaveBeenCalledTimes(2);
    revoke.mockRestore();
    table.vm.$emit('update:offset', 50);
    await flushPromises();
    expect(educationApi.activityAssignments).toHaveBeenCalledWith(
      'school-a',
      50,
      expect.any(AbortSignal),
      'group-a',
    );
    expect(vi.mocked(educationApi.groupStudents).mock.calls.every((call) => call[2] === 0)).toBe(
      true,
    );
  });
  it('offers revocation only where the server allows it and explains homework ownership', async () => {
    const row = {
      activityId: 'typing',
      activityName: 'Typing',
      activityCode: 'platform-typing',
      groupId: 'group-a',
      groupName: 'Group A',
      studentId: null,
      studentPersonId: null,
      config: {},
      completion: null,
      createdAt: '2026-11-01',
      opensAt: null,
      dueAt: null,
    };
    vi.mocked(educationApi.activityAssignments).mockResolvedValue({
      ...page,
      items: [
        { ...row, id: 'from-homework', canRevoke: false },
        { ...row, id: 'own', canRevoke: true },
      ],
    });
    const wrapper = await open();
    const disclosure = wrapper
      .findAllComponents(AppDisclosure)
      .find((el) => el.props('label') === 'education.activityAssignments')!;
    disclosure.vm.$emit('update:modelValue', true);
    await flushPromises();
    const buttons = disclosure.findAllComponents(RevokeAssignmentButton);
    expect(buttons.map((button) => button.props('assignmentId'))).toEqual(['own']);
    const revoke = vi
      .spyOn(engineApi, 'revokeAssignment')
      .mockRejectedValue(
        new ApiError(409, 'assignment_managed_by_homework', 'assignment_managed_by_homework'),
      );
    await buttons[0]!.get('button').trigger('click');
    const dialog = buttons[0]!.getComponent(AppConfirmDialog);
    dialog.vm.$emit('confirm');
    await flushPromises();
    expect(dialog.props('actionError')).toBe(actT('assignmentManagedByHomework'));
    revoke.mockRestore();
  });
  it('pages activity progress independently from attempts and resets it on student selection', async () => {
    vi.mocked(activityApi.groupProgress).mockResolvedValueOnce({
      ...page,
      from: '2026-11-01',
      to: '2026-11-14',
      nextOffset: 50,
    });
    const wrapper = await open();
    const pager = wrapper
      .findAllComponents(AppPagination)
      .find((el) => el.props('label') === 'education.activityAnalytics')!;
    pager.vm.$emit('update:offset', 50);
    await flushPromises();
    expect(vi.mocked(activityApi.groupProgress).mock.lastCall?.[6]).toBe(50);
    expect(educationApi.groupActivityResults).toHaveBeenCalledTimes(1);
    const filter = wrapper
      .findAllComponents(AppDropdown)
      .find((el) => el.find('#group-activity-history-student').exists())!;
    filter.vm.$emit('update:modelValue', 'student-a');
    await flushPromises();
    expect(vi.mocked(activityApi.groupProgress).mock.lastCall?.slice(6)).toEqual([0, 'student-a']);
  });
  it('keeps past participants available only in the history filter', async () => {
    vi.mocked(educationApi.groupActivityResults).mockResolvedValue({
      ...page,
      items: [
        {
          id: 'old',
          studentId: 'former',
          personId: 'past',
          name: 'Former',
          source: 'browser',
          status: 'revoked',
          startedAt: '2026-11-02T10:30:00Z',
          finishedAt: null,
        },
      ],
    });
    const wrapper = await open();
    const dropdown = (id: string) =>
      wrapper
        .findAllComponents(AppDropdown)
        .find((field) => field.find(`#${id}`).exists())!
        .props();
    const former = { value: 'former', label: 'Former' };
    expect(dropdown('group-activity-history-student')).toMatchObject({
      searchable: 'remote',
      options: expect.arrayContaining([former]),
    });
    expect(dropdown('group-activity-student')).toMatchObject({
      searchable: 'remote',
      options: expect.not.arrayContaining([former]),
    });
  });
  it('filters the history before paging and preserves the assignment recipient when cleared', async () => {
    vi.mocked(educationApi.groupStudents).mockResolvedValue({
      ...page,
      items: [
        { id: 'student-a', personId: 'person-a', name: 'Ada' },
        { id: 'student-b', personId: 'person-b', name: 'Ben' },
      ],
    });
    const firstPage = {
      ...page,
      nextOffset: 50,
      items: [
        {
          id: 'attempt-a',
          studentId: 'student-a',
          personId: 'person-a',
          name: 'Ada',
          source: 'browser',
          status: 'revoked' as const,
          startedAt: '2026-11-02T10:30:00Z',
          finishedAt: null,
        },
      ],
    };
    vi.mocked(educationApi.groupActivityResults).mockImplementation(
      async (_org, _group, _activity, offset, _signal, filters) =>
        filters?.studentId ? page : { ...firstPage, offset: offset ?? 0 },
    );
    const wrapper = await open();
    const dropdown = (id: string) =>
      wrapper.findAllComponents(AppDropdown).find((field) => field.find(`#${id}`).exists())!;
    const table = () => wrapper.getComponent(AppDataTable);
    expect(table().text()).toContain('education.attempt_revoked');
    expect(table().text()).not.toContain('education.revokeActivityAttempt');
    dropdown('group-activity-student').vm.$emit('update:modelValue', 'student-a');
    await flushPromises();
    expect(educationApi.groupActivityResults).toHaveBeenCalledTimes(1);
    table().vm.$emit('update:offset', 50);
    await flushPromises();
    expect(vi.mocked(educationApi.groupActivityResults).mock.lastCall?.[3]).toBe(50);

    dropdown('group-activity-history-student').vm.$emit('update:modelValue', 'student-b');
    await flushPromises();
    expect(vi.mocked(activityApi.groupProgress).mock.lastCall?.slice(6)).toEqual([0, 'student-b']);
    expect(educationApi.groupActivityResults).toHaveBeenCalledTimes(3);
    expect(educationApi.groupActivityResults).toHaveBeenLastCalledWith(
      'school-a',
      'group-a',
      'platform-typing',
      0,
      expect.any(AbortSignal),
      expect.objectContaining({
        studentId: 'student-b',
        from: expect.any(String),
        to: expect.any(String),
      }),
    );
    expect(table().text()).toContain('education.noSearchResults');
    expect(wrapper.get('#group-activity-history-student').text()).toBe('Ben');
    await table().get('.app-empty__action button').trigger('click');
    await flushPromises();
    expect(
      vi.mocked(educationApi.groupActivityResults).mock.lastCall?.[5]?.studentId,
    ).toBeUndefined();
    expect(wrapper.get('#group-activity-student').text()).toBe('Ada');
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    expect(educationApi.assignActivity).toHaveBeenCalledWith(
      'school-a',
      'platform-typing',
      expect.objectContaining({ studentId: 'student-a' }),
    );
  });

  it('keeps assignment controls available without a history filter when no records exist', async () => {
    const wrapper = await open();
    expect(wrapper.find('#group-activity-student').exists()).toBe(true);
    expect(wrapper.find('#group-activity-history-student').exists()).toBe(false);
    expect(wrapper.getComponent(AppDataTable).text()).toContain('education.noTrainingResults');
    expect(wrapper.getComponent(AppDataTable).find('.app-pagination').exists()).toBe(false);
  });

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
      0,
      undefined,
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
