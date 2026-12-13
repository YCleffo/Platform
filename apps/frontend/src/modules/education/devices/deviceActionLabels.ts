import type { DeviceAction } from './api';
import { educationCopy } from '../i18n';

const fallbackLabels = {
  deviceCommand: 'otherDeviceCommand',
  deviceEvent: 'otherDeviceEvent',
  command: 'otherDeviceStatus',
  session: 'otherDeviceStatus',
  stage: 'otherDeviceStage',
} as const satisfies Record<string, keyof typeof educationCopy>;

export function deviceLabel(
  category: keyof typeof fallbackLabels,
  value: string,
  translate: (key: string) => string,
): string {
  const key = `${category}_${value.toLowerCase()}`;
  return translate(
    'education.' + (Object.hasOwn(educationCopy, key) ? key : fallbackLabels[category]),
  );
}

export const deviceActionLabelKeys: Record<DeviceAction, string> = {
  assign: 'assignStudent',
  enroll: 'generateEnrollment',
  revoke: 'revokeDevice',
  edit: 'editDevice',
  end_session: 'endSession',
  cancel_assignment: 'cancelAssignment',
  retry_recovery: 'retryRecovery',
};
