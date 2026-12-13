<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaController } from '@/shared/media/mediaController';
import { formatClockDuration } from '@/shared/formatting/duration';

const props = withDefaults(
  defineProps<{
    maxDurationSeconds?: number;
    size?: number;
  }>(),
  {
    maxDurationSeconds: 60,
    size: 240,
  },
);

const emit = defineEmits<{
  (
    e: 'record-complete',
    payload: { blob: Blob; durationSeconds: number; mimeType: string; previewUrl: string },
  ): void;
  (e: 'cancel'): void;
}>();

const { t } = useI18n();

const videoPreviewRef = ref<HTMLVideoElement | null>(null);
const videoReviewRef = ref<HTMLVideoElement | null>(null);

const isRecording = ref(false);
const isPreviewing = ref(false);
const isPlayingReview = ref(false);
const recordingSeconds = ref(0);
const timerId = ref<number | null>(null);
const recordedBlob = ref<Blob | null>(null);
const previewUrl = ref<string | null>(null);
const errorMessage = ref<string | null>(null);

let mediaRecorder: MediaRecorder | null = null;
const streamInstance = shallowRef<MediaStream | null>(null);
let chunks: Blob[] = [];
let disposed = false;
let cancelled = false;

// Circular Progress Ring
const radius = computed(() => props.size / 2 - 4);
const circumference = computed(() => 2 * Math.PI * radius.value);
const strokeDashoffset = computed(() => {
  const ratio = Math.min(1, recordingSeconds.value / props.maxDurationSeconds);
  return circumference.value * (1 - ratio);
});

function getSupportedVideoMimeType(): string {
  const types = [
    'video/webm;codecs=vp9,opus',
    'video/webm;codecs=vp8,opus',
    'video/webm',
    'video/mp4;codecs=avc1,mp4a.40.2',
    'video/mp4',
  ];
  for (const type of types) {
    if (typeof MediaRecorder !== 'undefined' && MediaRecorder.isTypeSupported(type)) {
      return type;
    }
  }
  return '';
}

function cleanupStream(): void {
  if (streamInstance.value) {
    for (const track of streamInstance.value.getTracks()) {
      track.stop();
    }
    streamInstance.value = null;
  }
  if (timerId.value) {
    window.clearInterval(timerId.value);
    timerId.value = null;
  }
}

async function initCamera(): Promise<void> {
  errorMessage.value = null;
  if (!navigator.mediaDevices?.getUserMedia) {
    errorMessage.value = t('media.cameraUnavailable');
    return;
  }

  try {
    const stream = await navigator.mediaDevices.getUserMedia({
      video: {
        width: { ideal: 480 },
        height: { ideal: 480 },
        aspectRatio: { ideal: 1 },
        facingMode: 'user',
      },
      audio: true,
    });
    if (disposed || cancelled) {
      for (const track of stream.getTracks()) track.stop();
      return;
    }
    streamInstance.value = stream;
    if (videoPreviewRef.value) {
      videoPreviewRef.value.srcObject = stream;
      void videoPreviewRef.value.play();
    }
  } catch {
    if (!disposed) errorMessage.value = t('media.cameraUnavailable');
    cleanupStream();
  }
}

function startRecording(): void {
  if (!streamInstance.value) return;
  mediaController.notifyRecordingStart();
  errorMessage.value = null;
  recordedBlob.value = null;
  previewUrl.value = null;
  chunks = [];
  recordingSeconds.value = 0;

  try {
    const mimeType = getSupportedVideoMimeType();
    const options = mimeType ? { mimeType } : undefined;
    mediaRecorder = new MediaRecorder(streamInstance.value, options);

    mediaRecorder.ondataavailable = (e) => {
      if (e.data && e.data.size > 0) {
        chunks.push(e.data);
      }
    };

    mediaRecorder.onstop = () => {
      if (disposed || cancelled) return;
      isRecording.value = false;
      if (!chunks.length) {
        errorMessage.value = t('media.emptyRecording');
        return;
      }
      cleanupStream();
      const type = mediaRecorder?.mimeType || 'video/webm';
      const blob = new Blob(chunks, { type });
      recordedBlob.value = blob;
      previewUrl.value = mediaController.trackObjectUrl(URL.createObjectURL(blob));
      isPreviewing.value = true;
    };

    mediaRecorder.start(250);
    isRecording.value = true;

    timerId.value = window.setInterval(() => {
      recordingSeconds.value++;
      if (recordingSeconds.value >= props.maxDurationSeconds) {
        stopRecording();
      }
    }, 1000);
  } catch {
    errorMessage.value = t('media.cameraUnavailable');
    cleanupStream();
  }
}

