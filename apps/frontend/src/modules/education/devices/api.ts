import {
  isUuid as uuid,
  isRecord as record,
  isString as text,
  isNullableString as nullableText,
} from '@/shared/api/guards';
import { type Guard, pageGuard, integer, instant } from '../educationGuards';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import { ApiResponseError } from '@/shared/api/errors';

export interface DeviceClassroom {
  id: string;
  name: string;
  createdAt: string;
  archivedAt?: string | null;
}
export type ClassroomSelection = Pick<DeviceClassroom, 'id' | 'name'>;
export interface DeviceSession {
  id: string;
  deviceId: string;
  studentId: string;
  studentPersonId: string;
  studentName: string;
  status: string;
  desiredStatus: string | null;
  startedAt: string;
  endedAt?: string | null;
}
export const deviceStates = [
  'AVAILABLE',
  'RESERVED',
  'PREPARING',
  'SYNCING_IN',
  'ACTIVE',
  'SYNCING_OUT',
  'CLEANUP',
  'RECOVERY_REQUIRED',
  'ERROR',
  'OFFLINE',
] as const;
export type DeviceStatus = (typeof deviceStates)[number];
export interface Device {
  id: string;
  name: string;
  number: string;
  classroomId: string | null;
  classroomName: string | null;
  status: DeviceStatus;
  enrollmentState: 'pending' | 'confirmed' | 'revoked';
  lastSeenAt: string | null;
  createdAt: string;
}
export const deviceActions = [
  'assign',
  'enroll',
  'revoke',
  'edit',
  'end_session',
  'cancel_assignment',
  'retry_recovery',
] as const;
export type DeviceAction = (typeof deviceActions)[number];
export interface DeviceCommand {
  id: string;
  kind: string;
  payload: DevicePayload;
  status: string;
  createdAt: string;
  expiresAt: string;
  acknowledgedAt: string | null;
}
export interface SessionProgress {
  stage: string;
  completed: number;
  total: number;
}
export interface SessionError {
  code: string;
  message: string;
  at: string;
}
export interface RecoveryStatus {
  required: boolean;
  reason: string | null;
  retryAllowed: boolean;
}
type ActiveSession = Pick<DeviceSession, 'id' | 'status' | 'desiredStatus'>;
export interface DeviceDetail extends Device {
  activeSession?: ActiveSession | null;
  sessions: DeviceSession[];
  stateVersion: number;
  availableActions: DeviceAction[];
  commands: DeviceCommand[];
  progress: SessionProgress | null;
  lastError: SessionError | null;
  recovery: RecoveryStatus | null;
  agentVersion?: string | null;
  online?: boolean;
  testAdapter?: boolean;
}
export function activeDeviceSession(device: DeviceDetail): ActiveSession | null {
  // Older servers omit this field. An explicit null always overrides history.
  if (device.activeSession !== undefined) return device.activeSession;
  return (
    device.sessions.find((item) => item.deviceId === device.id && item.status !== 'CLOSED') ?? null
  );
}

export function canDevice(device: DeviceDetail | null, action: DeviceAction): boolean {
  if (!device?.availableActions.includes(action)) return false;
  const sessionAction =
    action === 'end_session' || action === 'cancel_assignment' || action === 'retry_recovery';
  return sessionAction === !!activeDeviceSession(device);
}
export interface DeviceEvent {
  id: string;
  kind: string;
  payload: DevicePayload;
  createdAt: string;
}
export interface DeviceEnrollment {
  id: string;
  deviceId: string;
  code: string;
  expiresAt: string;
}

const sessionStates = [
  'AUTHORIZED',
  'PREPARING',
  'WINDOWS_PROFILE_READY',
  'SYNCING_IN',
  'ACTIVE',
  'ENDING',
  'SYNCING_OUT',
  'STORAGE_CONFIRMED',
  'CLEANUP',
  'CLOSED',
  'SYNC_PENDING',
  'RECOVERY_REQUIRED',
  'FAILED',
];
const classroomGuard: Guard<DeviceClassroom> = (v): v is DeviceClassroom =>
  record(v) &&
  uuid(v.id) &&
  text(v.name) &&
  instant(v.createdAt) &&
  (v.archivedAt == null || instant(v.archivedAt));
const deviceGuard: Guard<Device> = (v): v is Device =>
  record(v) &&
  uuid(v.id) &&
  text(v.name) &&
  text(v.number) &&
  (v.classroomId === null || uuid(v.classroomId)) &&
  nullableText(v.classroomName) &&
  deviceStates.includes(v.status as DeviceStatus) &&
  ['pending', 'confirmed', 'revoked'].includes(String(v.enrollmentState)) &&
  (v.lastSeenAt === null || instant(v.lastSeenAt)) &&
  instant(v.createdAt);
