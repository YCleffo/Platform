import { computed, ref, shallowRef, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError, RequestAbortedError, SupersededOperationError } from '@/shared/api/errors';
import {
  useOrganizationMutation,
  useResourceRouteActive,
} from '@/shared/composables/useOrganizationResource';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useActivityWorkspace } from '../activityAccess';
import {
  mafiaApi,
  type MafiaAction,
  type MafiaCommand,
  type MafiaCreation,
  type MafiaPage,
  type MafiaSnapshot,
  type MafiaSummary,
} from './mafiaApi';
import { mafiaError, mafiaT } from './mafiaI18n';

type Request =
  | { kind: 'create'; body: MafiaCreation & { commandId: string } }
  | { kind: 'command'; id: string; body: MafiaCommand };

function isAccessFailure(error: unknown): boolean {
  return error instanceof ApiError && (error.status === 403 || error.status === 404);
}

export function useMafiaSession(gameId?: () => string) {
  const router = useRouter();
  const auth = useAdminAuthStore();
  const { organizationId, personId, canUse, canCreate, context } = useActivityWorkspace();
  const canConnect = computed(() => auth.can('realtime.connect'));
  const active = useResourceRouteActive();
  const scope = shallowRef<AbortController | null>(null);
  const data = shallowRef<MafiaPage | MafiaSnapshot | null>(null);
  const page = computed(() => (data.value && 'items' in data.value ? data.value : null));
  const game = computed(() => (data.value && 'revision' in data.value ? data.value : null));
  const offset = ref(0);
  const connected = ref(false);
  const subscribed = ref(false);
  const reading = ref(false);
  const readError = shallowRef<unknown>(null);
  const pending = shallowRef<Request | null>(null);
  const mutation = useOrganizationMutation(() => organizationId.value, scope);
  const { busy, uncertain } = mutation;
  const failure = computed(() => context.error.value ?? readError.value);
  const errorKind = computed(() =>
    !canUse.value ? 'access-denied' : resolvePageErrorKind(failure.value),
  );
  const error = computed(() => (failure.value ? mafiaError(failure.value) : null));
  const commandError = computed(() =>
    uncertain.value
      ? mafiaT('uncertain')
      : mutation.error.value
        ? mafiaError(mutation.error.value)
        : null,
  );
  const loading = computed(() => context.loading.value || (reading.value && !data.value));
  const disabled = computed(() => busy.value || uncertain.value || !!readError.value);
  const online = computed(
    () => connected.value && (!gameId || subscribed.value || game.value?.live === false),
  );
  let queuedRevision = 0;
  let stopGame: (() => void) | undefined;

  function clear(error: unknown = null) {
    scope.value?.abort();
    scope.value = null;
    stopGame?.();
    stopGame = undefined;
    queuedRevision = 0;
    subscribed.value = false;
    reading.value = false;
    pending.value = null;
    readError.value = error;
    data.value = null;
  }

  function accept(snapshot: MafiaSnapshot) {
    const previous = game.value;
    if (
      previous &&
      (snapshot.revision < previous.revision ||
        (snapshot.revision === previous.revision && snapshot.serverTime < previous.serverTime))
    )
      return;
    data.value = snapshot;
    readError.value = null;
    if (!snapshot.live) {
      stopGame?.();
      stopGame = undefined;
      subscribed.value = false;
    } else if (scope.value && canConnect.value && !stopGame) {
      subscribeGame(snapshot.id, scope.value);
    }
  }

  // Keep the latest notification received while an HTTP snapshot is in flight.
  async function refresh(revision = Number.MAX_SAFE_INTEGER): Promise<void> {
    const signal = scope.value?.signal;
    if (!signal || revision <= (game.value?.revision ?? 0)) return;
    if (reading.value) {
      queuedRevision = Math.max(queuedRevision, revision);
      return;
    }
    reading.value = true;
    const org = organizationId.value;
    const id = gameId?.();
    try {
      const result =
        id === undefined
          ? await mafiaApi.list(org, offset.value, signal)
          : await mafiaApi.game(org, id, signal);
      if (signal.aborted) return;
      if ('revision' in result) accept(result);
      else {
        data.value = result;
        readError.value = null;
      }
    } catch (error) {
      if (
        signal.aborted ||
        error instanceof RequestAbortedError ||
        error instanceof SupersededOperationError
      )
        return;
      if (isAccessFailure(error)) clear(error);
      else readError.value = error;
    } finally {
      if (!signal.aborted) {
        reading.value = false;
        const next = queuedRevision;
        queuedRevision = 0;
        if (next) void refresh(next);
      }
    }
  }

  function start() {
    clear();
    const controller = new AbortController();
    scope.value = controller;
    void refresh();
  }

  function subscribeGame(id: string, controller: AbortController) {
    const org = organizationId.value;
    stopGame = realtimeClient.subscribe(
      `game:${id}`,
      (event) => {
        if (
          controller.signal.aborted ||
          event.organizationId !== org ||
          event.eventType !== 'game.updated' ||
          event.payload.gameId !== id
        )
          return;
        const revision = event.payload.revision;
        if (typeof revision === 'number' && Number.isSafeInteger(revision)) void refresh(revision);
      },
      (status) => {
        if (controller.signal.aborted) return;
        if (status === 'revoked') clear(new ApiError(403, 'access_denied', ''));
        else {
          subscribed.value = true;
          void refresh();
        }
      },
    );
  }

  watch(
    [
      organizationId,
      personId,
      canUse,
      canCreate,
      canConnect,
      coreAdminSessionEpoch,
      active,
      () => gameId?.(),
    ],
    (_, __, onCleanup) => {
      const org = organizationId.value;
      connected.value = false;
      offset.value = 0;
      if (!org || !canUse.value || !active() || !coreAdminSession.accessToken()) {
        clear();
        return;
      }
      start();
      if (!canConnect.value) {
        onCleanup(() => clear());
        return;
      }
      let disposed = false;
      let initialized = false;
      const stopStatus = realtimeClient.onStatusChange((status, organization) => {
        if (disposed) return;
        const next = status === 'connected' && organization === org;
        if (!next) subscribed.value = false;
        if (initialized && next && !connected.value) void refresh();
        connected.value = next;
        initialized = true;
      });
      const stopOrg = realtimeClient.subscribe(
        `org:${org}`,
        (event) => {
          if (disposed || event.organizationId !== org) return;
          if (!gameId && event.eventType === 'activity.mafia.lobbies.changed') {
            load();
            return;
          }
          if (
            event.eventType !== 'activity.modules.changed' ||
            event.payload.code !== 'platform-mafia'
          )
            return;
          if (event.payload.enabled === false) clear(new ApiError(404, 'module_unavailable', ''));
          else if (event.payload.enabled === true) load();
        },
        (status) => {
          if (!disposed && status === 'revoked') clear(new ApiError(403, 'access_denied', ''));
        },
      );
      onCleanup(() => {
        disposed = true;
        stopStatus();
        stopOrg();
        clear();
      });
    },
    { immediate: true, flush: 'sync' },
  );

  function load(nextOffset = offset.value) {
    if (!organizationId.value) return context.refresh();
    if (!active() || !canUse.value || !coreAdminSession.accessToken()) return;
    if (offset.value !== nextOffset || !scope.value) {
      if (busy.value || uncertain.value) return;
      offset.value = nextOffset;
      start();
    } else void refresh();
  }

  async function send(request: Request) {
    const org = organizationId.value;
    const signal = scope.value?.signal;
    if (!signal || busy.value || uncertain.value) return;
    pending.value = request;
    await mutation.run(
      () =>
        request.kind === 'create'
          ? mafiaApi.create(org, request.body, signal)
          : mafiaApi.command(org, request.id, request.body, signal),
      async (result) => {
        if ('left' in result) {
          clear();
          await router.replace({ name: 'activity-mafia' });
        } else if (result.id === game.value?.id) accept(result);
        else {
          await router.push({ name: 'activity-mafia-game', params: { gameId: result.id } });
        }
      },
    );
    if (signal.aborted) return;
    if (!uncertain.value) pending.value = null;
    const error = mutation.error.value;
    if (isAccessFailure(error)) clear(error);
    else if (error instanceof ApiError && error.status === 409) void refresh();
  }

  function create(input: MafiaCreation) {
    if (!page.value?.canCreate || !canCreate.value || (input.mode === 'online' && !online.value))
      return;
    return send({ kind: 'create', body: { ...input, commandId: crypto.randomUUID() } });
  }

  function join(item: MafiaSummary) {
    if (
      !online.value ||
      item.joined ||
      item.isHost ||
      item.mode !== 'online' ||
      item.phase !== 'lobby' ||
      item.playerCount >= 25
    )
      return;
    return send({
      kind: 'command',
      id: item.id,
      body: { type: 'join', step: item.step, commandId: crypto.randomUUID() },
    });
  }

  function act(action: MafiaAction) {
    const snapshot = game.value;
    if (!snapshot?.actions.includes(action.type) || (snapshot.mode === 'online' && !online.value))
      return;
    return send({
      kind: 'command',
      id: snapshot.id,
      body: { ...action, step: snapshot.step, commandId: crypto.randomUUID() },
    });
  }

  function retry() {
    if (!uncertain.value || !pending.value) return;
    mutation.uncertain.value = false;
    return send(pending.value);
  }

  return {
    organizationId,
    canCreate,
    canConnect,
    page,
    game,
    scope,
    offset,
    loading,
    reading,
    online,
    busy,
    uncertain,
    disabled,
    errorKind,
    error,
    commandError,
    load,
    create,
    join,
    act,
    retry,
  };
}
