import { realtimeClient, type RealtimeEventEnvelope } from './realtimeClient';

interface UserChannelScope {
  organizationId: string;
  personId: string;
}

/** All consumers share one wire subscription, even if the notification inbox is unavailable. */
export function subscribeUserEvents(
  scope: UserChannelScope,
  handle: (event: RealtimeEventEnvelope) => void,
  reconcile?: () => void,
): () => void {
  const { organizationId, personId } = scope;
  let active = true;
  let connectedBefore = false;
  const unsubscribe = realtimeClient.subscribe('user:' + personId, (event) => {
    if (active && event.organizationId === organizationId) handle(event);
  });
  const unsubscribeStatus =
    reconcile &&
    realtimeClient.onStatusChange((status, connectedOrg) => {
      if (!active || status !== 'connected' || connectedOrg !== organizationId) return;
      if (connectedBefore) reconcile();
      // Initial reads already belong to this scope.
      connectedBefore = true;
    });
  return () => {
    if (!active) return;
    active = false;
    unsubscribeStatus?.();
    unsubscribe();
  };
}
