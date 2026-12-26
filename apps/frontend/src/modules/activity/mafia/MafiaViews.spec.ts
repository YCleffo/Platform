import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, disposePinia } from 'pinia';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiError, ApiResponseError, NetworkError } from '@/shared/api/errors';
import { workspaceApi } from '@/shared/api/workspaceApi';
import { i18n } from '@/shared/i18n';
import { realtimeClient, type RealtimeEventEnvelope } from '@/shared/realtime/realtimeClient';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import MafiaGameView from './MafiaGameView.vue';
import MafiaLobbyView from './MafiaLobbyView.vue';
import { mafiaApi, type MafiaPlayer, type MafiaSnapshot, type MafiaSummary } from './mafiaApi';
import { mafiaT } from './mafiaI18n';

const org = '11111111-1111-4111-8111-111111111111';
const id = '22222222-2222-4222-8222-222222222222';
const player = '33333333-3333-4333-8333-333333333333';
const other = '44444444-4444-4444-8444-444444444444';
const gamePath = `/activity/mafia/games/${id}`;
const initialLocale = i18n.global.locale.value;
const summary: MafiaSummary = {
  id,
  title: 'Weekend game',
  mode: 'online',
  phase: 'lobby',
  round: 0,
  step: 0,
  playerCount: 2,
  isHost: false,
  joined: false,
  createdAt: '2026-12-01T10:00:00.000Z',
  winner: null,
};
const page = { items: [summary], canCreate: true, nextOffset: null };
const mary: MafiaPlayer = { id: player, name: 'Mary', role: null, ready: false, alive: true };
const mark: MafiaPlayer = { id: other, name: 'Mark', role: null, ready: true, alive: true };
const snapshot: MafiaSnapshot = {
  live: true,
  ...summary,
  joined: true,
  revision: 3,
  serverTime: summary.createdAt,
  deadline: null,
  hostName: 'Host',
  me: player,
  votes: [],
  checks: [],
  eliminatedId: null,
  newGameId: null,
  settings: {
    mafiaCount: 1,
    detective: true,
    doctor: true,
    nightSeconds: 45,
    discussionSeconds: 90,
    voteSeconds: 45,
  },
  players: [mary, mark],
  actions: ['ready', 'leave'],
};
const night: MafiaSnapshot = {
  ...snapshot,
  phase: 'mafia',
  round: 1,
  step: 1,
  revision: 5,
  actions: ['vote'],
  deadline: '2026-12-01T10:00:45.000Z',
  players: [{ ...mary, role: 'mafia' }, mark],
};
const table: MafiaSnapshot = {
  ...snapshot,
  mode: 'table',
  joined: false,
  isHost: true,
  me: null,
  actions: ['start', 'finish'],
};
const subscriptions = new Map<
  string,
  {
    event: Parameters<typeof realtimeClient.subscribe>[1];
    status?: Parameters<typeof realtimeClient.subscribe>[2];
  }
>();
let connection: Parameters<typeof realtimeClient.onStatusChange>[0];
let pinia: ReturnType<typeof createPinia>;
let wrapper: VueWrapper;

beforeEach(() => {
  i18n.global.locale.value = 'en';
  coreAdminSession.set({
    accessToken: 'access',
    refreshToken: 'refresh',
    accessExpiresAt: '',
    sessionExpiresAt: '',
    sessionId: 'session',
  });
  pinia = createPinia();
  const auth = useAdminAuthStore(pinia);
  auth.status = 'authenticated';
  auth.identity = {
    account: { id: 'account', personId: 'teacher' },
    roles: [],
    permissions: ['activity.use', 'activity.create', 'realtime.connect'],
    locale: 'en-US',
    timezone: 'UTC',
    sessionId: 'session',
  };
  vi.spyOn(workspaceApi, 'listOperations').mockResolvedValue({
    items: [],
    activeCount: 0,
    total: 0,
  });
  useOperationsCenter(pinia).setOrganizationId(org);
  vi.spyOn(realtimeClient, 'subscribe').mockImplementation((channel, event, status) => {
    subscriptions.set(channel, { event, status });
    return () => {
      subscriptions.delete(channel);
    };
  });
  vi.spyOn(realtimeClient, 'onStatusChange').mockImplementation((handler) => {
    connection = handler;
    handler('connected', org);
    return () => {};
  });
});

