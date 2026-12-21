import { mount } from '@vue/test-utils';
import { effectScope, ref } from 'vue';
import { i18n } from '@/shared/i18n';
import { describe, expect, it, vi } from 'vitest';
import DeviceDetailsPanel from './DeviceDetailsPanel.vue';
import { deviceApi, type DeviceDetail } from './api';
import { useDeviceActions } from './useDeviceActions';

vi.mock('../workspace', () => ({
  useEducationWorkspace: () => ({ organizationId: 'school', revision: 1 }),
}));
vi.mock('@/shared/composables/useToast', () => ({ useToast: () => ({ show: vi.fn() }) }));
vi.mock('../i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../i18n')>()),
  useEducationI18n: () => ({ t: (key: string) => key, locale: ref('en') }),
}));
const device: DeviceDetail = {
  id: '11111111-2222-3333-4444-555555555555',
  name: 'PC 1',
  number: '1',
  classroomId: null,
  classroomName: null,
  status: 'AVAILABLE',
  enrollmentState: 'confirmed',
  lastSeenAt: null,
  createdAt: '2026-03-08T10:00:00Z',
  stateVersion: 2,
  availableActions: [],
  sessions: [],
  commands: [],
  progress: null,
  lastError: null,
  recovery: null,
  online: true,
};
describe('device details permissions', () => {
  it.each([
    ['', '1', 'education.computerNumber'],
    ['Lab', '', 'Lab'],
    ['', '', 'education.unnamedComputer'],
  ])('shows a complete heading for name %s and number %s', (name, number, title) => {
    const wrapper = mount(DeviceDetailsPanel, {
      global: { plugins: [i18n] },
      props: { device: { ...device, name, number }, busy: false },
    });
    try {
      expect(wrapper.get('h3').text()).toBe(title);
    } finally {
      wrapper.unmount();
    }
  });

  it('identifies a test session so it cannot be mistaken for verified Windows sign-in', () => {
    const wrapper = mount(DeviceDetailsPanel, {
      global: { plugins: [i18n] },
      props: { device: { ...device, testAdapter: true }, busy: false },
    });
    expect(wrapper.text()).toContain('education.testSessionMode');
    expect(wrapper.classes()).toContain('app-page-content');
    expect(wrapper.get('h3').text()).toContain(device.name);
    expect(wrapper.get('.app-metadata-list [data-device-status]').text()).toBe(
      'education.device_available',
    );
  });
  it('retains the student and failed session while recovery still owns its documents', () => {
    const wrapper = mount(DeviceDetailsPanel, {
      global: { plugins: [i18n] },
      props: {
        device: {
          ...device,
          status: 'RECOVERY_REQUIRED',
          availableActions: ['retry_recovery'],
          sessions: [
            {
              id: device.id,
              deviceId: device.id,
              studentId: device.id,
              studentPersonId: device.id,
              studentName: 'Student with retained documents',
              status: 'FAILED',
              desiredStatus: null,
              startedAt: device.createdAt,
            },
          ],
          progress: { stage: 'awaiting_windows_logon', completed: 0, total: 1 },
          recovery: { required: true, reason: 'FAILED', retryAllowed: true },
        },
        busy: false,
      },
    });
    expect(wrapper.text()).toContain('Student with retained documents');
    expect(wrapper.text()).toContain('education.session_failed');
    expect(wrapper.text()).toContain('education.stage_awaiting_windows_logon');
    expect(wrapper.find('[data-action="assign"]').exists()).toBe(false);
    expect(wrapper.find('[data-action="retry_recovery"]').exists()).toBe(true);
  });
  it('uses the technical session without disclosing unrelated or revoked participants', async () => {
    const activeSession = { id: 'active', status: 'ACTIVE', desiredStatus: 'ENDING' };
    const student = {
      id: 'old',
      deviceId: device.id,
      studentId: 'private-student',
      studentPersonId: 'private-person',
      studentName: 'Previous student',
      status: 'PREPARING',
      desiredStatus: null,
      startedAt: device.createdAt,
    };
    const observed: DeviceDetail = {
      ...device,
      activeSession,
      availableActions: ['assign'],
      sessions: [student],
    };
    const wrapper = mount(DeviceDetailsPanel, {
      global: { plugins: [i18n] },
      props: { device: observed, busy: false },
    });
    try {
      expect(wrapper.text()).toContain('education.session_active');
      expect(wrapper.text()).toContain('education.session_ending');
      expect(wrapper.text()).not.toContain('Previous student');
      expect(wrapper.text()).not.toContain('education.session_preparing');
      expect(wrapper.find('[data-action="assign"]').exists()).toBe(false);
      const current = { ...student, id: activeSession.id, studentName: '' };
      await wrapper.setProps({ device: { ...observed, sessions: [student, current] } });
      expect(wrapper.text()).toContain(i18n.global.t('common.nameMissing'));
      expect(wrapper.text()).not.toContain('private-');
      await wrapper.setProps({ device: { ...observed, sessions: [] } });
      expect(wrapper.text()).not.toContain(i18n.global.t('common.nameMissing'));
      await wrapper.setProps({ device: { ...observed, activeSession: null } });
      expect(wrapper.text()).toContain('education.noSessions');
      expect(wrapper.text()).not.toContain('Previous student');
      expect(wrapper.find('[data-action="assign"]').exists()).toBe(true);
    } finally {
      wrapper.unmount();
    }
  });

  it('ends or cancels only the confirmed session even if no participant is visible', async () => {
    const activeSession = { id: 'active', status: 'ACTIVE', desiredStatus: null };
    const observed: DeviceDetail = { ...device, activeSession, availableActions: ['end_session'] };
    const detail = ref<DeviceDetail>(observed);
    const confirm = vi.fn<(entry: { run: () => Promise<void> }) => void>();
    const end = vi
      .spyOn(deviceApi, 'endSession')
      .mockResolvedValue({ sessionId: 'active', ending: true });
    const cancel = vi.spyOn(deviceApi, 'cancelAssignment').mockResolvedValue({
      sessionId: 'pending',
      cancelled: true,
    });
    const scope = effectScope();
    try {
      const actions = scope.run(() =>
        useDeviceActions({
          detail,
          detailId: ref(device.id),
          detailLoading: ref(false),
          detailError: ref(''),
          loadDetail: vi.fn(),
          refresh: vi.fn(),
          openEdit: vi.fn(),
          confirm,
        }),
      )!;
      await actions.deviceAction('end_session');
      detail.value = { ...observed, activeSession: { ...activeSession, id: 'changed' } };
      await confirm.mock.calls[0]![0].run();
      expect(end).not.toHaveBeenCalled();
      detail.value = observed;
      await actions.deviceAction('end_session');
      await confirm.mock.calls[1]![0].run();
      expect(end).toHaveBeenCalledExactlyOnceWith('school', device.id, 'active');
      detail.value = {
        ...observed,
        availableActions: ['cancel_assignment'],
        activeSession: { id: 'pending', status: 'AUTHORIZED', desiredStatus: null },
      };
      await actions.deviceAction('cancel_assignment');
      await confirm.mock.calls[2]![0].run();
      expect(cancel).toHaveBeenCalledExactlyOnceWith('school', device.id, 'pending', 2);
      detail.value = { ...observed, activeSession: null };
      await actions.deviceAction('end_session');
      detail.value = { ...observed, availableActions: [] };
      await actions.deviceAction('end_session');
      expect(confirm).toHaveBeenCalledTimes(3);
    } finally {
      scope.stop();
      end.mockRestore();
      cancel.mockRestore();
    }
  });

  it('shows only server permitted actions even for an available computer', async () => {
    const wrapper = mount(DeviceDetailsPanel, {
      global: { plugins: [i18n] },
      props: { device, busy: false },
    });
    expect(wrapper.find('[data-action="assign"]').exists()).toBe(false);
    await wrapper.setProps({
      device: {
        ...device,
        status: 'RECOVERY_REQUIRED',
        availableActions: ['retry_recovery'],
        activeSession: { id: device.id, status: 'FAILED', desiredStatus: null },
        recovery: { required: true, reason: 'network', retryAllowed: true },
      },
    });
    expect(wrapper.find('[data-action="assign"]').exists()).toBe(false);
    await wrapper.get('[data-action="retry_recovery"]').trigger('click');
    expect(wrapper.emitted('action')).toEqual([['retry_recovery']]);
  });
  it('blocks repeat actions while a request is pending and displays actual progress/errors', () => {
    const wrapper = mount(DeviceDetailsPanel, {
      global: { plugins: [i18n] },
      props: {
        device: {
          ...device,
          availableActions: ['end_session'],
          activeSession: { id: device.id, status: 'ACTIVE', desiredStatus: null },
          progress: { stage: 'sync_out', completed: 2, total: 3 },
          lastError: {
            code: 'checksum_mismatch',
            message: 'The file was not accepted',
            at: '2026-03-08T10:00:00Z',
          },
        },
        busy: true,
      },
    });
    expect(wrapper.get('[data-action="end_session"]').attributes('disabled')).toBeDefined();
    const progress = wrapper.get('[role="progressbar"][aria-label="education.syncProgress"]');
    expect(progress.attributes('aria-valuenow')).toBe('2');
    expect(progress.attributes('aria-valuemax')).toBe('3');
    expect(wrapper.text()).toContain('checksum_mismatch');
    expect(wrapper.text()).toContain('education.storageIntegrityFailed');
    expect(wrapper.text()).not.toContain('The file was not accepted');
  });
  it('localizes unrecognized stages and errors without displaying arbitrary agent diagnostics', () => {
    const wrapper = mount(DeviceDetailsPanel, {
      global: { plugins: [i18n] },
      props: {
        device: {
          ...device,
          progress: { stage: 'private-stage', completed: 0, total: 0 },
          lastError: {
            code: 'debug: private agent path',
            message: 'private error',
            at: device.createdAt,
          },
        },
        busy: false,
      },
    });
    expect(wrapper.text()).toContain('education.otherDeviceStage');
    expect(wrapper.text()).toContain('education.deviceOperationFailed');
    expect(wrapper.text()).not.toContain('private');
  });
});
