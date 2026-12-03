<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { formatMediaTime } from './mediaElement';
import { mediaController } from './mediaController';
import { useVideoPresentation } from './useVideoPresentation';

const { t } = useI18n();
const state = mediaController.state;
const expanded = ref(false);
const videoDock = ref<HTMLElement | null>(null);
const canPrevious = mediaController.canPrevious;
const canNext = mediaController.canNext;
const hasVideo = computed(() => Boolean(mediaController.activeVideo.value));
const showVideo = computed(
  () => expanded.value && hasVideo.value && !mediaController.inlineVideoTarget.value,
);
const { canFullscreen, canPictureInPicture, isPipActive, toggleFullscreen, togglePip } =
  useVideoPresentation(
    () => mediaController.activeVideo.value,
    () => mediaController.activeVideo.value?.parentElement,
  );

watch(videoDock, mediaController.setVideoDock, { flush: 'post' });
watch(
  () => state.activeId,
  (id) => {
    if (!id) expanded.value = false;
  },
);
onBeforeUnmount(() => mediaController.setVideoDock(null));

const title = computed(
  () => state.activeTrack?.title || state.activeTrack?.asset?.originalName || t('media.player'),
);
const repeatLabel = computed(() =>
  t(
    state.repeat === 'all'
      ? 'media.repeatAll'
      : state.repeat === 'one'
        ? 'media.repeatOne'
        : 'media.repeatOff',
  ),
);

function inputValue(event: Event): number {
  return Number((event.target as HTMLInputElement).value);
}
</script>

<template>
  <aside
    v-if="state.activeTrack"
    class="app-global-mini-player"
    data-testid="global-mini-player"
    :aria-label="t('media.player')"
  >
    <div class="app-global-mini-player__header">
      <strong
        class="app-global-mini-player__title"
        :title="title"
      >
        {{ title }}
      </strong>
      <AppButton
        size="s"
        variant="ghost"
        :aria-label="t(expanded ? 'media.collapse' : 'media.expand')"
        :aria-expanded="expanded"
        @click="expanded = !expanded"
      >
        <span aria-hidden="true">{{ expanded ? '⌄' : '⌃' }}</span>
      </AppButton>
      <AppButton
        size="s"
        variant="ghost"
        :aria-label="t('media.close')"
        @click="mediaController.stop()"
      >
        <span aria-hidden="true">×</span>
      </AppButton>
    </div>

    <div
      ref="videoDock"
      v-show="showVideo"
      class="app-global-mini-player__video"
    />
    <div class="app-global-mini-player__transport">
      <AppButton
        v-if="state.queue.length > 1"
        size="s"
        variant="ghost"
        :disabled="!canPrevious"
        :aria-label="t('media.previous')"
        @click="void mediaController.playPrevious()"
      >
        <span aria-hidden="true">⏮</span>
      </AppButton>
      <AppButton
        size="s"
        :aria-label="t(state.playing || state.loading ? 'media.pause' : 'media.play')"
        @click="mediaController.toggle()"
      >
        <span aria-hidden="true">{{ state.playing || state.loading ? '⏸' : '▶' }}</span>
      </AppButton>
      <AppButton
        v-if="state.queue.length > 1"
        size="s"
        variant="ghost"
        :disabled="!canNext"
        :aria-label="t('media.next')"
        @click="void mediaController.playNext()"
      >
        <span aria-hidden="true">⏭</span>
      </AppButton>
      <div class="app-global-mini-player__progress">
        <input
          type="range"
          min="0"
          :max="state.duration || 1"
          step="0.1"
          :value="state.currentTime"
          :disabled="!state.duration"
          :aria-label="t('media.seek')"
          @input="mediaController.seek(inputValue($event))"
        />
        <span>
          {{ formatMediaTime(state.currentTime) }} / {{ formatMediaTime(state.duration) }}
        </span>
      </div>
    </div>
    <div
      v-if="state.error"
      class="app-global-mini-player__row"
      role="alert"
    >
      <span>{{ t('media.playbackError') }}</span>
      <AppButton
        size="s"
        variant="secondary"
        @click="void mediaController.retry()"
      >
        {{ t('common.retry') }}
      </AppButton>
    </div>
    <div
      v-else-if="state.buffering || state.loading"
      role="status"
    >
      {{ t(state.buffering ? 'media.buffering' : 'media.loading') }}
    </div>

    <div
      v-if="expanded"
      class="app-global-mini-player__details"
    >
      <div class="app-global-mini-player__row">
        <AppButton
          size="s"
          variant="ghost"
          :aria-label="t('media.seekBackward')"
          @click="mediaController.seek(state.currentTime - 10)"
        >
          −10
        </AppButton>
        <AppButton
          size="s"
          variant="ghost"
          :aria-label="t('media.seekForward')"
          @click="mediaController.seek(state.currentTime + 10)"
        >
          +10
        </AppButton>
        <label>
          {{ t('media.speed') }}
          <select
            :value="state.playbackRate"
            @change="mediaController.setPlaybackRate(inputValue($event))"
          >
            <option
              v-for="rate in [0.5, 1, 1.25, 1.5, 2]"
              :key="rate"
              :value="rate"
            >
              {{ rate }}×
            </option>
          </select>
        </label>
      </div>
      <div class="app-global-mini-player__row">
        <AppButton
          size="s"
          variant="ghost"
          @click="mediaController.toggleMute()"
        >
          {{ t(state.muted ? 'media.unmute' : 'media.mute') }}
        </AppButton>
        <input
          type="range"
          min="0"
          max="1"
          step="0.05"
          :value="state.muted ? 0 : state.volume"
          :aria-label="t('media.volume')"
          @input="mediaController.setVolume(inputValue($event))"
        />
        <AppButton
          v-if="canFullscreen"
          size="s"
          variant="ghost"
          :aria-label="t('media.fullscreen')"
          @click="toggleFullscreen"
        >
          <span aria-hidden="true">⛶</span>
        </AppButton>
        <AppButton
          v-if="canPictureInPicture"
          size="s"
          variant="ghost"
          :aria-pressed="isPipActive"
          :aria-label="t('media.pictureInPicture')"
          @click="togglePip"
        >
          PiP
        </AppButton>
      </div>
      <div class="app-global-mini-player__row">
        <AppButton
          size="s"
          variant="secondary"
          @click="mediaController.cycleRepeat()"
        >
          {{ repeatLabel }}
        </AppButton>
        <AppButton
          size="s"
          :variant="state.shuffle ? 'primary' : 'secondary'"
          :disabled="state.queue.length < 2"
          :aria-pressed="state.shuffle"
          @click="mediaController.toggleShuffle()"
        >
          {{ t('media.shuffle') }}
        </AppButton>
      </div>
      <ol
        v-if="state.queue.length"
        class="app-global-mini-player__queue"
        :aria-label="t('media.queue')"
      >
        <li
          v-for="(track, index) in state.queue"
          :key="track.id"
        >
          <AppButton
            size="s"
            :variant="index === state.queueIndex ? 'secondary' : 'ghost'"
            block
            :aria-current="index === state.queueIndex ? 'true' : undefined"
            @click="void mediaController.playQueueIndex(index)"
          >
            {{ track.title || track.asset?.originalName || t('media.player') }}
          </AppButton>
        </li>
      </ol>
    </div>
  </aside>