afterEach(() => {
  wrapper?.unmount();
  disposePinia(pinia);
  coreAdminSession.clear();
  vi.useRealTimers();
  vi.restoreAllMocks();
  subscriptions.clear();
  i18n.global.locale.value = initialLocale;
});

async function show(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/activities', name: 'universal-activities', component: { template: '<div />' } },
      { path: '/activities/mafia', name: 'activity-mafia', component: MafiaLobbyView },
      {
        path: '/activities/mafia/:gameId',
        name: 'activity-mafia-game',
        component: MafiaGameView,
        props: true,
      },
    ],
  });
  await router.push(path);
  wrapper = mount(RouterView, {
    attachTo: document.body,
    global: { plugins: [pinia, router, i18n] },
  });
  await flushPromises();
  return router;
}

function button(text: string): HTMLButtonElement {
  const match = Array.from(document.querySelectorAll('button')).find(
    (item) => item.textContent?.trim() === text,
  );
  if (!match) throw new Error(`Missing button ${text}`);
  return match;
}

function event(channel: string, eventType: string, payload: Record<string, unknown>) {
  const envelope: RealtimeEventEnvelope = {
    seq: 1,
    eventId: other,
    organizationId: org,
    channel,
    eventType,
    aggregateType: 'game',
    aggregateId: id,
    actorAccountId: null,
    actorPersonId: null,
    payload,
    targetPersonIds: null,
    createdAt: summary.createdAt,
  };
  subscriptions.get(channel)?.event(envelope);
}

async function openGame(state: MafiaSnapshot) {
  const request = vi.spyOn(coreAdminHttp, 'request').mockResolvedValue(state);
  const router = await show(`/activities/mafia/${id}`);
  subscriptions.get(`game:${id}`)?.status?.('subscribed');
  await flushPromises();
  expect(request).toHaveBeenCalledTimes(2);
  return { request, router };
}

it('creates a table game without a socket and rejects duplicate player names', async () => {
  useAdminAuthStore(pinia).identity!.permissions = ['activity.use', 'activity.create'];
  const request = vi
    .spyOn(coreAdminHttp, 'request')
    .mockResolvedValueOnce(page)
    .mockResolvedValue(table);
  const router = await show('/activities/mafia');
  expect(subscriptions.size).toBe(0);
  button(mafiaT('create')).click();
  await flushPromises();
  const dialog = wrapper.getComponent(MafiaLobbyView);
  const fields = dialog.findAllComponents({ name: 'AppInput' });
  await fields[0]!.setValue('  Game  ');
  await fields[1]!.setValue('Ann\nIvan\nMax\nann');
  expect(document.querySelector<HTMLButtonElement>('button[type=submit]')?.disabled).toBe(true);
  await fields[1]!.setValue('Ann\nIvan\nMax\nOlga');
  document.querySelector<HTMLButtonElement>('button[type=submit]')!.click();
  await flushPromises();
  expect(request).toHaveBeenNthCalledWith(
    2,
    '/activity/mafia/games',
    expect.objectContaining({
      method: 'POST',
      headers: { 'X-Platform-Organization': org },
      body: {
        title: 'Game',
        mode: 'table',
        names: ['Ann', 'Ivan', 'Max', 'Olga'],
        mafiaCount: 1,
        doctor: true,
        detective: true,
        commandId: expect.any(String),
      },
    }),
  );
  expect(router.currentRoute.value.name).toBe('activity-mafia-game');
  expect(wrapper.text()).toContain(mafiaT('start'));
});

it('refreshes available online lobbies only on the current organization signal', async () => {
  const request = vi
    .spyOn(coreAdminHttp, 'request')
    .mockResolvedValueOnce({ ...page, items: [] })
    .mockResolvedValueOnce(page);
  await show('/activities/mafia');
  expect(wrapper.text()).toContain(mafiaT('empty'));
  event(`org:${org}`, 'activity.mafia.lobbies.changed', {});
  await flushPromises();
  expect(request).toHaveBeenCalledTimes(2);
  expect(wrapper.text()).toContain(summary.title);
  expect(button(mafiaT('join')).disabled).toBe(false);
});

