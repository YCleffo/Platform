import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { organizationHeaders } from '@/shared/api/core/organizationHeaders';
import { ApiError, ApiResponseError } from '@/shared/api/errors';
import { isBoolean, isNumber, isRecord, isString, isUuid } from '@/shared/api/guards';

const phases = [
  'lobby',
  'mafia',
  'doctor',
  'detective',
  'dawn',
  'discussion',
  'vote',
  'result',
  'finished',
] as const;
const roles = ['mafia', 'doctor', 'detective', 'citizen'] as const;
const actions = [
  'join',
  'leave',
  'ready',
  'start',
  'advance',
  'finish',
  'rematch',
  'vote',
] as const;

export type MafiaPhase = (typeof phases)[number];
export type MafiaRole = (typeof roles)[number];
export type MafiaAction =
  | { type: 'join' | 'leave' | 'start' | 'advance' | 'finish' | 'rematch' }
  | { type: 'ready'; ready: boolean }
  | { type: 'vote'; voterId?: string; targetId: string | null };
export type MafiaCommand = MafiaAction & { step: number; commandId: string };
export type MafiaCreation = { title: string } & (
  | { mode: 'online'; nightSeconds: number; discussionSeconds: number; voteSeconds: number }
  | { mode: 'table'; names: string[]; doctor: boolean; detective: boolean; mafiaCount: number }
);

export interface MafiaSummary {
  id: string;
  title: string;
  mode: MafiaCreation['mode'];
  phase: MafiaPhase;
  round: number;
  step: number;
  playerCount: number;
  isHost: boolean;
  joined: boolean;
  createdAt: string;
  winner: 'citizens' | 'mafia' | 'cancelled' | null;
}

export interface MafiaPage {
  items: MafiaSummary[];
  canCreate: boolean;
  nextOffset: number | null;
}

export interface MafiaPlayer {
  id: string;
  name: string;
  alive: boolean;
  ready: boolean;
  role: MafiaRole | null;
}

export interface MafiaSnapshot extends MafiaSummary {
  revision: number;
  live: boolean;
  serverTime: string;
  deadline: string | null;
  hostName: string;
  settings: {
    mafiaCount: number;
    doctor: boolean;
    detective: boolean;
    nightSeconds: number;
    discussionSeconds: number;
    voteSeconds: number;
  };
  players: MafiaPlayer[];
  me: string | null;
  votes: { voterId: string; targetId: string | null }[];
  checks: { round: number; playerId: string; mafia: boolean }[];
  eliminatedId: string | null;
  actions: MafiaAction['type'][];
  newGameId: string | null;
}

function isCount(value: unknown): value is number {
  return isNumber(value) && Number.isSafeInteger(value) && value >= 0;
}

function isInstant(value: unknown): value is string {
  return isString(value) && Number.isFinite(Date.parse(value));
}

function isSummary(value: unknown): value is MafiaSummary {
  return (
    isRecord(value) &&
    isUuid(value.id) &&
    isString(value.title) &&
    (value.mode === 'table' || value.mode === 'online') &&
    phases.some((phase) => phase === value.phase) &&
    isCount(value.round) &&
    isCount(value.step) &&
    isCount(value.playerCount) &&
    isBoolean(value.isHost) &&
    isBoolean(value.joined) &&
    isInstant(value.createdAt) &&
    (value.winner === null ||
      value.winner === 'citizens' ||
      value.winner === 'mafia' ||
      value.winner === 'cancelled')
  );
}

function isPlayer(value: unknown): value is MafiaPlayer {
  return (
    isRecord(value) &&
    isUuid(value.id) &&
    isString(value.name) &&
    isBoolean(value.alive) &&
    isBoolean(value.ready) &&
    (value.role === null || roles.some((role) => role === value.role))
  );
}

