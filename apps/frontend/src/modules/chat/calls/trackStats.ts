import type { CallTrack, TrackStats } from './MediaProvider';

interface Sample {
  timestamp: number;
  bytes: number;
  frames?: number;
}

interface RtpStat extends RTCStats {
  codecId?: string;
  transportId?: string;
  remoteId?: string;
  bytesReceived?: number;
  bytesSent?: number;
  packetsReceived?: number;
  packetsSent?: number;
  packetsLost?: number;
  framesPerSecond?: number;
  framesDecoded?: number;
  framesEncoded?: number;
  frameWidth?: number;
  frameHeight?: number;
  jitter?: number;
  roundTripTime?: number;
}

function rate(current: number, previous: number, elapsed: number) {
  return elapsed > 0 && current >= previous ? ((current - previous) * 1000) / elapsed : undefined;
}

/** One baseline per RTP stream. Simulcast layers can appear, disappear or reset independently. */
export class TrackSampler {
  private previous = new Map<string, Sample>();

  read(track: CallTrack, report: RTCStatsReport, ice?: string): TrackStats {
    const streams: RtpStat[] = [];
    const direction = track.local ? 'outbound-rtp' : 'inbound-rtp';
    report.forEach((entry: RtpStat) => {
      if (entry.type === direction) streams.push(entry);
    });
    const result: TrackStats = {
      id: track.id,
      participant: track.participant,
      source: track.source,
      local: track.local,
      ice,
    };
    const next = new Map<string, Sample>();
    let primary: RtpStat | undefined;
    let primaryRate = -1;
    let fps: number | undefined;
    for (const stream of streams) {
      const bytes = stream.bytesSent ?? stream.bytesReceived ?? 0;
      const frames = stream.framesEncoded ?? stream.framesDecoded;
      const previous = this.previous.get(stream.id);
      next.set(stream.id, { timestamp: stream.timestamp, bytes, frames });
      const elapsed = stream.timestamp - (previous?.timestamp ?? stream.timestamp);
      const bitrate = previous && rate(bytes, previous.bytes, elapsed);
      if (bitrate !== undefined) result.bitrate = (result.bitrate ?? 0) + bitrate * 8;
      const activity = bitrate ?? bytes;
      if (activity > primaryRate) {
        primaryRate = activity;
        primary = stream;
        fps = stream.framesPerSecond;
        if (fps === undefined && frames !== undefined && previous?.frames !== undefined) {
          fps = rate(frames, previous.frames, elapsed);
        }
      }
    }
    this.previous = next;
    if (!primary) return result;

    const codec = primary.codecId
      ? (report.get(primary.codecId) as { mimeType?: string } | undefined)
      : undefined;
    result.codec = codec?.mimeType?.split('/').pop();
    result.width = primary.frameWidth;
    result.height = primary.frameHeight;
    result.fps = fps;
    const inbound = track.local
      ? primary.remoteId
        ? (report.get(primary.remoteId) as RtpStat | undefined)
        : undefined
      : primary;
    result.jitter = inbound?.jitter === undefined ? undefined : inbound.jitter * 1000;
    const lost = inbound?.packetsLost;
    if (lost !== undefined && lost >= 0) {
      const count = primary.packetsSent ?? (primary.packetsReceived ?? 0) + lost;
      if (count > 0) result.loss = Math.min(100, (lost / count) * 100);
    }
    const transport = primary.transportId
      ? (report.get(primary.transportId) as
          | {
              selectedCandidatePairId?: string;
              iceState?: string;
            }
          | undefined)
      : undefined;
    const pair = transport?.selectedCandidatePairId
      ? (report.get(transport.selectedCandidatePairId) as
          | {
              localCandidateId?: string;
              currentRoundTripTime?: number;
              state?: string;
            }
          | undefined)
      : undefined;
    const candidate = pair?.localCandidateId
      ? (report.get(pair.localCandidateId) as
          | {
              candidateType?: string;
              protocol?: string;
              relayProtocol?: string;
            }
          | undefined)
      : undefined;
    const seconds = pair?.currentRoundTripTime ?? inbound?.roundTripTime;
    result.rtt = seconds === undefined ? undefined : seconds * 1000;
    result.ice = transport?.iceState ?? ice ?? pair?.state;
    result.candidateType = candidate?.candidateType;
    result.protocol = candidate?.protocol;
    result.relayProtocol = candidate?.relayProtocol;
    return result;
  }
}
