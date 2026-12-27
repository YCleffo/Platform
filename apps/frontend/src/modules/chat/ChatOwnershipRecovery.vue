<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { isUuid } from '@/shared/api/guards';
import { useToast } from '@/shared/composables/useToast';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { chatApi } from './chatApi';
import { chatT } from './chatI18n';

const props = defineProps<{ organizationId: string; personId: string }>();
const toast = useToast();
const open = ref(false);
const room = ref('');
const successor = ref('');
const pending = ref<{ room: string; successor: string; version: string } | null>(null);
const busy = ref(false);
const failed = ref(false);
const valid = computed(
  () =>
    isUuid(room.value.trim()) &&
    isUuid(successor.value.trim()) &&
    successor.value.trim().toLowerCase() !== props.personId.toLowerCase(),
);
let request: AbortController | null = null;

function reset() {
  request?.abort();
  request = null;
  pending.value = null;
  room.value = '';
  successor.value = '';
  failed.value = false;
  busy.value = false;
}
watch(
  open,
  (visible) => {
    if (!visible) reset();
  },
  { flush: 'sync' },
);
onBeforeUnmount(reset);

async function submit() {
  if (!open.value || busy.value || !valid.value) return;
  const controller = new AbortController();
  request = controller;
  busy.value = true;
  failed.value = false;
  try {
    const confirmed = pending.value;
    if (confirmed) {
      await chatApi.recoverOwnership(
        props.organizationId,
        confirmed.room,
        confirmed.successor,
        confirmed.version,
        controller.signal,
      );
      if (controller.signal.aborted) return;
      toast.show(chatT('recoveryDone'), 'success');
      open.value = false;
      return;
    }
    const id = room.value.trim().toLowerCase();
    const target = successor.value.trim().toLowerCase();
    const result = await chatApi.recoveryVersion(props.organizationId, id, controller.signal);
    if (controller.signal.aborted) return;
    if (!result.ownershipRecoveryVersion) {
      failed.value = true;
      return;
    }
    pending.value = { room: id, successor: target, version: result.ownershipRecoveryVersion };
  } catch {
    if (controller.signal.aborted) return;
    pending.value = null;
    failed.value = true;
  } finally {
    if (request === controller) {
      busy.value = false;
      request = null;
    }
  }
}
</script>

<template>
  <AppButton
    variant="secondary"
    size="s"
    @click="open = true"
  >
    {{ chatT('recoverRoom') }}
  </AppButton>
  <AppConfirmDialog
    v-model="open"
    :title="chatT(pending ? 'confirmTransfer' : 'recoverRoom')"
    :description="chatT(pending ? 'recoveryEffect' : 'recoveryScope')"
    :confirm-label="chatT(pending ? 'transferOwner' : 'reviewRecovery')"
    :confirm-disabled="!valid"
    :action-error="failed ? chatT('recoveryFailed') : null"
    :busy="busy"
    :danger="!!pending"
    @confirm="submit"
  >
    <div
      v-if="pending"
      class="app-field-stack"
    >
      <p>{{ chatT('recoveryRoomId') }} · {{ pending.room }}</p>
      <p>{{ chatT('recoveryMemberId') }} · {{ pending.successor }}</p>
    </div>
    <form
      v-else
      class="app-field-stack"
      @submit.prevent="submit"
    >
      <AppInput
        id="ownership-room"
        v-model="room"
        :label="chatT('recoveryRoomId')"
        required
        :disabled="busy"
        autocomplete="off"
      />
      <AppInput
        id="ownership-successor"
        v-model="successor"
        :label="chatT('recoveryMemberId')"
        required
        :disabled="busy"
        autocomplete="off"
      />
    </form>
  </AppConfirmDialog>
</template>