function isSnapshot(value: unknown): value is MafiaSnapshot {
  if (!isRecord(value) || !isSummary(value)) return false;
  const { settings, players, me, votes, checks, actions: available } = value;
  if (!Array.isArray(players) || players.length !== value.playerCount || !players.every(isPlayer))
    return false;
  const seats = new Set(players.map((player) => player.id));
  const isSeat = (id: unknown) => isUuid(id) && seats.has(id);
  return (
    seats.size === players.length &&
    isCount(value.revision) &&
    isBoolean(value.live) &&
    (value.live || value.phase === 'finished') &&
    isInstant(value.serverTime) &&
    (value.deadline === null || isInstant(value.deadline)) &&
    isString(value.hostName) &&
    isRecord(settings) &&
    isCount(settings.mafiaCount) &&
    isBoolean(settings.doctor) &&
    isBoolean(settings.detective) &&
    isCount(settings.nightSeconds) &&
    isCount(settings.discussionSeconds) &&
    isCount(settings.voteSeconds) &&
    (value.isHost ? me === null : isSeat(me)) &&
    Array.isArray(votes) &&
    votes.every(
      (vote) =>
        isRecord(vote) &&
        isSeat(vote.voterId) &&
        (value.isHost || vote.voterId === me) &&
        (vote.targetId === null || isSeat(vote.targetId)),
    ) &&
    Array.isArray(checks) &&
    checks.every(
      (check) =>
        isRecord(check) && isCount(check.round) && isSeat(check.playerId) && isBoolean(check.mafia),
    ) &&
    (value.eliminatedId === null || isSeat(value.eliminatedId)) &&
    Array.isArray(available) &&
    available.every((action) => actions.some((type) => type === action)) &&
    (value.newGameId === null || isUuid(value.newGameId))
  );
}

const gamesPath = '/activity/mafia/games';

function gamePath(id: string): string {
  if (!isUuid(id)) throw new ApiError(404, 'not_found', '');
  return `${gamesPath}/${id}`;
}

export const mafiaApi = {
  async list(org: string, offset: number, signal: AbortSignal): Promise<MafiaPage> {
    const path = `${gamesPath}?offset=${offset}`;
    const page = await coreAdminHttp.request<unknown>(path, {
      method: 'GET',
      headers: organizationHeaders(org),
      signal,
    });
    if (
      !isRecord(page) ||
      !Array.isArray(page.items) ||
      !page.items.every(isSummary) ||
      !isBoolean(page.canCreate) ||
      (page.nextOffset !== null && !isCount(page.nextOffset))
    )
      throw new ApiResponseError(path);
    return { items: page.items, canCreate: page.canCreate, nextOffset: page.nextOffset };
  },
  async game(org: string, id: string, signal: AbortSignal): Promise<MafiaSnapshot> {
    const path = gamePath(id);
    const snapshot = await coreAdminHttp.request<unknown>(path, {
      method: 'GET',
      headers: organizationHeaders(org),
      signal,
    });
    if (!isSnapshot(snapshot) || snapshot.id !== id) throw new ApiResponseError(path);
    return snapshot;
  },
  async create(
    org: string,
    body: MafiaCreation & { commandId: string },
    signal: AbortSignal,
  ): Promise<MafiaSnapshot> {
    const snapshot = await coreAdminHttp.request<unknown>(gamesPath, {
      method: 'POST',
      headers: organizationHeaders(org),
      signal,
      body,
    });
    if (!isSnapshot(snapshot) || !snapshot.isHost) throw new ApiResponseError(gamesPath);
    return snapshot;
  },
  async command(
    org: string,
    id: string,
    body: MafiaCommand,
    signal: AbortSignal,
  ): Promise<MafiaSnapshot | { left: true }> {
    const path = `${gamePath(id)}/commands`;
    const result = await coreAdminHttp.request<unknown>(path, {
      method: 'POST',
      headers: organizationHeaders(org),
      signal,
      body,
    });
    if (body.type === 'leave' && isRecord(result) && result.left === true) return { left: true };
    if (
      !isSnapshot(result) ||
      body.type === 'leave' ||
      (body.type !== 'rematch' && result.id !== id)
    )
      throw new ApiResponseError(path);
    return result;
  },
};
