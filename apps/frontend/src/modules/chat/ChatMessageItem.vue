<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { AppIcon } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AudioPlayer from '@/shared/ui/media/AudioPlayer.vue';
import VoiceMessagePlayer from '@/shared/ui/media/VoiceMessagePlayer.vue';
import VideoPlayer from '@/shared/ui/media/VideoPlayer.vue';
import VideoNotePlayer from '@/shared/ui/media/VideoNotePlayer.vue';
import MediaPlayer from '@/shared/ui/media/MediaPlayer.vue';
import type { ViewerFile } from '@/shared/media/fileViewer';
import type { ChatMessage } from './chatApi';
import { chatT } from './chatI18n';
import { chatMessageAssetId, chatMessagePlayback } from './chatMedia';
import type { MessageMeta } from './chatTypes';
import { kindLabel } from './chatLabels';

const props = defineProps<{
  message: ChatMessage;
  currentPersonId: string;
  organizationId: string;
  meta: MessageMeta;
  highlighted: boolean;
  attachmentFiles: ViewerFile[];
  attachmentFile?: ViewerFile;
  canRetry: boolean;
}>();

const emit = defineEmits<{
  reply: [];
  react: [emoji: string];
  menu: [event: MouseEvent];
  jump: [messageId: string];
  retry: [];
  audio: [];
}>();

const { t } = useI18n();

const mine = computed(() => props.message.senderPersonId === props.currentPersonId);

const quickReactions = [
  { key: '\u{1f44d}', icon: 'like', label: 'reactionLike' },
  { key: '\u2764\ufe0f', icon: 'heart', label: 'reactionHeart' },
] as const;

const savedReactionIcons: Record<string, { icon: string; label: Parameters<typeof chatT>[0] }> = {
  [quickReactions[0].key]: quickReactions[0],
  [quickReactions[1].key]: quickReactions[1],
  '\u2764': quickReactions[1],
  '\u{1f389}': { icon: 'confetti', label: 'reactionCelebration' },
  '\u{1f44f}': { icon: 'hands', label: 'reactionApplause' },
  '\u{1f602}': { icon: 'reaction', label: 'reactionLaugh' },
};

function reactionAppearance(key: string) {
  return Object.hasOwn(savedReactionIcons, key)
    ? savedReactionIcons[key]!
    : { icon: 'reaction', label: 'reactionOther' as const };
}

function assetId(): string | undefined {
  return chatMessageAssetId(props.message);
}

function playback() {
  return chatMessagePlayback(props.organizationId, props.message);
}
</script>

