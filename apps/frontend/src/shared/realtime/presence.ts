/** People who do not show their status, which is the default, are `hidden`. */
export type PresenceStatus = 'online' | 'offline' | 'hidden';

export interface PresenceEntry {
  personId: string;
  status: PresenceStatus;
  lastSeenAt: string | null;
}

export function isPresenceStatus(value: unknown): value is PresenceStatus {
  return value === 'online' || value === 'offline' || value === 'hidden';
}

/** A status this version does not know says nothing about the person, like a hidden one. */
export function presenceEntry(
  personId: string,
  status: unknown,
  lastSeenAt: unknown,
): PresenceEntry {
  const known = isPresenceStatus(status) ? status : 'hidden';
  return {
    personId,
    status: known,
    lastSeenAt: known !== 'hidden' && typeof lastSeenAt === 'string' ? lastSeenAt : null,
  };
}

/** The status to show, or null when there is nothing to tell about the person. */
export function visiblePresence(
  presence: PresenceEntry | null | undefined,
): 'online' | 'offline' | null {
  return presence?.status === 'online' || presence?.status === 'offline' ? presence.status : null;
}
