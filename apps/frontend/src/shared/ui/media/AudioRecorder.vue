<script setup lang="ts">
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { computed, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatClockDuration } from '@/shared/formatting/duration';
import { useMediaRecorder } from '@/shared/media/useMediaRecorder';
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

const {
  isRecording,
  isPaused,
  recordingSeconds,
  recordedBlob,
  previewUrl,
  errorMessage,
  startRecording,
  pauseRecording,
  resumeRecording,
  stopRecording,
  reset,
} = useMediaRecorder(() => props.maxDurationSeconds);
const formattedTime = computed(() => formatClockDuration(recordingSeconds.value));

function cancelRecording(): void {
  reset();
  emit('cancel');
}

function handleSend(): void {
  if (!recordedBlob.value) return;
  emit('record-complete', {
    blob: recordedBlob.value,
    durationSeconds: Math.max(1, recordingSeconds.value),
    mimeType: recordedBlob.value.type,
  });
  reset();
}

onMounted(() => {
  if (props.autoStart) void startRecording();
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