</template>

<style scoped>
.app-global-mini-player {
  position: fixed;
  inset-inline-end: var(--space-16);
  bottom: max(var(--space-16), env(safe-area-inset-bottom));
  z-index: 45;
  box-sizing: border-box;
  width: min(440px, calc(100vw - 2 * var(--space-16)));
  max-height: 85dvh;
  overflow: auto;
  padding: var(--space-12);
  border-radius: var(--radius-card-m);
  background: var(--surface);
  color: var(--text-1);
  border: 1px solid var(--border);
  box-shadow: var(--shadow-popover);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

.app-global-mini-player__header,
.app-global-mini-player__transport,
.app-global-mini-player__row {
  display: flex;
  align-items: center;
  gap: var(--space-8);
}

.app-global-mini-player__row {
  flex-wrap: wrap;
}

.app-global-mini-player__title,
.app-global-mini-player__progress {
  flex: 1;
  min-width: 0;
}

.app-global-mini-player__title {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.app-global-mini-player__progress {
  display: grid;
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}

.app-global-mini-player input {
  min-width: 0;
  accent-color: var(--accent);
}

.app-global-mini-player__details {
  display: grid;
  gap: var(--space-8);
  margin-top: var(--space-8);
}

.app-global-mini-player__queue {
  margin: 0;
  padding-inline-start: var(--space-20);
  overflow: auto;
  max-height: 12rem;
  overflow-wrap: anywhere;
}

.app-global-mini-player__video {
  aspect-ratio: 16 / 9;
  background: var(--color-black);
}
</style>
