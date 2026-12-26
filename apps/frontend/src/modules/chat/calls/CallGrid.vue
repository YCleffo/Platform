<script setup lang="ts">
import { computed } from 'vue';
import { personLabel } from '@/shared/formatting/person';
import AppAvatar from '@/shared/ui/surfaces/AppAvatar.vue';
import { AppIcon } from '@/shared/ui/icons';
import { chatT } from '../chatI18n';
import type { ChatCall } from './callApi';
import type { MediaView } from './MediaProvider';
import CallMedia from './CallMedia.vue';

const props = defineProps<{ call: ChatCall; personId: string; media?: MediaView }>();
const tiles = computed(() =>
  props.call.participants
    .filter(
      (member) =>
        member.status === 'joined' || (member.status === 'invited' && !props.call.expired),
    )
    .map((member) => {
      const tracks =
        props.media?.tracks.filter(
          (track) => track.participant === member.mediaId && !track.muted,
        ) ?? [];
      const self = member.personId === props.personId;
      return {
        member,
        label: self ? chatT('callMe') : personLabel(member.name),
        camera: tracks.find((track) => track.source === 'camera'),
        screen: tracks.find((track) => track.source === 'screen_share'),
        microphone: tracks.some((track) => track.source === 'microphone'),
        speaking: !!member.mediaId && !!props.media?.speakers.includes(member.mediaId),
      };
    }),
);
const screens = computed(() => tiles.value.filter((tile) => tile.screen));
</script>

<template>
  <div class="call-grid">
    <figure
      v-for="tile in screens"
      :key="tile.screen?.id"
      class="call-tile call-tile-screen"
    >
      <div class="call-stage">
        <CallMedia
          v-if="tile.screen"
          :track="tile.screen"
          :label="tile.label + ' · ' + chatT('callScreen')"
        />
      </div>
      <figcaption>
        <AppIcon
          name="screen-share"
          size="var(--icon-control)"
        />
        {{ tile.label }} · {{ chatT('callScreen') }}
      </figcaption>
    </figure>
    <figure
      v-for="tile in tiles"
      :key="tile.member.personId"
      class="call-tile"
      :class="{ 'call-tile-speaking': tile.speaking }"
    >
      <div class="call-stage">
        <CallMedia
          v-if="tile.camera"
          :track="tile.camera"
          :label="tile.label"
        />
        <AppAvatar
          v-else
          :name="tile.member.name"
          size="l"
        />
      </div>
      <figcaption>
        <span>{{ tile.label }}</span>
        <span
          v-if="tile.member.status === 'invited'"
          class="call-waiting"
        >
          {{ chatT('callWaiting') }}
        </span>
        <template v-else>
          <AppIcon
            :name="tile.microphone ? 'microphone' : 'volume-off'"
            size="var(--icon-control)"
          />
          <span class="visually-hidden">
            {{
              chatT(
                tile.speaking ? 'callSpeaking' : tile.microphone ? 'callMicrophone' : 'callMuted',
              )
            }}
          </span>
        </template>
      </figcaption>
    </figure>
  </div>
</template>

<style scoped>
.call-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
  gap: var(--space-12);
  min-width: 0;
}

.call-tile {
  display: grid;
  grid-template-rows: 1fr auto;
  min-width: 0;
  margin: 0;
  overflow: hidden;
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--surface);
}

.call-tile-speaking {
  border-color: var(--accent);
  box-shadow: inset 0 0 0 var(--control-stroke) var(--accent);
}

.call-stage {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  grid-template-rows: minmax(0, 1fr);
  overflow: hidden;
  place-items: center;
  aspect-ratio: 16 / 9;
  width: 100%;
  min-width: 0;
  min-height: 0;
  max-height: 46dvh;
  background: var(--surface-hover);
}

.call-tile-screen {
  grid-column: 1 / -1;
}

.call-tile-screen .call-stage {
  max-height: 52dvh;
}

figcaption {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-8) var(--space-12);
  color: var(--text-1);
  overflow-wrap: anywhere;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
}

figcaption > span:first-child {
  flex: 1;
  min-width: 0;
}

.call-waiting {
  color: var(--text-2);
}

@media (max-width: 480px) {
  .call-grid {
    gap: var(--space-8);
  }

  .call-stage {
    max-height: 27dvh;
  }
}
</style>