it('joins only with a live connection, then changes readiness and leaves', async () => {
  const request = vi
    .spyOn(coreAdminHttp, 'request')
    .mockResolvedValueOnce(page)
    .mockResolvedValue(snapshot);
  const router = await show('/activities/mafia');
  connection('disconnected', org);
  await flushPromises();
  expect(button(mafiaT('join')).disabled).toBe(true);
  request.mockResolvedValueOnce(page);
  connection('connected', org);
  await flushPromises();
  button(mafiaT('join')).click();
  await flushPromises();
  expect(request).toHaveBeenNthCalledWith(
    3,
    `${gamePath}/commands`,
    expect.objectContaining({
      body: { type: 'join', step: 0, commandId: expect.any(String) },
    }),
  );
  expect(router.currentRoute.value.params.gameId).toBe(id);
  expect(button(mafiaT('markReady')).disabled).toBe(true);
  subscriptions.get(`game:${id}`)?.status?.('subscribed');
  await flushPromises();
  request.mockResolvedValueOnce({
    ...snapshot,
    revision: 4,
    players: [{ ...mary, ready: true }, mark],
  });
  button(mafiaT('markReady')).click();
  await flushPromises();
  expect(button(mafiaT('cancelReady')).disabled).toBe(false);
  request.mockResolvedValueOnce({ left: true }).mockResolvedValueOnce(page);
  button(mafiaT('leave')).click();
  await flushPromises();
  expect(router.currentRoute.value.name).toBe('activity-mafia');
  expect(subscriptions.has(`game:${id}`)).toBe(false);
});

it('coalesces game updates, ignores old revisions and never displays hidden roles', async () => {
  const { request } = await openGame(snapshot);
  let release!: (value: MafiaSnapshot) => void;
  request
    .mockReturnValueOnce(
      new Promise((resolve) => {
        release = resolve;
      }),
    )
    .mockResolvedValue(night);
  event(`game:${id}`, 'game.updated', { gameId: id, revision: 4 });
  event(`game:${id}`, 'game.updated', { gameId: id, revision: 5 });
  expect(request).toHaveBeenCalledTimes(3);
  release({ ...snapshot, revision: 4 });
  await flushPromises();
  expect(request).toHaveBeenCalledTimes(4);
  expect(wrapper.text()).toContain(mafiaT('role_mafia'));
  expect(wrapper.text()).not.toContain(mafiaT('role_doctor'));
  expect(wrapper.text()).not.toContain(mafiaT('role_citizen'));
  event(`game:${id}`, 'game.updated', { gameId: id, revision: 4 });
  expect(request).toHaveBeenCalledTimes(4);
  connection('disconnected', org);
  connection('connected', org);
  await flushPromises();
  expect(request).toHaveBeenCalledTimes(5);
  expect(button(mafiaT('submitVote')).disabled).toBe(true);
});

it('retries the exact vote and rejects a stale GET after the command response', async () => {
  const { request } = await openGame(night);
  const dropdown = wrapper.getComponent(AppDropdown);
  expect(dropdown.props()).toMatchObject({ options: [{ value: other }, { value: 'skip' }] });
  await dropdown.setValue(other);
  request.mockRejectedValueOnce(new NetworkError());
  button(mafiaT('submitVote')).click();
  await flushPromises();
  const body = request.mock.calls[2]![1].body;
  expect(body).toEqual({ type: 'vote', targetId: other, step: 1, commandId: expect.any(String) });
  expect(button(mafiaT('submitVote')).disabled).toBe(true);
  let release!: (value: MafiaSnapshot) => void;
  request.mockReturnValueOnce(
    new Promise((resolve) => {
      release = resolve;
    }),
  );
  event(`game:${id}`, 'game.updated', { gameId: id, revision: 6 });
  request.mockResolvedValueOnce({
    ...night,
    revision: 7,
    votes: [{ voterId: player, targetId: other }],
  });
  expect(request).toHaveBeenCalledTimes(4);
  expect(button(mafiaT('retry')).disabled).toBe(false);
  button(mafiaT('retry')).click();
  await flushPromises();
  expect(request).toHaveBeenCalledTimes(5);
  expect(request.mock.calls[4]![1].body).toEqual(body);
  release({ ...night, revision: 6 });
  await flushPromises();
  expect(wrapper.text()).toContain(mafiaT('voted'));
});

