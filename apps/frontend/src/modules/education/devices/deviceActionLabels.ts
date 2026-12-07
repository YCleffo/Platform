import type { DeviceAction } from './api';

export const deviceActionLabelKeys: Record<DeviceAction, string> = {
  assign: 'assignStudent',
  enroll: 'generateEnrollment',
  revoke: 'revokeDevice',
  edit: 'editDevice',
  end_session: 'endSession',
  cancel_assignment: 'cancelAssignment',
  retry_recovery: 'retryRecovery',
};
