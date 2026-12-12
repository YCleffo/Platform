import { beforeEach, describe, expect, it } from 'vitest';
import {
  beginSession,
  endSession,
  getSessionPrincipal,
  hasSession,
  getSessionEpoch,
} from './session';

describe('session', () => {
  beforeEach(() => {
    endSession();
  });

  it('stores only the confirmed user ID and starts a new UI epoch', () => {
    const before = getSessionEpoch();
    beginSession('a');
    expect(getSessionPrincipal()).toBe('a');
    expect(hasSession()).toBe(true);
    expect(getSessionEpoch()).toBeGreaterThan(before);
  });

  it('invalidates the previous epoch when the server session changes', () => {
    beginSession('a');
    const epoch = getSessionEpoch();
    beginSession('b');
    expect(getSessionPrincipal()).toBe('b');
    expect(getSessionEpoch()).toBeGreaterThan(epoch);
  });

  it('clears the user and invalidates the epoch on endSession', () => {
    beginSession('a');
    const epoch = getSessionEpoch();
    endSession();
    expect(getSessionPrincipal()).toBeNull();
    expect(hasSession()).toBe(false);
    expect(getSessionEpoch()).not.toBe(epoch);
  });
});