it('submits a table move for the chosen seat and sends an explicit null for abstention', async () => {
  const doctor: MafiaSnapshot = {
    ...table,
    phase: 'doctor',
    step: 2,
    round: 1,
    actions: ['advance', 'finish', 'vote'],
    players: [
      { ...mary, role: 'doctor' },
      { ...mark, role: 'citizen' },
    ],
  };
  const { request } = await openGame(doctor);
  const fields = wrapper.findAllComponents(AppDropdown);
  expect(fields[1]!.props()).toMatchObject({
    options: [{ value: player }, { value: other }, { value: 'skip' }],
  });
  await fields[1]!.setValue('skip');
  request.mockResolvedValueOnce({
    ...doctor,
    revision: 4,
    votes: [{ voterId: player, targetId: null }],
  });
  button(mafiaT('submitVote')).click();
  await flushPromises();
  expect(request.mock.calls[2]![1].body).toEqual({
    type: 'vote',
    step: 2,
    voterId: player,
    targetId: null,
    commandId: expect.any(String),
  });
  expect(wrapper.text()).toContain(mafiaT('skip'));
});

it('refreshes a stale phase without applying a move to the next step', async () => {
  const { request } = await openGame(night);
  const next = { ...night, phase: 'doctor', step: 2, revision: 6, actions: [] };
  request
    .mockRejectedValueOnce(new ApiError(409, 'game_step_conflict', ''))
    .mockResolvedValue(next);
  await wrapper.getComponent(AppDropdown).setValue(other);
  button(mafiaT('submitVote')).click();
  await flushPromises();
  expect(request).toHaveBeenCalledTimes(4);
  expect(request.mock.calls[3]![0]).toBe(gamePath);
  expect(wrapper.text()).toContain(mafiaT('changed'));
  expect(wrapper.text()).toContain(mafiaT('phase_doctor'));
  expect(wrapper.findComponent(AppDropdown).exists()).toBe(false);
});

it('opens a rematch under its own game ID and releases the previous channel', async () => {
  const finished: MafiaSnapshot = {
    ...table,
    phase: 'finished',
    winner: 'citizens',
    actions: ['rematch'],
    step: 9,
  };
  const { request, router } = await openGame(finished);
  request.mockResolvedValue({ ...table, id: other, title: 'Rematch' });
  button(mafiaT('rematch')).click();
  await flushPromises();
  expect(request.mock.calls[2]![1].body).toMatchObject({ type: 'rematch', step: 9 });
  expect(router.currentRoute.value.params.gameId).toBe(other);
  expect(wrapper.text()).toContain('Rematch');
  expect(subscriptions.has(`game:${id}`)).toBe(false);
  expect(subscriptions.has(`game:${other}`)).toBe(true);
});

it('opens a cancelled game after the module is re-enabled without subscribing to its previous channel', async () => {
  const request = vi.spyOn(coreAdminHttp, 'request').mockResolvedValue({
    ...night,
    live: false,
    phase: 'finished',
    winner: 'cancelled',
    actions: [],
    deadline: null,
  });
  await show(`/activities/mafia/${id}`);
  expect(request).toHaveBeenCalledOnce();
  expect(subscriptions.has(`game:${id}`)).toBe(false);
  expect(wrapper.text()).toContain(mafiaT('winner_cancelled'));
  expect(wrapper.text()).not.toContain(mafiaT('disconnected'));
});

it('discards in-flight commands when the organization changes', async () => {
  const { request, router } = await openGame(table);
  let release!: (value: MafiaSnapshot) => void;
  request.mockReturnValueOnce(
    new Promise((resolve) => {
      release = resolve;
    }),
  );
  button(mafiaT('start')).click();
  await flushPromises();
  request.mockResolvedValueOnce({ ...snapshot, title: 'New organization' });
  useOperationsCenter(pinia).setOrganizationId(other);
  await flushPromises();
  release({ ...night, title: 'Stale command' });
  await flushPromises();
  expect(request.mock.calls[2]![1].signal?.aborted).toBe(true);
  expect(wrapper.text()).toContain('New organization');
  expect(wrapper.text()).not.toContain('Stale command');
  expect(router.currentRoute.value.params.gameId).toBe(id);
  expect(subscriptions.has(`org:${org}`)).toBe(false);
  subscriptions.get(`org:${other}`)?.status?.('revoked');
  await flushPromises();
  expect(wrapper.text()).not.toContain('Mary');
});

