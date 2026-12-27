<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useNotifications } from '@/modules/notifications/useNotifications';
import { formatClockDuration } from '@/shared/formatting/duration';
import { personLabel } from '@/shared/formatting/person';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppAvatar from '@/shared/ui/surfaces/AppAvatar.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import { chatT } from '../chatI18n';
import { useCalls } from './useCalls';
import CallMedia from './CallMedia.vue';
import CallGrid from './CallGrid.vue';
import CallDebugPanel from './CallDebugPanel.vue';
import CallDevices from './CallDevices.vue';
import type { CallSource, MediaIssue } from './MediaProvider';

const calls = useCalls();
const notifications = useNotifications();
const dialog = ref<'debug' | 'devices' | 'end'>();
const call = computed(() => calls.visible);
const personId = computed(() => calls.scope?.personId ?? '');
const caller = computed(() =>
  call.value?.participants.find((member) => member.personId === call.value?.initiatorId),
);
const title = computed(() => {
  if (!calls.current) return chatT('callIncoming');
  if (calls.current.state === 'ringing') return chatT('callOutgoing');
  return chatT(calls.current.kind === 'video' ? 'callVideo' : 'callAudio');
});
const name = computed(() => {
  const participant =
    calls.current && !call.value?.group
      ? call.value?.participants.find((member) => member.personId !== personId.value)
      : caller.value;
  return personLabel(participant?.name);
});
const roomName = computed(() =>
  call.value?.group ? call.value.roomTitle || chatT('callGroup') : '',
);
const status = computed(() => {
  if (calls.media?.status === 'reconnecting') return chatT('callReconnecting');
  if (calls.media?.status !== 'connected') return chatT('callConnecting');
  return chatT(call.value?.state === 'ringing' ? 'callRinging' : 'callConnected');
});
const issueLabels = {
  permission: 'callPermission',
  busy: 'callDeviceBusy',
  unavailable: 'callDeviceFailure',
  unsupported: 'callDeviceUnsupported',
  connection: 'callFailure',
} as const satisfies Record<MediaIssue, string>;
const issue = computed(() => (calls.media?.issue ? chatT(issueLabels[calls.media.issue]) : ''));
const audioTracks = computed(
  () =>
    calls.media?.tracks.filter(
      (track) =>
        !track.local &&
        !track.muted &&
        (track.source === 'microphone' || track.source === 'screen_share_audio') &&
        call.value?.participants.some(
          (person) => person.mediaId === track.participant && person.status === 'joined',
        ),
    ) ?? [],
);
function sending(source: CallSource) {
  return !!calls.media?.tracks.some(
    (track) => track.local && !track.muted && track.source === source,
  );
}
const controlsDisabled = computed(
  () => calls.mediaBusy || calls.busy || calls.media?.status !== 'connected',
);
const hangupLabel = computed(() =>
  chatT(
    call.value?.state === 'ringing' ? 'callCancel' : call.value?.group ? 'callLeave' : 'callHangup',
  ),
);
const duration = ref('');
watch(
  () => calls.current?.connectedAt,
  (connected, _, cleanup) => {
    duration.value = '';
    if (!connected) return;
    const start = Date.parse(connected);
    const tick = () => {
      duration.value = formatClockDuration((Date.now() - start) / 1000);
    };
    tick();
    const timer = setInterval(tick, 1000);
    cleanup(() => clearInterval(timer));
  },
  { immediate: true },
);

watch(
  () => call.value?.id,
  () => {
    calls.minimized = false;
    dialog.value = undefined;
  },
);
watch(
  () => (calls.current ? undefined : calls.incoming?.id),
  (id, _, cleanup) => {
    const invite = calls.incoming;
    const scope = calls.scope;
    if (!invite || !id || !scope) return;
    const expire = setTimeout(
      () => calls.expire(id),
      Math.max(0, Date.parse(invite.ringUntil) - Date.now()),
    );
    let sound: ReturnType<typeof setInterval> | undefined;
    if (!invite.muted) {
      const ring = () => {
        if (!calls.busy && !calls.minimized)
          notifications.ringCall(scope.organizationId, scope.personId);
      };
      ring();
      sound = setInterval(ring, 3000);
    }
    cleanup(() => {
      clearInterval(sound);
      clearTimeout(expire);
    });
  },
  { immediate: true },
);

function dismiss() {
  if (calls.current) calls.minimized = true;
  else if (!calls.busy) void calls.respond('decline');
}

function leave() {
  if (calls.current) void calls.respond('leave');
}

onMounted(() => window.addEventListener('pagehide', leave));
onUnmounted(() => window.removeEventListener('pagehide', leave));
</script>