function stopRecording(): void {
  if (mediaRecorder && mediaRecorder.state !== 'inactive') {
    mediaRecorder.stop();
  }
  if (timerId.value) {
    window.clearInterval(timerId.value);
    timerId.value = null;
  }
}

function retake(): void {
  if (previewUrl.value) {
    mediaController.revokeObjectUrl(previewUrl.value);
    previewUrl.value = null;
  }
  recordedBlob.value = null;
  isPreviewing.value = false;
  isPlayingReview.value = false;
  recordingSeconds.value = 0;
  cancelled = false;
  void initCamera();
}

function send(): void {
  if (!recordedBlob.value || !previewUrl.value) return;
  emit('record-complete', {
    blob: recordedBlob.value,
    durationSeconds: Math.max(1, recordingSeconds.value),
    mimeType: recordedBlob.value.type,
    previewUrl: previewUrl.value,
  });
}

function cancel(): void {
  cancelled = true;
  if (mediaRecorder && mediaRecorder.state !== 'inactive') {
    mediaRecorder.onstop = null;
    mediaRecorder.stop();
  }
  cleanupStream();
  if (previewUrl.value) {
    mediaController.revokeObjectUrl(previewUrl.value);
    previewUrl.value = null;
  }
  emit('cancel');
}

function toggleReviewPlayback(): void {
  const el = videoReviewRef.value;
  if (!el) return;
  if (isPlayingReview.value) {
    el.pause();
  } else {
    void el.play();
  }
}

onMounted(() => {
  void initCamera();
});

onBeforeUnmount(() => {
  disposed = true;
  cancelled = true;
  if (mediaRecorder && mediaRecorder.state !== 'inactive') {
    mediaRecorder.onstop = null;
    mediaRecorder.stop();
  }
  cleanupStream();
  if (previewUrl.value) {
    mediaController.revokeObjectUrl(previewUrl.value);
    previewUrl.value = null;
  }
});
</script>

