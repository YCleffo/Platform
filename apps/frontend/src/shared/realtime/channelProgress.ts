/** Bound recent duplicate tracking per channel. Older ids may be replayed after a lengthy disconnect. */
const SEEN_EVENTS_PER_CHANNEL = 1000;

/** A tab also follows channels of its neighbours: the socket allows 200 at a time. */
const TRACKED_CHANNELS = 400;

interface Progress {
  cursor: number | undefined;
  seen: Set<string>;
}

/**
 * Remembers what was delivered in each channel. A sequence number does not prove the commit
 * order: an event below the cursor can still be new, and only its id tells whether it is.
 */
export class ChannelProgress {
  private readonly channels = new Map<string, Progress>();

  cursor(channel: string): number | undefined {
    return this.channels.get(channel)?.cursor;
  }

  /** The starting position of a channel that has not delivered anything yet. */
  begin(channel: string, seq: number): void {
    const progress = this.track(channel);
    progress.cursor ??= seq;
  }

  /** Returns false for an event that was already accepted. The cursor only moves forward. */
  accept(event: { channel: string; eventId: string; seq: number; ephemeral?: boolean }): boolean {
    if (event.ephemeral && event.seq <= 0) return true;
    const progress = this.track(event.channel);
    if (!event.ephemeral && event.eventId) {
      if (progress.seen.has(event.eventId)) return false;
      progress.seen.add(event.eventId);
      if (progress.seen.size > SEEN_EVENTS_PER_CHANNEL)
        progress.seen.delete(progress.seen.values().next().value!);
    }
    if (event.seq > 0) progress.cursor = Math.max(progress.cursor ?? 0, event.seq);
    return true;
  }

  forget(channel: string): void {
    this.channels.delete(channel);
  }

  clear(): void {
    this.channels.clear();
  }

  private track(channel: string): Progress {
    const progress = this.channels.get(channel) ?? { cursor: undefined, seen: new Set<string>() };
    // The most recently active channels stay at the end.
    this.channels.delete(channel);
    this.channels.set(channel, progress);
    if (this.channels.size > TRACKED_CHANNELS)
      this.channels.delete(this.channels.keys().next().value!);
    return progress;
  }
}
