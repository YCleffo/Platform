<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { MafiaAction, MafiaSnapshot } from './mafiaApi';
import { mafiaT } from './mafiaI18n';

const props = defineProps<{ game: MafiaSnapshot; disabled: boolean }>();
const emit = defineEmits<{ vote: [action: MafiaAction] }>();
const voterId = ref('');
const target = ref('');
const voters = computed(() =>
  props.game.players.filter(
    (player) =>
      player.alive &&
      (props.game.phase === 'vote' || player.role === props.game.phase) &&
      (props.game.isHost || player.id === props.game.me),
  ),
);
const voterOptions = computed(() =>
  voters.value.map((player) => ({ value: player.id, label: player.name })),
);
const choices = computed(() =>
  props.game.players.filter(
    (player) =>
      player.alive &&
      (props.game.phase === 'doctor' || player.id !== voterId.value) &&
      (props.game.phase !== 'mafia' || player.role !== 'mafia'),
  ),
);
const options = computed(() => [
  ...choices.value.map((player) => ({ value: player.id, label: player.name })),
  { value: 'skip', label: mafiaT('skip') },
]);
const targetLabel = computed(() => {
  const phase = props.game.phase;
  return mafiaT(
    phase === 'doctor' || phase === 'detective' || phase === 'mafia'
      ? `target_${phase}`
      : 'target_vote',
  );
});
const previous = computed(() => props.game.votes.find((vote) => vote.voterId === voterId.value));
const recorded = computed(() =>
  previous.value
    ? options.value.find((option) => option.value === (previous.value?.targetId ?? 'skip'))
    : null,
);
const canSubmit = computed(
  () =>
    !props.disabled &&
    !!voterId.value &&
    target.value !== recorded.value?.value &&
    options.value.some((option) => option.value === target.value),
);
watch(
  voters,
  (available) => {
    if (!available.some((player) => player.id === voterId.value))
      voterId.value = available[0]?.id ?? '';
  },
  { immediate: true },
);
watch(
  [voterId, () => recorded.value?.value],
  () => {
    target.value = recorded.value?.value ?? '';
  },
  { immediate: true },
);

function vote() {
  if (!canSubmit.value) return;
  emit('vote', {
    type: 'vote',
    ...(props.game.isHost ? { voterId: voterId.value } : {}),
    targetId: target.value === 'skip' ? null : target.value,
  });
}
</script>

<template>
  <AppPageSection :title="mafiaT(game.isHost ? 'moves' : 'ballot')">
    <AppDropdown
      v-if="game.isHost"
      v-model="voterId"
      :options="voterOptions"
      :label="mafiaT('voter')"
      :disabled="disabled"
      show-label
    />
    <AppDropdown
      v-model="target"
      :options="options"
      :label="targetLabel"
      :placeholder="targetLabel"
      :disabled="disabled"
      show-label
    />
    <p
      v-if="recorded"
      class="app-notice app-notice--success"
      role="status"
    >
      {{ mafiaT('voted') }} · {{ recorded.label }}
    </p>
    <template #footer>
      <AppButton
        :disabled="!canSubmit"
        @click="vote"
      >
        {{ mafiaT(recorded ? 'changeVote' : 'submitVote') }}
      </AppButton>
    </template>
  </AppPageSection>
</template>
