import { describe, expect, it, vi } from 'vitest';
import type { CallTrack } from './MediaProvider';
import { TrackSampler } from './trackStats';

const remote: CallTrack = {
  source: 'camera',
  id: 'camera',
  participant: 'peer',
  local: false,
  muted: false,
  attach: vi.fn(),
  detach: vi.fn(),
};

function report(rows: Array<{ id: string; type: string } & Record<string, unknown>>) {
  return new Map(rows.map((item) => [item.id, item])) as unknown as RTCStatsReport;
}

describe('Call debug panel', () => {
  it('uses the selected ICE pair and converts browser units for a received track', () => {
    const sampler = new TrackSampler();
    const frame = {
      type: 'inbound-rtp',
      id: 'in',
      timestamp: 1000,
      bytesReceived: 8000,
      framesDecoded: 10,
      frameWidth: 1280,
      frameHeight: 720,
      packetsLost: 2,
      packetsReceived: 98,
      jitter: 0.015,
      codecId: 'video',
      transportId: 'tx',
    };
    const first = sampler.read(remote, report([frame]));
    expect(first.bitrate).toBeUndefined();
    const next = sampler.read(
      remote,
      report([
        { ...frame, timestamp: 2000, bytesReceived: 108000, framesDecoded: 40 },
        { type: 'codec', id: 'video', mimeType: 'video/VP8' },
        { type: 'transport', id: 'tx', selectedCandidatePairId: 'pair', iceState: 'connected' },
        { type: 'candidate-pair', id: 'other', currentRoundTripTime: 0.3 },
        {
          type: 'candidate-pair',
          id: 'pair',
          localCandidateId: 'local',
          currentRoundTripTime: 0.012,
        },
        {
          type: 'local-candidate',
          id: 'local',
          candidateType: 'relay',
          protocol: 'udp',
          relayProtocol: 'tls',
        },
      ]),
    );
    expect(next).toMatchObject({
      codec: 'VP8',
      width: 1280,
      height: 720,
      fps: 30,
      bitrate: 800000,
      rtt: 12,
      jitter: 15,
      loss: 2,
      ice: 'connected',
      candidateType: 'relay',
      protocol: 'udp',
      relayProtocol: 'tls',
    });
  });

  it('aggregates active simulcast layers and ignores reset or missing counters', () => {
    const sampler = new TrackSampler();
    const local = { ...remote, local: true };
    const primary = {
      type: 'outbound-rtp',
      id: 'main',
      timestamp: 1000,
      bytesSent: 50000,
      packetsSent: 100,
      frameWidth: 1280,
      frameHeight: 720,
      framesPerSecond: 30,
      remoteId: 'remote',
    };
    const secondary = {
      ...primary,
      id: 'small',
      frameWidth: 320,
      frameHeight: 180,
      bytesSent: 4000,
    };
    sampler.read(local, report([primary, secondary]));
    const stats = sampler.read(
      local,
      report([
        { ...primary, timestamp: 1500, bytesSent: 100000 },
        { ...secondary, timestamp: 1500, bytesSent: 9000 },
        {
          type: 'remote-inbound-rtp',
          id: 'remote',
          packetsLost: 0,
          roundTripTime: 0.025,
          jitter: 0.002,
        },
      ]),
      'connected',
    );
    expect(stats).toMatchObject({
      bitrate: 880000,
      fps: 30,
      width: 1280,
      height: 720,
      rtt: 25,
      jitter: 2,
      loss: 0,
    });
    const restart = sampler.read(
      local,
      report([{ ...primary, timestamp: 2000, bytesSent: 50 }]),
      'checking',
    );
    expect(restart.bitrate).toBeUndefined();
    expect(restart.loss).toBeUndefined();
    expect(restart.ice).toBe('checking');
    expect(sampler.read(local, report([]))).toEqual({
      id: remote.id,
      participant: remote.participant,
      source: remote.source,
      local: true,
      ice: undefined,
    });
  });
});
