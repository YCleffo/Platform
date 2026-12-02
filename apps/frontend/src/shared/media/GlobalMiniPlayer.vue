<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaController } from './mediaController';

const { t } = useI18n();
const state = mediaController.state;

const isVisible = computed(() => {
  if (!state.activeTrack) return false;
  return (
    state.hostedGlobally ||
    state.playing ||
    state.loading ||
    state.buffering ||
    Boolean(state.error) ||
    state.currentTime > 0
  );
});

const hasQueue = computed(() => state.queue.length > 1);
const canPrev = computed(() => hasQueue.value && state.queueIndex > 0);
const canNext = computed(
  () => hasQueue.value && state.queueIndex >= 0 && state.queueIndex < state.queue.length - 1,
);

const progressRatio = computed(() => {
  if (!state.duration || state.duration <= 0) return 0;
  return Math.min(1, Math.max(0, state.currentTime / state.duration));
});

const titleText = computed(
  () =>
    state.activeTrack?.title || state.activeTrack?.asset?.originalName || t('media.voiceMessage'),
);

function formatTime(seconds: number): string {
  if (!Number.isFinite(seconds) || seconds < 0) return '0:00';
  const m = Math.floor(seconds / 60);
  const s = Math.floor(seconds % 60);
  return `${m}:${s < 10 ? '0' : ''}${s}`;
}

function handleSeekInput(event: Event): void {
  const val = Number((event.target as HTMLInputElement).value);
  if (Number.isFinite(val)) {
    mediaController.seekRatio(val);
  }
}

function togglePlayback(): void {
  if (state.activeId) {
    mediaController.toggle(state.activeId);
  }
}

function handleRetry(): void {
  void mediaController.retry();
}
</script>

<template>
  <aside
    v-if="isVisible"
    class="app-global-mini-player"
    data-testid="global-mini-player"
    role="region"
    :aria-label="titleText"
  >
    <div class="app-global-mini-player__row">
      <div class="app-global-mini-player__controls">
        <button
          v-if="hasQueue"
          type="button"
          class="app-global-mini-player__btn"
          :disabled="!canPrev"
          :aria-label="t('media.previous')"
          @click="void mediaController.playPrevious()"
        >
          ⏮
        </button>

        <button
          type="button"
          class="app-global-mini-player__btn app-global-mini-player__btn--primary"
          :aria-label="state.playing ? t('media.pause') : t('media.play')"
          @click="togglePlayback"
        >
          <span v-if="state.loading || state.buffering">…</span>
          <span v-else-if="state.playing">⏸</span>
          <span v-else>▶</span>
        </button>

        <button
          v-if="hasQueue"
          type="button"
          class="app-global-mini-player__btn"
          :disabled="!canNext"
          :aria-label="t('media.next')"
          @click="void mediaController.playNext()"
        >
          ⏭
        </button>
      </div>

      <div class="app-global-mini-player__meta">
        <div class="app-global-mini-player__title-row">
          <span class="app-global-mini-player__title">{{ titleText }}</span>
          <span
            v-if="hasQueue && state.queueIndex >= 0"
            class="app-global-mini-player__queue-badge"
          >
            {{ state.queueIndex + 1 }} / {{ state.queue.length }}
          </span>
        </div>

        <div
          v-if="state.error"
          class="app-global-mini-player__error"
          role="alert"
        >
          <span>{{ state.error }}</span>
          <button
            type="button"
            class="app-global-mini-player__retry"
            @click="handleRetry"
          >
            {{ t('common.retry') }}
          </button>
        </div>

        <div
          v-else
          class="app-global-mini-player__progress"
        >
          <span class="app-global-mini-player__time">{{ formatTime(state.currentTime) }}</span>
          <input
            type="range"
            min="0"
            max="1"
            step="0.005"
            :value="progressRatio"
            :aria-label="titleText"
            class="app-global-mini-player__range"
            @input="handleSeekInput"
          />
          <span class="app-global-mini-player__time">{{ formatTime(state.duration) }}</span>
        </div>
      </div>

      <div class="app-global-mini-player__actions">
        <button
          type="button"
          class="app-global-mini-player__pill"
          :aria-label="t('media.speed')"
          @click="mediaController.cyclePlaybackRate()"
        >
          {{ state.playbackRate }}x
        </button>

        <button
          type="button"
          class="app-global-mini-player__btn"
          :aria-label="state.muted ? t('media.unmute') : t('media.mute')"
          @click="mediaController.toggleMute()"
        >
          {{ state.muted ? '🔇' : '🔊' }}
        </button>

        <button
          type="button"
          class="app-global-mini-player__btn"
          :aria-label="t('media.close')"
          @click="mediaController.stop()"
        >
          ✕
        </button>
      </div>
    </div>
  </aside>
</template>

<style scoped>
.app-global-mini-player {
  position: fixed;
  right: var(--space-4, 16px);
  bottom: var(--space-4, 16px);
  z-index: 45;
  width: min(460px, calc(100vw - 2 * var(--space-4, 16px)));
  padding: var(--space-2, 8px) var(--space-3, 12px);
  border-radius: var(--radius-card-m, 12px);
  background: var(--surface-elevated, var(--surface-primary, #1e222b));
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.14));
  box-shadow: var(--shadow-lg, 0 12px 32px rgba(0, 0, 0, 0.35));
  color: var(--text-primary, #f8fafc);
}

.app-global-mini-player__row {
  display: flex;
  align-items: center;
  gap: var(--space-3, 12px);
}

.app-global-mini-player__controls,
.app-global-mini-player__actions {
  display: flex;
  align-items: center;
  gap: var(--space-1, 4px);
  flex-shrink: 0;
}

.app-global-mini-player__meta {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.app-global-mini-player__title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-2, 8px);
}

.app-global-mini-player__title {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-small-line);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.app-global-mini-player__queue-badge {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  color: var(--text-secondary, #94a3b8);
  flex-shrink: 0;
}

.app-global-mini-player__progress {
  display: flex;
  align-items: center;
  gap: var(--space-2, 8px);
}

.app-global-mini-player__range {
  flex: 1;
  min-width: 0;
  accent-color: var(--accent-primary, #3b82f6);
  cursor: pointer;
}

.app-global-mini-player__time {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  font-variant-numeric: tabular-nums;
  color: var(--text-secondary, #94a3b8);
}

.app-global-mini-player__error {
  display: flex;
  align-items: center;
  gap: var(--space-2, 8px);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  color: var(--status-danger, #ef4444);
}

.app-global-mini-player__retry {
  border: 1px solid currentColor;
  background: transparent;
  color: inherit;
  border-radius: 6px;
  padding: 1px 6px;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  cursor: pointer;
}

.app-global-mini-player__btn,
.app-global-mini-player__pill {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 28px;
  height: 28px;
  padding: 0 6px;
  border-radius: 8px;
  border: 1px solid transparent;
  background: transparent;
  color: var(--text-primary, #f8fafc);
  cursor: pointer;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.app-global-mini-player__btn--primary {
  background: var(--accent-primary, #3b82f6);
  color: #ffffff;
}

.app-global-mini-player__btn:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.app-global-mini-player__pill {
  border-color: var(--border-default, rgba(255, 255, 255, 0.14));
  font-weight: var(--type-body-medium-weight);
}
</style>