<template>
  <div class="app-video-note-recorder">
    <!-- Camera/Preview circular bubble -->
    <div
      class="app-video-note-recorder__bubble"
      :style="{ inlineSize: `min(100%, ${size}px)` }"
    >
      <!-- Circular Progress Ring while recording -->
      <svg
        v-if="isRecording"
        class="app-video-note-recorder__ring"
        :viewBox="`0 0 ${size} ${size}`"
        width="100%"
        height="100%"
      >
        <circle
          class="app-video-note-recorder__ring-bg"
          :cx="size / 2"
          :cy="size / 2"
          :r="radius"
          stroke-width="4"
        />
        <circle
          class="app-video-note-recorder__ring-progress"
          :cx="size / 2"
          :cy="size / 2"
          :r="radius"
          stroke-width="4"
          :stroke-dasharray="circumference"
          :stroke-dashoffset="strokeDashoffset"
        />
      </svg>

      <!-- Live Camera Stream -->
      <video
        v-show="!isPreviewing"
        ref="videoPreviewRef"
        playsinline
        muted
        class="app-video-note-recorder__video app-video-note-recorder__video--live"
      />

      <!-- Recorded Review Playback -->
      <video
        v-if="isPreviewing && previewUrl"
        ref="videoReviewRef"
        :src="previewUrl"
        playsinline
        loop
        class="app-video-note-recorder__video"
        @play="isPlayingReview = true"
        @pause="isPlayingReview = false"
        @click="toggleReviewPlayback"
      />

      <!-- Overlay recording timer badge -->
      <div
        v-if="isRecording"
        class="app-video-note-recorder__timer-badge"
      >
        <span class="app-video-note-recorder__dot" />
        {{ formatClockDuration(recordingSeconds) }}
      </div>

      <!-- Play toggle overlay for review -->
      <button
        v-tooltip="true"
        v-if="isPreviewing && !isPlayingReview"
        type="button"
        class="app-video-note-recorder__review-play"
        :aria-label="t('media.play')"
        @click="toggleReviewPlayback"
      >
        <AppIcon
          name="play"
          size="var(--icon-xl)"
        />
      </button>

      <!-- Error message inside bubble -->
      <div
        v-if="errorMessage"
        class="app-video-note-recorder__error"
        role="alert"
      >
        <p>{{ errorMessage }}</p>
      </div>
    </div>

    <!-- Recorder Actions Bar -->
    <div class="app-video-note-recorder__actions">
      <!-- State 1: Idle (Camera ready, waiting to record) -->
      <template v-if="!isRecording && !isPreviewing">
        <button
          v-tooltip="true"
          type="button"
          class="app-video-note-recorder__btn app-video-note-recorder__btn--cancel"
          :aria-label="t('media.cancel')"
          @click="cancel"
        >
          <AppIcon
            name="close"
            size="var(--icon-m)"
          />
        </button>
        <button
          v-tooltip="true"
          type="button"
          class="app-video-note-recorder__btn app-video-note-recorder__btn--record"
          :aria-label="t('media.recordVideoNote')"
          :disabled="!streamInstance"
          @click="startRecording"
        >
          <AppIcon
            name="record"
            size="var(--icon-xl)"
          />
        </button>
      </template>

      <!-- State 2: Actively Recording -->
      <template v-else-if="isRecording">
        <button
          v-tooltip="true"
          type="button"
          class="app-video-note-recorder__btn app-video-note-recorder__btn--cancel"
          :aria-label="t('media.cancel')"
          @click="cancel"
        >
          <AppIcon
            name="close"
            size="var(--icon-m)"
          />
        </button>
        <button
          v-tooltip="true"
          type="button"
          class="app-video-note-recorder__btn app-video-note-recorder__btn--stop"
          :aria-label="t('media.stop')"
          @click="stopRecording"
        >
          <AppIcon
            name="stop"
            size="var(--icon-l)"
          />
        </button>
      </template>

      <!-- State 3: Review Preview (Send or Retake) -->
      <template v-else-if="isPreviewing">
        <button
          v-tooltip="true"
          type="button"
          class="app-video-note-recorder__btn app-video-note-recorder__btn--retake"
          :aria-label="t('media.retake')"
          @click="retake"
        >
          <AppIcon
            name="restart"
            size="var(--icon-control)"
          />
        </button>
        <button
          v-tooltip="true"
          type="button"
          class="app-video-note-recorder__btn app-video-note-recorder__btn--send"
          :aria-label="t('media.send')"
          @click="send"
        >
          <AppIcon
            name="send"
            size="var(--icon-control)"
          />
        </button>
        <button
          v-tooltip="true"
          type="button"
          class="app-video-note-recorder__btn app-video-note-recorder__btn--cancel"
          :aria-label="t('media.cancel')"
          @click="cancel"
        >
          <AppIcon
            name="close"
            size="var(--icon-m)"
          />
        </button>
      </template>
    </div>
  </div>
</template>

<style scoped>
.app-video-note-recorder {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-16);
  padding: var(--space-16);
  background-color: var(--overlay-surface);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-m);
  box-shadow: var(--shadow-soft);
  max-width: 320px;
  margin: 0 auto;
}

.app-video-note-recorder__bubble {
  position: relative;
  aspect-ratio: 1;
  border-radius: var(--radius-circle);
  overflow: hidden;
  background-color: var(--media-stage);
  box-shadow: 0 0 0 var(--control-stroke-strong) var(--border);
  flex-shrink: 0;
}

