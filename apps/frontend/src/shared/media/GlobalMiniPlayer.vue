<script setup lang="ts">
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppRange from '@/shared/ui/fields/AppRange.vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { formatClockDuration } from '@/shared/formatting/duration';
import { mediaController } from './mediaController';
import { useVideoPresentation } from './useVideoPresentation';

const { t, n } = useI18n();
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

const rates = computed(() =>
  [0.5, 1, 1.25, 1.5, 2].map((rate) => ({ value: String(rate), label: `${n(rate)}×` })),
);
</script>

<template>
  <AppScrollArea
    v-if="state.activeTrack"
    v-slot="{ viewport }"
    class="app-global-mini-player-position"
    :label="t('media.player')"
    overlay
  >
    <aside
      v-bind="viewport"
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
          :icon="expanded ? 'chevron-down' : 'chevron-up'"
          :label="t(expanded ? 'media.collapse' : 'media.expand')"
          size="s"
          variant="ghost"
          :aria-expanded="expanded"
          @click="expanded = !expanded"
        />
        <AppButton
          icon="close"
          :label="t('media.close')"
          size="s"
          variant="ghost"
          @click="mediaController.stop()"
        />
      </div>

      <div
        ref="videoDock"
        v-show="showVideo"
        class="app-global-mini-player__video"
      />
      <div class="app-global-mini-player__transport">
        <AppButton
          icon="skip-back"
          :label="t('media.previous')"
          v-if="state.queue.length > 1"
          size="s"
          variant="ghost"
          :disabled="!canPrevious"
          @click="void mediaController.playPrevious()"
        />
        <AppButton
          :icon="state.playing || state.loading ? 'pause' : 'play'"
          :label="t(state.playing || state.loading ? 'media.pause' : 'media.play')"
          size="s"
          @click="mediaController.toggle()"
        />
        <AppButton
          icon="skip-forward"
          :label="t('media.next')"
          v-if="state.queue.length > 1"
          size="s"
          variant="ghost"
          :disabled="!canNext"
          @click="void mediaController.playNext()"
        />
        <div class="app-global-mini-player__progress">
          <AppRange
            compact
            :label="t('media.seek')"
            :value-text="formatClockDuration(state.currentTime)"
            :min="0"
            :max="state.duration || 1"
            :step="0.1"
            :model-value="state.currentTime"
            :disabled="!state.duration"
            @update:model-value="mediaController.seek($event)"
          />
          <span>
            {{ formatClockDuration(state.currentTime) }} / {{ formatClockDuration(state.duration) }}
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
            tooltip
            size="s"
            variant="ghost"
            :aria-label="t('media.seekBackward')"
            @click="mediaController.seek(state.currentTime - 10)"
          >
            −10
          </AppButton>
          <AppButton
            tooltip
            size="s"
            variant="ghost"
            :aria-label="t('media.seekForward')"
            @click="mediaController.seek(state.currentTime + 10)"
          >
            +10
          </AppButton>
          <AppDropdown
            id="mini-player-speed"
            size="s"
            :label="t('media.speed')"
            :model-value="String(state.playbackRate)"
            :options="rates"
            @update:model-value="mediaController.setPlaybackRate(Number($event))"
          />
        </div>
        <div class="app-global-mini-player__row">
          <AppButton
            size="s"
            variant="ghost"
            @click="mediaController.toggleMute()"
          >
            {{ t(state.muted ? 'media.unmute' : 'media.mute') }}
          </AppButton>
          <AppRange
            compact
            class="app-global-mini-player__volume"
            :label="t('media.volume')"
            :multiplier="100"
            suffix="%"
            :min="0"
            :max="1"
            :step="0.05"
            :model-value="state.muted ? 0 : state.volume"
            @update:model-value="mediaController.setVolume($event)"
          />
          <AppButton
            icon="fullscreen"
            :label="t('media.fullscreen')"
            v-if="canFullscreen"
            size="s"
            variant="ghost"
            @click="toggleFullscreen"
          />
          <AppButton
            icon="picture-in-picture"
            :label="t('media.pictureInPicture')"
            v-if="canPictureInPicture"
            size="s"
            variant="ghost"
            :aria-pressed="isPipActive"
            @click="togglePip"
          />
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
  </AppScrollArea>
</template>

<style scoped>
.app-global-mini-player-position {
  position: fixed;
  inset-inline-end: var(--space-16);
  bottom: max(var(--space-16), env(safe-area-inset-bottom));
  z-index: 45;
  box-sizing: border-box;
  width: min(440px, calc(100vw - 2 * var(--space-16)));
  max-height: 85dvh;
}

.app-global-mini-player {
  padding: var(--space-12);
  border-radius: var(--radius-card-m);
  background: var(--surface);
  color: var(--text-1);
  border: var(--control-stroke) solid var(--border);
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

.app-global-mini-player__volume {
  flex: 1;
  min-width: var(--space-64);
}

.app-global-mini-player__details {
  display: grid;
  gap: var(--space-8);
  margin-top: var(--space-8);
}

.app-global-mini-player__queue {
  margin: 0;
  padding-inline-start: var(--space-20);
  overflow-wrap: anywhere;
}

.app-global-mini-player__video {
  aspect-ratio: 16 / 9;
  background: var(--media-stage);
}
</style>
