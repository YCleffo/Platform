<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaController } from '@/shared/media/mediaController';
import AudioWaveform from './AudioWaveform.vue';

const props = withDefaults(
  defineProps<{
    maxDurationSeconds?: number;
    autoStart?: boolean;
  }>(),
  {
    maxDurationSeconds: 300, // 5 minutes max
    autoStart: false,
  },
);

const emit = defineEmits<{
  (e: 'record-complete', payload: { blob: Blob; durationSeconds: number; mimeType: string }): void;
  (e: 'cancel'): void;
}>();

const { t } = useI18n();

const isRecording = ref(false);
const isPaused = ref(false);
const recordingSeconds = ref(0);
const timerId = ref<number | null>(null);
const recordedBlob = ref<Blob | null>(null);
const previewUrl = ref<string | null>(null);
const errorMessage = ref<string | null>(null);

let mediaRecorder: MediaRecorder | null = null;
let streamInstance: MediaStream | null = null;
let chunks: Blob[] = [];
let disposed = false;
let cancelled = false;
let requesting = false;

function getSupportedMimeType(): string {
  const types = [
    'audio/webm;codecs=opus',
    'audio/webm',
    'audio/ogg;codecs=opus',
    'audio/ogg',
    'audio/mp4',
    'audio/aac',
  ];
  for (const type of types) {
    if (typeof MediaRecorder !== 'undefined' && MediaRecorder.isTypeSupported(type)) {
      return type;
    }
  }
  return '';
}

function cleanupStream(): void {
  if (streamInstance) {
    for (const track of streamInstance.getTracks()) {
      track.stop();
    }
    streamInstance = null;
  }
  if (timerId.value) {
    window.clearInterval(timerId.value);
    timerId.value = null;
  }
}

async function startRecording(): Promise<void> {
  if (requesting || isRecording.value) return;
  cancelled = false;
  mediaController.notifyRecordingStart();
  errorMessage.value = null;
  recordedBlob.value = null;
  previewUrl.value = null;
  chunks = [];
  recordingSeconds.value = 0;

  if (!navigator.mediaDevices?.getUserMedia) {
    errorMessage.value = t('media.micUnavailable');
    return;
  }

  try {
    requesting = true;
    const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    if (disposed || cancelled) {
      for (const track of stream.getTracks()) track.stop();
      return;
    }
    streamInstance = stream;
    const mimeType = getSupportedMimeType();
    const options = mimeType ? { mimeType } : undefined;
    mediaRecorder = new MediaRecorder(stream, options);

    mediaRecorder.ondataavailable = (e) => {
      if (e.data && e.data.size > 0) {
        chunks.push(e.data);
      }
    };

    mediaRecorder.onstop = () => {
      cleanupStream();
      if (disposed || cancelled) return;
      isRecording.value = false;
      isPaused.value = false;
      if (!chunks.length) {
        errorMessage.value = t('media.emptyRecording');
        return;
      }
      const type = mediaRecorder?.mimeType || 'audio/webm';
      const blob = new Blob(chunks, { type });
      recordedBlob.value = blob;
      previewUrl.value = mediaController.trackObjectUrl(URL.createObjectURL(blob));
    };

    mediaRecorder.start(250);
    isRecording.value = true;
    isPaused.value = false;

    timerId.value = window.setInterval(() => {
      if (!isPaused.value) {
        recordingSeconds.value++;
        if (recordingSeconds.value >= props.maxDurationSeconds) {
          stopRecording();
        }
      }
    }, 1000);
  } catch {
    if (!disposed) errorMessage.value = t('media.micUnavailable');
    cleanupStream();
  } finally {
    requesting = false;
  }
}

function pauseRecording(): void {
  if (mediaRecorder && mediaRecorder.state === 'recording') {
    mediaRecorder.pause();
    isPaused.value = true;
  }
}

function resumeRecording(): void {
  if (mediaRecorder && mediaRecorder.state === 'paused') {
    mediaRecorder.resume();
    isPaused.value = false;
  }
}

function stopRecording(): void {
  if (mediaRecorder && mediaRecorder.state !== 'inactive') {
    mediaRecorder.stop();
  }
}

function cancelRecording(): void {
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
  recordedBlob.value = null;
  isRecording.value = false;
  isPaused.value = false;
  recordingSeconds.value = 0;
  emit('cancel');
}

function handleSend(): void {
  if (!recordedBlob.value) return;
  const mime = recordedBlob.value.type || 'audio/webm';
  emit('record-complete', {
    blob: recordedBlob.value,
    durationSeconds: Math.max(1, recordingSeconds.value),
    mimeType: mime,
  });
  if (previewUrl.value) {
    mediaController.revokeObjectUrl(previewUrl.value);
    previewUrl.value = null;
  }
  recordedBlob.value = null;
  recordingSeconds.value = 0;
}

const formattedTime = computed(() => {
  const m = Math.floor(recordingSeconds.value / 60);
  const s = recordingSeconds.value % 60;
  return `${m}:${s < 10 ? '0' : ''}${s}`;
});

