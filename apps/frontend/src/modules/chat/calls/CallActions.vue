<script setup lang="ts">
import { computed } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import type { ChatRoomSummary } from '../chatApi';
import { chatT } from '../chatI18n';
import { useCalls } from './useCalls';

const props = defineProps<{
  room: Pick<ChatRoomSummary, 'id' | 'memberCount'>;
  organizationId: string;
  personId: string;
}>();
const calls = useCalls();
const available = computed(
  () =>
    calls.enabled &&
    calls.scope?.organizationId === props.organizationId &&
    calls.scope.personId === props.personId,
);
const call = computed(() => calls.items.find((item) => item.roomId === props.room.id));
const ongoing = computed(() => call.value?.id === calls.current?.id && !!calls.current);
const canJoin = computed(
  () =>
    call.value?.myStatus === 'invited' ||
    (call.value?.group && call.value.state === 'active' && call.value.myStatus !== 'joined'),
);
</script>

<template>
  <template v-if="available">
    <AppButton
      v-if="ongoing"
      icon="phone"
      :label="chatT('callRestore')"
      size="s"
      data-testid="call-restore-room"
      @click="calls.minimized = false"
    />
    <AppButton
      v-else-if="call"
      :icon="call.kind === 'video' ? 'video-camera' : 'phone'"
      :label="chatT(canJoin ? 'callJoin' : 'callBusy')"
      :disabled="!canJoin || calls.busy || !!calls.current"
      size="s"
      data-testid="call-join-room"
      @click="calls.join(call)"
    />
    <template v-else-if="room.memberCount > 1">
      <AppButton
        v-if="calls.canUse('audio')"
        icon="phone"
        :label="chatT('callAudio')"
        size="s"
        variant="ghost"
        :disabled="calls.busy || !!calls.current"
        data-testid="call-audio"
        @click="calls.start(room.id, 'audio')"
      />
      <AppButton
        v-if="calls.canUse('video')"
        icon="video-camera"
        :label="chatT('callVideo')"
        size="s"
        variant="ghost"
        :disabled="calls.busy || !!calls.current"
        data-testid="call-video"
        @click="calls.start(room.id, 'video')"
      />
    </template>
  </template>
</template>