.app-video-note-recorder__ring {
  position: absolute;
  top: 0;
  left: 0;
  z-index: 5;
  pointer-events: none;
  transform: rotate(-90deg);
}

.app-video-note-recorder__ring-bg {
  fill: none;
  stroke: var(--border-strong);
}

.app-video-note-recorder__ring-progress {
  fill: none;
  stroke: var(--accent);
  stroke-linecap: round;
  transition:
    stroke-dashoffset var(--motion-control-duration) var(--motion-linear),
    var(--theme-transition);
}

.app-video-note-recorder__video {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
  cursor: pointer;
}

.app-video-note-recorder__video--live {
  transform: scaleX(-1);
}

.app-video-note-recorder__timer-badge {
  position: absolute;
  bottom: var(--space-12);
  left: 50%;
  transform: translateX(-50%);
  display: flex;
  align-items: center;
  gap: var(--space-6);
  background: var(--media-control-scrim);
  color: var(--media-control-text);
  padding: var(--space-4) var(--space-10);
  border-radius: var(--radius-badge-pill);
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  z-index: 4;
  backdrop-filter: blur(calc(4px * var(--ui-backdrop-blur-scale)));
  -webkit-backdrop-filter: blur(calc(4px * var(--ui-backdrop-blur-scale)));
}

.app-video-note-recorder__dot {
  width: var(--space-8);
  height: var(--space-8);
  border-radius: var(--radius-circle);
  background-color: var(--danger);
  animation: app-vn-pulse var(--motion-caret-duration) infinite alternate;
}

@keyframes app-vn-pulse {
  from {
    opacity: 0.4;
  }
  to {
    opacity: 1;
  }
}

.app-video-note-recorder__review-play {
  position: absolute;
  top: 50%;
  left: 50%;
  transform: translate(-50%, -50%);
  width: max(var(--action-touch-min), var(--control-size-l));
  height: max(var(--action-touch-min), var(--control-size-l));
  border-radius: var(--radius-circle);
  border: none;
  background: var(--media-control-scrim);
  color: var(--media-control-text);
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  z-index: 4;
}

.app-video-note-recorder__error {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--space-20);
  text-align: center;
  color: var(--danger);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  background: var(--media-control-scrim-strong);
  z-index: 6;
}

.app-video-note-recorder__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: var(--space-16);
  width: 100%;
}

.app-video-note-recorder__btn {
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-circle);
  border: none;
  cursor: pointer;
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  transition:
    transform var(--motion-fast-duration) var(--motion-ease),
    var(--theme-transition);
}

.app-video-note-recorder__btn:hover {
  transform: scale(1.08);
}

.app-video-note-recorder__btn:active {
  transform: scale(0.95);
}

.app-video-note-recorder__btn--cancel {
  width: max(var(--action-touch-min), var(--control-size-m));
  height: max(var(--action-touch-min), var(--control-size-m));
  background: var(--surface-2);
  color: var(--text-2);
}

.app-video-note-recorder__btn--record {
  width: max(var(--action-touch-min), var(--control-size-l));
  height: max(var(--action-touch-min), var(--control-size-l));
  background: transparent;
  color: var(--danger-text);
  border: var(--control-stroke) solid var(--danger);
}

.app-video-note-recorder__btn--stop {
  width: max(var(--action-touch-min), var(--control-size-l));
  height: max(var(--action-touch-min), var(--control-size-l));
  background: var(--danger-solid);
  color: var(--on-danger);
}

.app-video-note-recorder__btn--retake {
  width: var(--control-size-m);
  height: var(--control-size-m);
  background: var(--surface-hover);
  color: var(--text-1);
  font-size: var(--type-h2-size);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
}

.app-video-note-recorder__btn--send {
  width: max(var(--action-touch-min), var(--control-size-l));
  height: max(var(--action-touch-min), var(--control-size-l));
  background: var(--accent);
  color: var(--on-accent);
  font-size: var(--type-h1-size);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
}
</style>
