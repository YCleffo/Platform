import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import type { ChatContext } from '../chatTypes';
import type { MediaGrant } from './MediaProvider';

export type CallKind = 'audio' | 'video';
export type CallStatus = 'invited' | 'joined' | 'declined' | 'missed' | 'left';

export interface CallParticipant {
  personId: string;
  name: string;
  status: CallStatus;
  mediaId: string | null;
}

export interface ChatCall {
  id: string;
  roomId: string;
  roomTitle: string | null;
  contextType: string | null;
  contextId: string | null;
  kind: CallKind;
  group: boolean;
  state: 'opening' | 'ringing' | 'active' | 'ended';
  revision: number;
  initiatorId: string | null;
  createdAt: string;
  ringUntil: string;
  expired: boolean;
  connectedAt: string | null;
  endedAt: string | null;
  endReason:
    | 'declined'
    | 'cancelled'
    | 'hangup'
    | 'timeout'
    | 'access_revoked'
    | 'disconnected'
    | 'unavailable'
    | null;
  myStatus: CallStatus;
  muted: boolean;
  canEnd: boolean;
  participants: CallParticipant[];
}

export interface CallScope {
  organizationId: string;
  personId: string;
  context?: ChatContext;
}

export interface CallTicket {
  call: ChatCall;
  media: MediaGrant;
}

export interface CallList {
  enabled: boolean;
  items: ChatCall[];
}

export type CallResponse = 'decline' | 'leave' | 'end';

function contextParams(scope: CallScope): Record<string, string> {
  return scope.context ? { contextType: scope.context.type, contextId: scope.context.id } : {};
}

function contextQuery(scope: CallScope): string {
  return scope.context ? '?' + new URLSearchParams(contextParams(scope)) : '';
}

export const callApi = {
  list(scope: CallScope, signal: AbortSignal): Promise<CallList> {
    return coreAdminHttp.request('/chat/calls' + contextQuery(scope), {
      method: 'GET',
      headers: organizationHeaders(scope.organizationId),
      signal,
    });
  },
  get(scope: CallScope, id: string, signal: AbortSignal): Promise<ChatCall> {
    return coreAdminHttp.request('/chat/calls/' + encodeURIComponent(id) + contextQuery(scope), {
      method: 'GET',
      headers: organizationHeaders(scope.organizationId),
      signal,
    });
  },
  start(
    scope: CallScope,
    roomId: string,
    kind: CallKind,
    clientKey: string,
    signal: AbortSignal,
  ): Promise<CallTicket> {
    return coreAdminHttp.request('/chat/rooms/' + encodeURIComponent(roomId) + '/calls', {
      method: 'POST',
      headers: organizationHeaders(scope.organizationId),
      body: { ...contextParams(scope), kind, clientKey },
      signal,
    });
  },
  join(
    scope: CallScope,
    call: ChatCall,
    clientKey: string,
    signal: AbortSignal,
  ): Promise<CallTicket> {
    const previousMediaId = call.participants.find(
      (person) => person.personId === scope.personId,
    )?.mediaId;
    return coreAdminHttp.request('/chat/calls/' + encodeURIComponent(call.id) + '/join', {
      method: 'POST',
      headers: organizationHeaders(scope.organizationId),
      body: { ...contextParams(scope), clientKey, previousMediaId },
      signal,
    });
  },
  respond(
    scope: CallScope,
    call: ChatCall,
    action: CallResponse,
    signal?: AbortSignal,
  ): Promise<ChatCall> {
    const path = '/chat/calls/' + encodeURIComponent(call.id);
    const mediaId = call.participants.find((person) => person.personId === scope.personId)?.mediaId;
    const url =
      action === 'leave' ? path + '/leave' : action === 'end' ? path + '/end' : path + '/decline';
    return coreAdminHttp.request(url, {
      method: 'POST',
      headers: organizationHeaders(scope.organizationId),
      body: action === 'leave' ? { ...contextParams(scope), mediaId } : contextParams(scope),
      signal,
    });
  },
};
