<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { formatClockDuration } from '@/shared/formatting/duration';
import { formatNumber } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import MafiaBallot from './MafiaBallot.vue';
import { mafiaT } from './mafiaI18n';
import { useMafiaSession } from './useMafiaSession';

const props = defineProps<{ gameId: string }>();
const { locale } = i18n.global;
const {
  organizationId,
  game,
  loading,
  reading,
  online,
  busy,
  disabled,
  error,
  errorKind,
  commandError,
  uncertain,
  act,
  retry,
  load,
} = useMafiaSession(() => props.gameId);
const me = computed(() => game.value?.players.find((player) => player.id === game.value?.me));
const confirming = ref(false);
const disconnected = computed(() => game.value?.mode === 'online' && !online.value);
const secondsLeft = ref<number | null>(null);
const blocked = computed(() => disabled.value || disconnected.value || secondsLeft.value === 0);
const phaseLabel = computed(() =>
  game.value?.winner
    ? mafiaT(`winner_${game.value.winner}`)
    : mafiaT(`phase_${game.value?.phase ?? 'lobby'}`),
);
const phaseDuration = computed(() => {
  const snapshot = game.value;
  if (!snapshot) return 0;
  if (snapshot.phase === 'discussion') return snapshot.settings.discussionSeconds;
  if (snapshot.phase === 'vote') return snapshot.settings.voteSeconds;
  if (snapshot.phase === 'dawn' || snapshot.phase === 'result') return 8;
  return snapshot.settings.nightSeconds;
});
const names = computed(
  () => new Map(game.value?.players.map((player) => [player.id, player.name])),
);
const outcome = computed(() => {
  const eliminated = game.value?.eliminatedId;
  const name = eliminated ? names.value.get(eliminated) : null;
  return name ? mafiaT('eliminated', { name }) : mafiaT('nobody');
});
const votes = computed(
  () =>
    game.value?.votes.map((vote) => ({
      label: names.value.get(vote.voterId) ?? '',
      value: vote.targetId ? names.value.get(vote.targetId) : mafiaT('skip'),
    })) ?? [],
);
const checks = computed(
  () =>
    game.value?.checks.map((check) => ({
      label: mafiaT('round', { number: formatNumber(check.round, locale.value) }),
      value: `${names.value.get(check.playerId)} · ${mafiaT(check.mafia ? 'mafia' : 'innocent')}`,
    })) ?? [],
);
const canFinish = computed(() => game.value?.actions.includes('finish') ?? false);
const hostAction = computed(() =>
  game.value?.actions.find((type) => type === 'start' || type === 'advance' || type === 'rematch'),
);
const lobbyMessage = computed(() => {
  if (!game.value?.isHost) return mafiaT('waiting');
  return mafiaT(game.value.actions.includes('start') ? 'allReady' : 'waitPlayers');
});
watch(
  canFinish,
  (enabled) => {
    if (!enabled) confirming.value = false;
  },
  { flush: 'sync' },
);

let expired: string | null = null;
watch(
  game,
  (snapshot, _, onCleanup) => {
    const deadline = snapshot?.deadline;
    if (!deadline) {
      secondsLeft.value = null;
      expired = null;
      return;
    }
    const end = performance.now() + Date.parse(deadline) - Date.parse(snapshot.serverTime);
    const tick = () => {
      secondsLeft.value = Math.max(0, Math.ceil((end - performance.now()) / 1000));
      if (secondsLeft.value > 0) return;
      clearInterval(timer);
      if (expired !== deadline) {
        expired = deadline;
        load();
      }
    };
    const timer = setInterval(tick, 250);
    tick();
    onCleanup(() => clearInterval(timer));
  },
  { immediate: true },
);

function finish() {
  confirming.value = false;
  if (!blocked.value) void act({ type: 'finish' });
}
</script>