<template>
  <article
    :data-message-id="message.id"
    class="uchat__msg"
    :class="{
      'uchat__msg--mine': mine,
      'uchat__msg--deleted': Boolean(message.deletedAt),
      'uchat__msg--highlighted': highlighted,
      'uchat__msg--continuation': !meta.dayLabel && !meta.showSender,
    }"
    @contextmenu.prevent="emit('menu', $event)"
  >
    <div
      v-if="meta.showSender"
      class="uchat__msg-sender"
    >
      {{ message.senderName }}
    </div>

    <div
      v-if="message.forwardedFromMessageId"
      class="uchat__header-meta"
    >
      {{ chatT('forwardedBadge') }}
    </div>

    <button
      v-if="message.replyTo"
      type="button"
      class="uchat__msg-quote uchat__msg-quote--link"
      @click="emit('jump', message.replyTo.id)"
    >
      {{ message.replyTo.body || '...' }}
    </button>

    <div
      v-if="message.deletedAt"
      class="uchat__msg-body"
    >
      {{ chatT('deletedPlaceholder') }}
    </div>
    <template v-else>
      <VoiceMessagePlayer
        v-if="message.kind === 'voice' && assetId()"
        :track-key="playback().trackKey"
        :resolve-source="playback().resolveSource"
        :resolve-waveform="playback().resolveWaveform"
        :duration-hint="message.media?.duration ?? undefined"
        :title="message.media?.name"
        @start="emit('audio')"
      />
      <AudioPlayer
        v-else-if="message.kind === 'audio' && assetId()"
        :track-key="playback().trackKey"
        :resolve-source="playback().resolveSource"
        :resolve-waveform="playback().resolveWaveform"
        :duration-hint="message.media?.duration ?? undefined"
        :title="message.media?.name || t('media.audio')"
        :show-download="true"
        @start="emit('audio')"
      />
      <VideoNotePlayer
        v-else-if="message.kind === 'video_note' && assetId()"
        :track-key="playback().trackKey"
        :resolve-source="playback().resolveSource"
      />
      <VideoPlayer
        v-else-if="message.kind === 'video' && assetId()"
        :track-key="playback().trackKey"
        :resolve-source="playback().resolveSource"
        :title="message.media?.name || t('media.video')"
      />
      <MediaPlayer
        v-else-if="attachmentFile"
        :key="JSON.stringify([organizationId, currentPersonId, message.roomId, message.id])"
        :file="attachmentFile"
        :collection="attachmentFiles"
      />
      <div
        v-else-if="message.kind === 'activity_card'"
        class="uchat__msg-quote"
      >
        <strong>{{ String(message.metadata?.title || chatT('activityCard')) }}</strong>
        <div v-if="message.metadata?.activityId">
          <RouterLink :to="`/activities/${String(message.metadata.activityId)}/run`">
            {{ chatT('openActivity') }}
          </RouterLink>
        </div>
      </div>
      <div
        v-else-if="message.media || message.mediaAssetId"
        class="uchat__attachment-unavailable"
        role="status"
      >
        <AppIcon
          name="file-text"
          :size="18"
        />
        <span>{{ message.media?.name || kindLabel(message.kind) }}</span>
        <small>{{ chatT('attachmentUnavailable') }}</small>
      </div>
      <div
        v-if="message.body"
        class="uchat__msg-body"
      >
        {{ message.body }}
      </div>
    </template>

    <div
      v-if="message.reactions?.length"
      class="uchat__reactions"
    >
      <button
        v-for="r in message.reactions"
        :key="r.emoji"
        type="button"
        class="uchat__reaction"
        v-tooltip="true"
        :aria-label="chatT(reactionAppearance(r.emoji).label) + ': ' + r.count"
        :aria-pressed="r.reacted"
        @click="emit('react', r.emoji)"
      >
        <AppIcon
          :name="reactionAppearance(r.emoji).icon"
          :size="16"
        />
        {{ r.count }}
      </button>
    </div>

    <div class="uchat__msg-footer">
      <span>
        {{ message.optimisticPending ? chatT('queuedOffline') : meta.timeLabel }}
        <template v-if="message.editedAt">· {{ chatT('editedBadge') }}</template>
        <AppIconButton
          v-if="message.optimisticFailed && canRetry"
          :label="chatT('retry')"
          @click="emit('retry')"
          variant="secondary"
          size="s"
        >
          <AppIcon
            name="restart"
            :size="18"
          />
        </AppIconButton>
        <template v-if="mine && !message.optimisticPending">
          <span
            role="img"
            :class="{ uchat__read: message.isReadByPeer }"
            :aria-label="
              chatT(
                message.isReadByPeer
                  ? 'messageRead'
                  : message.isDeliveredToPeer
                    ? 'messageDelivered'
                    : 'messageSent',
              )
            "
          >
            <AppIcon
              :name="message.isReadByPeer || message.isDeliveredToPeer ? 'read-all' : 'check'"
              :size="16"
            />
          </span>
        </template>
      </span>

      <div
        v-if="!message.deletedAt && !message.optimisticPending"
        class="uchat__msg-actions"
      >
        <AppIconButton
          v-for="reaction in quickReactions"
          :key="reaction.key"
          size="s"
          :label="chatT(reaction.label)"
          :aria-pressed="
            message.reactions.some((item) => item.emoji === reaction.key && item.reacted)
          "
          @click="emit('react', reaction.key)"
        >
          <AppIcon
            :name="reaction.icon"
            :size="18"
          />
        </AppIconButton>
        <AppIconButton
          :label="chatT('reply')"
          @click="emit('reply')"
          variant="secondary"
          size="s"
        >
          <AppIcon
            name="reply"
            :size="18"
          />
        </AppIconButton>
        <AppIconButton
          :label="chatT('moreActions')"
          @click.stop="emit('menu', $event)"
          variant="secondary"
          size="s"
        >
          <AppIcon
            name="more-horizontal"
            :size="18"
          />
        </AppIconButton>
      </div>
    </div>
  </article>
</template>