const sessionSummaryGuard: Guard<ActiveSession> = (v): v is ActiveSession =>
  record(v) &&
  uuid(v.id) &&
  text(v.status) &&
  sessionStates.includes(v.status) &&
  (v.desiredStatus === null || (text(v.desiredStatus) && sessionStates.includes(v.desiredStatus)));
const sessionGuard: Guard<DeviceSession> = (v): v is DeviceSession =>
  record(v) &&
  uuid(v.deviceId) &&
  uuid(v.studentId) &&
  uuid(v.studentPersonId) &&
  text(v.studentName) &&
  instant(v.startedAt) &&
  (v.endedAt == null || instant(v.endedAt)) &&
  sessionSummaryGuard(v);
// PHP's associative JSON decoding serializes an empty object as an empty array.
type DevicePayload = Record<string, unknown> | [];
const payloadGuard: Guard<DevicePayload> = (v): v is DevicePayload =>
  record(v) || (Array.isArray(v) && v.length === 0);
const commandGuard: Guard<DeviceCommand> = (v): v is DeviceCommand =>
  record(v) &&
  uuid(v.id) &&
  text(v.kind) &&
  payloadGuard(v.payload) &&
  text(v.status) &&
  instant(v.createdAt) &&
  instant(v.expiresAt) &&
  (v.acknowledgedAt === null || instant(v.acknowledgedAt));
const progressGuard: Guard<SessionProgress> = (v): v is SessionProgress =>
  record(v) && text(v.stage) && integer(v.completed) && integer(v.total) && v.completed <= v.total;
const errorGuard: Guard<SessionError> = (v): v is SessionError =>
  record(v) && text(v.code) && text(v.message) && instant(v.at);
const recoveryGuard: Guard<RecoveryStatus> = (v): v is RecoveryStatus =>
  record(v) &&
  typeof v.required === 'boolean' &&
  nullableText(v.reason) &&
  typeof v.retryAllowed === 'boolean';
const detailGuard: Guard<DeviceDetail> = (v): v is DeviceDetail => {
  if (!deviceGuard(v) || !record(v)) return false;
  return (
    Array.isArray(v.sessions) &&
    v.sessions.every((item) => sessionGuard(item) && item.deviceId === v.id) &&
    (v.activeSession === undefined ||
      v.activeSession === null ||
      (sessionSummaryGuard(v.activeSession) && v.activeSession.status !== 'CLOSED')) &&
    integer(v.stateVersion) &&
    Array.isArray(v.availableActions) &&
    v.availableActions.every((a) => deviceActions.includes(a as DeviceAction)) &&
    Array.isArray(v.commands) &&
    v.commands.every(commandGuard) &&
    (v.progress === null || progressGuard(v.progress)) &&
    (v.lastError === null || errorGuard(v.lastError)) &&
    (v.recovery === null || recoveryGuard(v.recovery)) &&
    (v.agentVersion === undefined || nullableText(v.agentVersion)) &&
    (v.testAdapter === undefined || typeof v.testAdapter === 'boolean') &&
    (v.online === undefined || typeof v.online === 'boolean')
  );
};
const enrollmentGuard: Guard<DeviceEnrollment> = (v): v is DeviceEnrollment =>
  record(v) && uuid(v.id) && uuid(v.deviceId) && text(v.code) && instant(v.expiresAt);
const eventGuard: Guard<DeviceEvent> = (v): v is DeviceEvent =>
  record(v) && uuid(v.id) && text(v.kind) && payloadGuard(v.payload) && instant(v.createdAt);

async function get<T>(
  path: string,
  org: string,
  guard: Guard<T>,
  signal?: AbortSignal,
): Promise<T> {
  const payload = await coreAdminHttp.request<unknown>(path, {
    method: 'GET',
    headers: organizationHeaders(org),
    signal,
  });
  if (guard(payload)) return payload;
  throw new ApiResponseError(path);
}
async function post<T>(path: string, org: string, body: unknown, guard: Guard<T>): Promise<T> {
  const payload = await coreAdminHttp.request<unknown>(path, {
    method: 'POST',
    headers: organizationHeaders(org),
    body,
  });
  if (guard(payload)) return payload;
  throw new ApiResponseError(path);
}
async function put<T>(path: string, org: string, body: unknown, guard: Guard<T>): Promise<T> {
  const payload = await coreAdminHttp.request<unknown>(path, {
    method: 'PUT',
    headers: organizationHeaders(org),
    body,
  });
  if (guard(payload)) return payload;
  throw new ApiResponseError(path);
}
const pathId = (id: string): string => encodeURIComponent(id);