<template>
  <template v-if="call">
    <CallMedia
      v-for="track in audioTracks"
      :key="track.id"
      :track="track"
      :label="chatT(track.source === 'microphone' ? 'callMicrophone' : 'callScreenAudio')"
    />
    <AppDialog
      :model-value="!calls.minimized"
      :title="title"
      :size="calls.current ? 'l' : 'm'"
      :close-on-backdrop="false"
      :close-on-escape="!calls.busy || !!calls.current"
      @update:model-value="dismiss"
    >
      <template
        v-if="calls.current"
        #header-actions
      >
        <AppButton
          icon="settings"
          variant="ghost"
          :label="chatT('callDevices')"
          :disabled="!calls.provider"
          data-testid="call-devices"
          @click="dialog = 'devices'"
        />
        <AppButton
          icon="info"
          variant="ghost"
          :label="chatT('callDebug')"
          :disabled="!calls.provider"
          data-testid="call-debug"
          @click="dialog = 'debug'"
        />
        <AppButton
          icon="minimize"
          variant="ghost"
          :label="chatT('callMinimize')"
          data-testid="call-minimize"
          @click="calls.minimized = true"
        />
      </template>
      <div
        v-if="!calls.current"
        class="call-invite"
        data-testid="call-incoming"
      >
        <AppAvatar
          :name="caller?.name"
          size="l"
        />
        <strong>{{ name }}</strong>
        <span v-if="roomName">{{ roomName }}</span>
        <span>{{ chatT(call.kind === 'video' ? 'callVideo' : 'callAudio') }}</span>
      </div>
      <div
        v-else
        class="call-body"
        data-testid="call-active"
        :data-media-status="calls.media?.status"
      >
        <div class="call-summary">
          <strong>{{ roomName || name }}</strong>
          <span
            role="status"
            data-testid="call-status"
          >
            {{ status }}
          </span>
          <span v-if="duration">{{ duration }}</span>
        </div>
        <AppErrorState
          v-if="issue"
          :message="issue"
          inline
        />
        <AppButton
          v-if="calls.media?.playbackBlocked"
          icon="volume"
          :label="chatT('callAllowPlayback')"
          show-label
          @click="calls.enablePlayback()"
        />
        <CallGrid
          :call="call"
          :person-id="personId"
          :media="calls.media"
        />
      </div>
      <template #footer>
        <template v-if="!calls.current">
          <AppButton
            icon="call-end"
            :label="chatT('callDecline')"
            show-label
            variant="danger"
            :disabled="calls.busy"
            data-testid="call-decline"
            @click="calls.respond('decline')"
          />
          <AppButton
            :icon="call.kind === 'video' ? 'video-camera' : 'phone'"
            :label="chatT('callAccept')"
            show-label
            :loading="calls.busy"
            data-testid="call-accept"
            @click="calls.join(call)"
          />
        </template>
        <template v-else>
          <AppButton
            :icon="sending('microphone') ? 'microphone' : 'volume-off'"
            :label="chatT(sending('microphone') ? 'callMicrophoneOff' : 'callMicrophoneOn')"
            variant="soft"
            :aria-pressed="sending('microphone')"
            :disabled="controlsDisabled"
            data-testid="call-microphone"
            @click="calls.toggle('microphone')"
          />
          <AppButton
            v-if="calls.canUse('video')"
            :icon="sending('camera') ? 'video-camera' : 'video-camera-off'"
            :label="chatT(sending('camera') ? 'callCameraOff' : 'callCameraOn')"
            variant="soft"
            :aria-pressed="sending('camera')"
            :disabled="controlsDisabled"
            data-testid="call-camera"
            @click="calls.toggle('camera')"
          />
          <AppButton
            icon="screen-share"
            :label="
              chatT(
                !calls.media?.screenSupported
                  ? 'callScreenUnsupported'
                  : sending('screen_share')
                    ? 'callStopShare'
                    : 'callShare',
              )
            "
            variant="soft"
            :aria-pressed="sending('screen_share')"
            :disabled="controlsDisabled || !calls.media?.screenSupported"
            data-testid="call-screen"
            @click="calls.toggle('screen_share')"
          />
          <AppButton
            v-if="call.group && call.state === 'active' && call.canEnd"
            variant="secondary"
            data-testid="call-end-all"
            @click="dialog = 'end'"
          >
            {{ chatT('callEndAll') }}
          </AppButton>
          <AppButton
            icon="call-end"
            :label="hangupLabel"
            variant="danger"
            show-label
            data-testid="call-hangup"
            @click="leave"
          />
        </template>
      </template>
    </AppDialog>
    <CallDevices
      v-if="dialog === 'devices' && calls.current"
      @close="dialog = undefined"
    />
    <CallDebugPanel
      v-if="dialog === 'debug' && calls.current && calls.provider"
      :call="calls.current"
      :provider="calls.provider"
      @close="dialog = undefined"
    />
    <AppConfirmDialog
      :model-value="dialog === 'end' && !!calls.current"
      :title="chatT('callEndAll')"
      :description="roomName"
      :confirm-label="chatT('callEndAll')"
      danger
      @update:model-value="dialog = undefined"
      @confirm="
        dialog = undefined;
        calls.respond('end');
      "
    />
    <Teleport to="body">
      <AppCard
        v-if="calls.minimized && calls.current"
        padding="compact"
        class="call-mini"
        data-testid="call-mini"
      >
        <span>{{ roomName || name }} · {{ duration || status }}</span>
        <AppButton
          icon="phone"
          :label="chatT('callRestore')"
          data-testid="call-restore"
          @click="calls.minimized = false"
        />
        <AppButton
          icon="call-end"
          :label="hangupLabel"
          variant="danger"
          @click="leave"
        />
      </AppCard>
    </Teleport>
  </template>
</template>

<style scoped>
.call-invite,
.call-body {
  display: grid;
  gap: var(--space-12);
  min-width: 0;
  overflow-wrap: anywhere;
}

.call-invite {
  justify-items: center;
  text-align: center;
  padding-block: var(--space-16);
  color: var(--text-2);
}

.call-invite strong {
  font-size: var(--type-h2-size);
  font-weight: var(--type-h2-weight);
  line-height: var(--type-h2-line);
  color: var(--text-1);
}

.call-summary,
.call-mini {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  flex-wrap: wrap;
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}

.call-summary strong {
  flex: 1;
  min-width: min(100%, 8rem);
  color: var(--text-1);
}

.call-mini {
  position: fixed;
  inset-inline-start: var(--space-16);
  bottom: max(var(--space-16), env(safe-area-inset-bottom));
  z-index: 45;
  max-width: calc(100vw - 2 * var(--space-16));
  box-shadow: var(--shadow-popover);
}

.call-mini span {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