it('closes the creation form and clears the roster draft on module revocation', async () => {
  vi.spyOn(coreAdminHttp, 'request').mockResolvedValue(page);
  await show('/activities/mafia');
  button(mafiaT('create')).click();
  await flushPromises();
  const title = wrapper.getComponent(MafiaLobbyView).getComponent({ name: 'AppInput' });
  await title.setValue('Secret game');
  event(`org:${org}`, 'activity.modules.changed', { code: 'platform-mafia', enabled: false });
  await flushPromises();
  expect(document.querySelector('[role=dialog]')).toBeNull();
  expect(wrapper.text()).toContain(mafiaT('unavailable'));
  event(`org:${org}`, 'activity.modules.changed', { code: 'platform-mafia', enabled: true });
  await flushPromises();
  button(mafiaT('create')).click();
  await flushPromises();
  expect(document.querySelector<HTMLInputElement>('#mafia-title')?.value).toBe('');
});

it.each([403, 404])(
  'clears private data and stops the game subscription on HTTP %s',
  async (status) => {
    const { request } = await openGame(night);
    request.mockRejectedValueOnce(new ApiError(status, 'access_denied', ''));
    button(mafiaT('refresh')).click();
    await flushPromises();
    expect(wrapper.text()).not.toContain('Mary');
    expect(wrapper.text()).not.toContain(mafiaT('role'));
    expect(subscriptions.has(`game:${id}`)).toBe(false);
  },
);

it('clears secrets on revocation and rejects late responses after the organization changes', async () => {
  const { request } = await openGame(night);
  const old = subscriptions.get(`game:${id}`)!;
  let release!: (value: MafiaSnapshot) => void;
  request.mockReturnValueOnce(
    new Promise((resolve) => {
      release = resolve;
    }),
  );
  event(`game:${id}`, 'game.updated', { gameId: id, revision: 6 });
  old.status?.('revoked');
  await flushPromises();
  expect(wrapper.text()).not.toContain('Mary');
  request.mockResolvedValueOnce({ ...snapshot, title: 'Other game' });
  useOperationsCenter(pinia).setOrganizationId(other);
  await flushPromises();
  old.status?.('revoked');
  release({ ...night, title: 'Secret game', revision: 6 });
  await flushPromises();
  expect(wrapper.text()).toContain('Other game');
  expect(wrapper.text()).not.toContain('Secret game');
  expect(request.mock.calls[3]![1].headers).toEqual({ 'X-Platform-Organization': other });
  expect(request.mock.calls[2]![1].signal?.aborted).toBe(true);
});

it('clears secrets and resumes the lobby only when the module is enabled again', async () => {
  const { request } = await openGame(night);
  event(`org:${org}`, 'activity.modules.changed', { code: 'platform-mafia', enabled: false });
  await flushPromises();
  expect(wrapper.text()).not.toContain('Mary');
  expect(wrapper.text()).toContain(mafiaT('unavailable'));
  expect(subscriptions.has(`game:${id}`)).toBe(false);
  request.mockResolvedValueOnce(snapshot);
  event(`org:${org}`, 'activity.modules.changed', { code: 'platform-mafia', enabled: true });
  await flushPromises();
  expect(wrapper.text()).toContain(mafiaT('phase_lobby'));
});

it('uses a monotonic countdown with a single refresh at the phase deadline', async () => {
  vi.useFakeTimers({ toFake: ['performance', 'setInterval', 'clearInterval'] });
  const { request } = await openGame(night);
  await vi.advanceTimersByTimeAsync(44_000);
  expect(wrapper.text()).toContain('0:01');
  expect(request).toHaveBeenCalledTimes(2);
  await vi.advanceTimersByTimeAsync(1_000);
  expect(request).toHaveBeenCalledTimes(3);
  await vi.advanceTimersByTimeAsync(60_000);
  expect(request).toHaveBeenCalledTimes(3);
});

it('rejects malformed or unrelated snapshots before exposing the roster', async () => {
  const signal = new AbortController().signal;
  vi.spyOn(coreAdminHttp, 'request')
    .mockResolvedValueOnce({ ...snapshot, id: other })
    .mockResolvedValueOnce({ ...snapshot, players: [{ ...mary, role: 'unknown' }, mark] });
  await expect(mafiaApi.game(org, id, signal)).rejects.toBeInstanceOf(ApiResponseError);
  await expect(mafiaApi.game(org, id, signal)).rejects.toBeInstanceOf(ApiResponseError);
  await expect(mafiaApi.game(org, '../', signal)).rejects.toMatchObject({ status: 404 });
});