export const deviceApi = {
  classrooms: (org: string, signal?: AbortSignal, offset = 0, search = '', archived = false) => {
    const params = new URLSearchParams({ offset: String(offset) });
    if (search) params.set('search', search);
    if (archived) params.set('archived', '1');
    return get(`/device-management/classrooms?${params}`, org, pageGuard(classroomGuard), signal);
  },
  createClassroom: (org: string, name: string) =>
    post('/device-management/classrooms', org, { name }, classroomGuard),
  updateClassroom: (org: string, id: string, name: string) =>
    put(`/device-management/classrooms/${pathId(id)}`, org, { name }, classroomGuard),
  restoreClassroom: (org: string, id: string) =>
    post(`/device-management/classrooms/${pathId(id)}/restore`, org, {}, classroomGuard),
  archiveClassroom: (org: string, id: string) =>
    post(`/device-management/classrooms/${pathId(id)}/archive`, org, {}, classroomGuard),
  devices: (
    org: string,
    offset = 0,
    classroomId?: string,
    status?: string,
    search?: string,
    signal?: AbortSignal,
  ) => {
    const params = new URLSearchParams({ offset: String(offset) });
    if (classroomId) params.set('classroomId', classroomId);
    if (status) params.set('status', status);
    if (search) params.set('search', search);
    return get(
      `/device-management/devices?${params.toString()}`,
      org,
      pageGuard(deviceGuard),
      signal,
    );
  },
  device: (org: string, id: string, signal?: AbortSignal) =>
    get(
      `/device-management/devices/${pathId(id)}`,
      org,
      (v): v is DeviceDetail => detailGuard(v) && v.id === id,
      signal,
    ),
  createDevice: (
    org: string,
    values: { classroomId?: string | null; name: string; number: string },
  ) => post('/device-management/devices', org, values, deviceGuard),
  updateDevice: (
    org: string,
    id: string,
    values: { classroomId?: string | null; name: string; number: string },
  ) => put(`/device-management/devices/${pathId(id)}`, org, values, deviceGuard),
  enroll: (org: string, id: string) =>
    post(`/device-management/devices/${pathId(id)}/enroll`, org, {}, enrollmentGuard),
  revoke: (org: string, id: string) =>
    post(
      `/device-management/devices/${pathId(id)}/revoke`,
      org,
      {},
      (v): v is { id: string; revoked: boolean } => record(v) && uuid(v.id) && v.revoked === true,
    ),
  startSession: (org: string, id: string, studentId: string, stateVersion?: number) =>
    post(
      `/device-management/devices/${pathId(id)}/session`,
      org,
      { studentId, stateVersion },
      sessionGuard,
    ),
  endSession: (org: string, id: string, sessionId: string) =>
    post(
      `/device-management/devices/${pathId(id)}/session/end`,
      org,
      { sessionId },
      (v): v is { sessionId: string; ending: boolean } =>
        record(v) && uuid(v.sessionId) && v.ending === true,
    ),
  cancelAssignment: (org: string, id: string, sessionId: string, stateVersion: number) =>
    post(
      `/device-management/devices/${pathId(id)}/session/cancel`,
      org,
      { sessionId, stateVersion },
      (v): v is { sessionId: string; cancelled: boolean } =>
        record(v) && uuid(v.sessionId) && v.cancelled === true,
    ),
  retryRecovery: (org: string, id: string, stateVersion: number) =>
    post(
      `/device-management/devices/${pathId(id)}/recovery/retry`,
      org,
      { stateVersion },
      (v): v is { sessionId: string; retrying: boolean } =>
        record(v) && uuid(v.sessionId) && v.retrying === true,
    ),
  sessions: (org: string, id: string, signal?: AbortSignal, offset = 0) =>
    get(
      `/device-management/devices/${pathId(id)}/sessions?offset=${offset}`,
      org,
      pageGuard((v): v is DeviceSession => sessionGuard(v) && v.deviceId === id),
      signal,
    ),
  commands: (org: string, id: string, offset = 0, signal?: AbortSignal) =>
    get(
      `/device-management/devices/${pathId(id)}/commands?offset=${offset}`,
      org,
      pageGuard(commandGuard),
      signal,
    ),
  events: (org: string, id: string, offset = 0, signal?: AbortSignal) =>
    get(
      `/device-management/devices/${pathId(id)}/events?offset=${offset}`,
      org,
      pageGuard(eventGuard),
      signal,
    ),
};