<template>
  <AppEntityPage
    :title="game?.title ?? mafiaT('title')"
    :back-to="{ name: 'activity-mafia' }"
    :back-label="mafiaT('games')"
    :loading="loading"
    :error="error"
    :error-kind="errorKind"
    :empty="!organizationId ? i18n.global.t('workspace.noOrganization') : null"
    width="wide"
    @retry="load()"
  >
    <template
      v-if="game"
      #meta
    >
      <AppBadge>{{ mafiaT(game.mode) }}</AppBadge>
      <span v-if="game.hostName">{{ mafiaT('hostName', { name: game.hostName }) }}</span>
      <span v-if="game.round">
        {{ mafiaT('round', { number: formatNumber(game.round, locale) }) }}
      </span>
    </template>
    <template
      v-if="game"
      #actions
    >
      <AppButton
        variant="secondary"
        :loading="reading"
        :disabled="busy || uncertain"
        @click="load()"
      >
        {{ mafiaT('refresh') }}
      </AppButton>
      <AppButton
        v-if="canFinish"
        variant="ghost"
        :disabled="blocked"
        @click="confirming = true"
      >
        {{ mafiaT('finish') }}
      </AppButton>
    </template>
    <template v-if="game">
      <p
        v-if="disconnected"
        class="app-notice app-notice--warning"
        role="status"
      >
        {{ mafiaT('disconnected') }}
      </p>
      <AppErrorState
        v-if="commandError"
        :message="commandError"
        :retry="uncertain"
        :retry-label="mafiaT('retry')"
        inline
        @retry="retry"
      />
      <div class="mafia-board">
        <div class="mafia-board__play">
          <AppPageSection :title="phaseLabel">
            <template
              v-if="secondsLeft !== null"
              #actions
            >
              <span
                role="timer"
                :aria-label="mafiaT('timeLeft')"
              >
                {{ formatClockDuration(secondsLeft) }}
              </span>
            </template>
            <AppProgress
              v-if="secondsLeft !== null"
              :value="secondsLeft"
              :max="phaseDuration"
              :label="mafiaT('timeLeft')"
              :variant="secondsLeft <= 5 ? 'warning' : 'accent'"
            />
            <div
              class="mafia-board__info"
              aria-live="polite"
            >
              <template v-if="game.phase === 'lobby'">
                <p v-if="game.mode === 'online'">{{ lobbyMessage }}</p>
                <div class="mafia-board__roles">
                  <AppBadge>
                    {{ mafiaT('role_mafia') }} ·
                    {{ formatNumber(game.settings.mafiaCount, locale) }}
                  </AppBadge>
                  <AppBadge v-if="game.settings.doctor">{{ mafiaT('doctor') }}</AppBadge>
                  <AppBadge v-if="game.settings.detective">{{ mafiaT('detective') }}</AppBadge>
                </div>
              </template>
              <template v-else-if="game.phase !== 'finished'">
                <template v-if="me?.role">
                  <div>
                    {{ mafiaT('role') }}
                    <AppBadge variant="primary">{{ mafiaT(`role_${me.role}`) }}</AppBadge>
                  </div>
                  <p>{{ mafiaT(me.alive ? `hint_${me.role}` : 'observer') }}</p>
                </template>
                <p v-if="game.mode === 'table' && game.round === 1 && game.phase === 'mafia'">
                  {{ mafiaT('announce') }}
                </p>
                <p v-if="game.phase === 'dawn' || game.phase === 'result'">{{ outcome }}</p>
                <p v-else-if="game.phase === 'discussion'">{{ mafiaT('discussion') }}</p>
                <p v-else-if="me?.alive && !game.actions.includes('vote')">{{ mafiaT('quiet') }}</p>
                <p v-if="secondsLeft === 0">{{ mafiaT('updating') }}</p>
              </template>
              <p v-else-if="game.winner !== 'cancelled' && game.eliminatedId">{{ outcome }}</p>
            </div>
            <template
              v-if="hostAction || game.actions.includes('ready') || game.newGameId"
              #footer
            >
              <AppButton
                v-if="hostAction"
                :disabled="blocked"
                @click="act({ type: hostAction })"
              >
                {{ mafiaT(hostAction) }}
              </AppButton>
              <AppButton
                v-if="game.actions.includes('ready')"
                :disabled="blocked"
                @click="act({ type: 'ready', ready: !me?.ready })"
              >
                {{ mafiaT(me?.ready ? 'cancelReady' : 'markReady') }}
              </AppButton>
              <AppButton
                v-if="game.actions.includes('leave')"
                variant="secondary"
                :disabled="blocked"
                @click="act({ type: 'leave' })"
              >
                {{ mafiaT('leave') }}
              </AppButton>
              <AppButton
                v-if="game.newGameId"
                :to="{ name: 'activity-mafia-game', params: { gameId: game.newGameId } }"
              >
                {{ mafiaT('nextGame') }}
              </AppButton>
            </template>
          </AppPageSection>
          <MafiaBallot
            v-if="game.actions.includes('vote')"
            :key="game.step"
            :game="game"
            :disabled="blocked"
            @vote="act"
          />
          <AppPageSection
            v-if="game.isHost && ['mafia', 'doctor', 'detective', 'vote'].includes(game.phase)"
            :title="mafiaT('votes')"
          >
            <AppMetadataList
              v-if="votes.length"
              :items="votes"
            />
            <p v-else>{{ mafiaT('noVotes') }}</p>
          </AppPageSection>
          <AppPageSection
            v-if="checks.length"
            :title="mafiaT('checks')"
          >
            <AppMetadataList :items="checks" />
          </AppPageSection>
        </div>
        <AppPageSection :title="mafiaT('roster')">
          <template #actions>
            <AppBadge>{{ formatNumber(game.playerCount, locale) }}</AppBadge>
          </template>
          <ul class="mafia-board__players">
            <AppCard
              v-for="player in game.players"
              :key="player.id"
              as="li"
              padding="compact"
              :heading="player.name"
              heading-as="p"
            >
              <template #meta>
                <AppBadge
                  v-if="player.id === game.me"
                  variant="primary"
                >
                  {{ mafiaT('self') }}
                </AppBadge>
                <AppBadge
                  v-if="game.phase === 'lobby' && game.mode === 'online'"
                  :variant="player.ready ? 'success' : 'neutral'"
                >
                  {{ mafiaT(player.ready ? 'ready' : 'notReady') }}
                </AppBadge>
                <AppBadge v-if="player.role">{{ mafiaT(`role_${player.role}`) }}</AppBadge>
                <AppBadge
                  v-if="!player.alive"
                  variant="danger"
                >
                  {{ mafiaT('eliminatedBadge') }}
                </AppBadge>
              </template>
            </AppCard>
          </ul>
        </AppPageSection>
      </div>
    </template>
    <template #overlays>
      <AppConfirmDialog
        v-if="canFinish"
        v-model="confirming"
        :title="mafiaT('confirmFinish')"
        :description="mafiaT('finishHint')"
        :confirm-label="mafiaT('finish')"
        :confirm-disabled="blocked"
        danger
        @confirm="finish"
      />
    </template>
  </AppEntityPage>
</template>

<style scoped>
.mafia-board,
.mafia-board__play,
.mafia-board__players,
.mafia-board__info {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
  align-content: start;
  min-width: 0;
  overflow-wrap: anywhere;
}
.mafia-board {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 24rem), 1fr));
  align-items: start;
}
.mafia-board__players {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
  gap: var(--space-8);
  list-style: none;
  padding: 0;
  margin: 0;
}
.mafia-board__info {
  gap: var(--space-8);
}
.mafia-board__roles {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
