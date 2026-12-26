<script setup lang="ts">
import { useTemplateRef, watch } from 'vue';
import type { CallTrack } from './MediaProvider';

const props = defineProps<{ track: CallTrack; label: string }>();
const element = useTemplateRef<HTMLMediaElement>('element');
watch(
  [element, () => props.track.attach],
  ([target], _, onCleanup) => {
    if (!target) return;
    const track = props.track;
    track.attach(target);
    onCleanup(() => {
      track.detach(target);
      target.srcObject = null;
    });
  },
  { flush: 'post' },
);
</script>

<template>
  <audio
    v-if="track.source === 'microphone' || track.source === 'screen_share_audio'"
    ref="element"
    :data-call-source="track.source"
    :aria-label="label"
    autoplay
    hidden
  />
  <video
    v-else
    ref="element"
    :data-call-source="track.source"
    :data-call-local="track.local"
    :class="{ 'call-camera-self': track.local && track.source === 'camera' }"
    :aria-label="label"
    autoplay
    muted
    playsinline
  />
</template>

<style scoped>
video {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: contain;
  background: var(--media-stage);
}

.call-camera-self {
  transform: scaleX(-1);
}
</style>
