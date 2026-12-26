<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import type { MafiaCreation } from './mafiaApi';
import { mafiaT } from './mafiaI18n';

const props = defineProps<{
  canConnect: boolean;
  online: boolean;
  busy: boolean;
  uncertain: boolean;
  error: string | null;
}>();
const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{ create: [input: MafiaCreation]; retry: [] }>();
const mode = ref(props.canConnect ? 'online' : 'table');
const title = ref('');
const input = ref('');
const doctor = ref(true);
const detective = ref(true);
const mafiaCount = ref(1);
const nightSeconds = ref(45);
const discussionSeconds = ref(90);
const voteSeconds = ref(45);
const locked = computed(() => props.busy || props.uncertain);
const modes = computed(() => [
  {
    value: 'online',
    label: mafiaT('online'),
    description: mafiaT(props.canConnect ? 'onlineHint' : 'onlineUnavailable'),
    disabled: !props.canConnect,
  },
  { value: 'table', label: mafiaT('table'), description: mafiaT('tableHint') },
]);
const names = computed(() =>
  input.value
    .split(/\r?\n/)
    .map((name) => name.trim().normalize('NFC'))
    .filter(Boolean),
);
const validNames = computed(
  () =>
    names.value.length >= 4 &&
    names.value.length <= 25 &&
    names.value.every((name) => [...name].length <= 60) &&
    new Set(names.value.map((name) => name.toLowerCase())).size === names.value.length,
);
const maxMafia = computed(() => Math.max(1, Math.floor((names.value.length - 1) / 2)));
watch(maxMafia, (max) => {
  mafiaCount.value = Math.min(max, mafiaCount.value);
});
const valid = computed(
  () =>
    !!title.value.trim() &&
    (mode.value === 'online'
      ? props.online
      : validNames.value && mafiaCount.value >= 1 && mafiaCount.value <= maxMafia.value),
);

function submit() {
  if (props.uncertain) {
    emit('retry');
    return;
  }
  if (!valid.value || props.busy) return;
  const name = title.value.trim();
  if (mode.value === 'table') {
    emit('create', {
      title: name,
      mode: 'table',
      names: names.value,
      mafiaCount: mafiaCount.value,
      doctor: doctor.value,
      detective: detective.value,
    });
  } else {
    emit('create', {
      title: name,
      mode: 'online',
      nightSeconds: nightSeconds.value,
      discussionSeconds: discussionSeconds.value,
      voteSeconds: voteSeconds.value,
    });
  }
}
</script>

<template>
  <AppFormDialog
    v-model="open"
    :title="mafiaT('create')"
    :submit-label="mafiaT(uncertain ? 'retry' : 'create')"
    :submitting="busy"
    :submit-disabled="!uncertain && !valid"
    :action-error="error"
    :confirm-close="!!title || !!input"
    @submit="submit"
  >
    <AppInput
      id="mafia-title"
      v-model="title"
      :label="mafiaT('name')"
      :maxlength="120"
      :disabled="locked"
      required
      autofocus
    />
    <AppRadioGroup
      v-model="mode"
      name="mafia-mode"
      :label="mafiaT('mode')"
      :options="modes"
      :disabled="locked"
      variant="cards"
    />
    <template v-if="mode === 'table'">
      <AppInput
        id="mafia-names"
        v-model="input"
        :label="mafiaT('names')"
        :hint="mafiaT('namesHint')"
        :error="input && !validNames ? mafiaT('namesInvalid') : undefined"
        :maxlength="1525"
        :disabled="locked"
        :rows="5"
        multiline
        required
      />
      <AppInput
        id="mafia-count"
        v-model.number="mafiaCount"
        :label="mafiaT('mafiaCount')"
        type="number"
        :min="1"
        :max="maxMafia"
        :disabled="locked"
        required
        stepper
      />
      <AppCheckbox
        id="mafia-doctor"
        v-model="doctor"
        :label="mafiaT('doctor')"
        :disabled="locked"
      />
      <AppCheckbox
        id="mafia-detective"
        v-model="detective"
        :label="mafiaT('detective')"
        :disabled="locked"
      />
    </template>
    <template v-else>
      <p
        v-if="!online"
        class="app-notice app-notice--warning"
        role="status"
      >
        {{ mafiaT('disconnected') }}
      </p>
      <AppDisclosure
        :label="mafiaT('timers')"
        :disabled="locked"
      >
        <AppInput
          id="mafia-night"
          v-model.number="nightSeconds"
          :label="mafiaT('nightSeconds')"
          type="number"
          :min="10"
          :max="120"
          :disabled="locked"
          required
          stepper
        />
        <AppInput
          id="mafia-discussion"
          v-model.number="discussionSeconds"
          :label="mafiaT('discussionSeconds')"
          type="number"
          :min="15"
          :max="300"
          :disabled="locked"
          required
          stepper
        />
        <AppInput
          id="mafia-vote"
          v-model.number="voteSeconds"
          :label="mafiaT('voteSeconds')"
          type="number"
          :min="10"
          :max="120"
          :disabled="locked"
          required
          stepper
        />
      </AppDisclosure>
    </template>
  </AppFormDialog>
</template>