onMounted(() => {
  if (props.autoStart) void startRecording();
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
  <div class="app-audio-recorder">
    <!-- Initial Idle State -->
    <button
      v-tooltip="true"
      v-if="!isRecording && !recordedBlob"
      type="button"
      class="app-audio-recorder__btn app-audio-recorder__btn--start"
      :aria-label="t('media.record')"
      @click="startRecording"
    >
      <AppIcon
        name="microphone"
        size="var(--icon-m)"
      />
    </button>

    <!-- Active Recording State -->
    <div
      v-else-if="isRecording"
      class="app-audio-recorder__active"
    >
      <div
        class="app-audio-recorder__pulse"
        :class="{ 'app-audio-recorder__pulse--paused': isPaused }"
      />
      <span class="app-audio-recorder__timer">{{ formattedTime }}</span>

      <div class="app-audio-recorder__waveform-wrapper">
        <AudioWaveform
          :progress="1"
          :bar-count="24"
          :interactive="false"
        />
      </div>

      <button
        v-tooltip="true"
        v-if="!isPaused"
        type="button"
        class="app-audio-recorder__control-btn"
        :aria-label="t('media.pause')"
        @click="pauseRecording"
      >
        <AppIcon
          name="pause"
          size="var(--icon-s)"
        />
      </button>

      <button
        v-tooltip="true"
        v-else
        type="button"
        class="app-audio-recorder__control-btn"
        :aria-label="t('media.play')"
        @click="resumeRecording"
      >
        <AppIcon
          name="play"
          size="var(--icon-s)"
        />
      </button>

      <button
        v-tooltip="true"
        type="button"
        class="app-audio-recorder__control-btn app-audio-recorder__control-btn--stop"
        :aria-label="t('media.stop')"
        @click="stopRecording"
      >
        <AppIcon
          name="stop"
          size="var(--icon-s)"
        />
      </button>

      <button
        v-tooltip="true"
        type="button"
        class="app-audio-recorder__control-btn app-audio-recorder__control-btn--cancel"
        :aria-label="t('media.cancel')"
        @click="cancelRecording"
      >
        <AppIcon
          name="close"
          size="var(--icon-s)"
        />
      </button>
    </div>

    <!-- Review / Preview State Before Send -->
    <div
      v-else-if="recordedBlob"
      class="app-audio-recorder__preview"
    >
      <audio
        v-if="previewUrl"
        :src="previewUrl"
        controls
        class="app-audio-recorder__audio-preview"
      />
      <div class="app-audio-recorder__actions">
        <AppIconButton
          :label="t('media.discard')"
          @click="cancelRecording"
        >
          <AppIcon
            name="trash"
            size="var(--icon-control)"
          />
        </AppIconButton>
        <AppButton
          icon="send"
          :label="t('media.send')"
          variant="primary"
          @click="handleSend"
        />
      </div>
    </div>

    <!-- Error State -->
    <div
      v-if="errorMessage"
      class="app-audio-recorder__error"
      role="alert"
    >
      {{ errorMessage }}
    </div>
  </div>
</template>

<style scoped>
.app-audio-recorder {
  display: flex;
  flex-wrap: wrap;
  min-inline-size: 0;
  align-items: center;
}

.app-audio-recorder__btn {
  display: flex;
  align-items: center;
  justify-content: center;
  width: max(var(--action-touch-min), var(--control-size-m));
  height: max(var(--action-touch-min), var(--control-size-m));
  border-radius: var(--radius-circle);
  border: none;
  background-color: var(--surface-2);
  color: var(--text-1);
  cursor: pointer;
  transition:
    var(--theme-transition),
    transform var(--motion-fast-duration) var(--motion-ease);
}

.app-audio-recorder__btn:hover {
  background-color: var(--accent);
  color: var(--on-accent);
  transform: scale(1.05);
}

.app-audio-recorder__active {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  background: var(--card);
  border: var(--control-stroke) solid var(--accent);
  border-radius: var(--radius-card-m);
  padding: var(--space-6) var(--space-12);
  box-shadow: var(--shadow-soft);
}

.app-audio-recorder__pulse {
  width: var(--space-10);
  height: var(--space-10);
  border-radius: var(--radius-circle);
  background-color: var(--danger-text);
  animation: pulse var(--motion-spinner-duration) var(--motion-linear) infinite alternate;
}

.app-audio-recorder__pulse--paused {
  background-color: var(--warning);
  animation: none;
}

@keyframes pulse {
  from {
    opacity: 0.4;
    transform: scale(0.85);
  }
  to {
    opacity: 1;
    transform: scale(1.15);
  }
}

.app-audio-recorder__timer {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  font-family: var(--font-mono);
  color: var(--text-1);
  min-inline-size: 5ch;
}

.app-audio-recorder__waveform-wrapper {
  width: calc(2 * var(--control-size-m));
}

.app-audio-recorder__control-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  width: var(--control-size-s);
  height: var(--control-size-s);
  border-radius: var(--radius-circle);
  border: none;
  background: var(--surface-2);
  color: var(--text-1);
  cursor: pointer;
  transition: var(--theme-transition);
}

.app-audio-recorder__control-btn:hover {
  background: var(--surface-hover);
}

.app-audio-recorder__control-btn--stop:hover {
  background: var(--danger-solid);
  color: var(--on-danger);
}

.app-audio-recorder__control-btn--cancel:hover {
  background: var(--danger-soft);
  color: var(--danger-text);
}

.app-audio-recorder__preview {
  display: flex;
  min-inline-size: 0;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  background: var(--card);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-m);
  padding: var(--space-6) var(--space-12);
}

.app-audio-recorder__audio-preview {
  height: var(--control-size-s);
  flex: 1 1 calc(4 * var(--control-size-l));
  min-inline-size: 0;
}

.app-audio-recorder__actions {
  display: flex;
  gap: var(--space-8);
  margin-inline-start: auto;
}

.app-audio-recorder__error {
  flex-basis: 100%;
  margin-top: var(--space-4);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  color: var(--danger-text);
  overflow-wrap: anywhere;
}
</style>
