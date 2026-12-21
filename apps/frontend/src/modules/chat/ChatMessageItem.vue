<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import { computed } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppContextMenuTrigger from '@/shared/ui/menus/AppContextMenuTrigger.vue';
import type { ContextMenuTriggerAttrs } from '@/shared/ui/menus/types';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import MediaPlayer from '@/shared/ui/media/MediaPlayer.vue';
import type { ViewerFile } from '@/shared/media/fileViewer';
import type { ChatMessage } from './chatApi';
import { chatT } from './chatI18n';
import type { MessageMeta } from './chatTypes';
import { kindLabel } from './chatLabels';
import { messageActionsAvailable, quickReactions } from './useChatMessageMenu';

const props = defineProps<{
  message: ChatMessage;
  currentPersonId: string;
  organizationId: string;
  meta: MessageMeta;
  highlighted: boolean;
  attachmentFiles: ViewerFile[];
  attachmentFile?: ViewerFile;
  canRetry: boolean;
  menuTriggerAttrs: ContextMenuTriggerAttrs;
}>();

const emit = defineEmits<{
  react: [emoji: string];
  jump: [messageId: string];
  retry: [];
  audio: [];
}>();

const mine = computed(() => props.message.senderPersonId === props.currentPersonId);

const actionable = computed(() => messageActionsAvailable(props.message));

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

function mediaStart(): void {
  if (props.message.kind === 'voice' || props.message.kind === 'audio') emit('audio');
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
  >
    <div
      v-if="meta.showSender"
      class="uchat__msg-sender"
    >
      {{ personLabel(message.senderName) }}
    </div>

    <div
      v-if="message.forwardedFromMessageId"
      class="uchat__header-meta"
    >
      {{ chatT('forwardedBadge') }}
    </div>

    <AppButton
      v-if="!message.deletedAt && message.replyTo"
      variant="ghost"
      size="s"
      block
      @click="emit('jump', message.replyTo.id)"
    >
      {{ message.replyTo.body || chatT('reply') }}
    </AppButton>

    <div
      v-if="message.deletedAt"
      class="uchat__msg-body"
    >
      {{ chatT('deletedPlaceholder') }}
    </div>
    <template v-else>
      <MediaPlayer
        v-if="attachmentFile"
        :key="JSON.stringify([organizationId, currentPersonId, message.roomId, message.id])"
        :file="attachmentFile"
        :collection="attachmentFiles"
        compact-actions
        @start="mediaStart"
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
          size="var(--icon-control)"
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
      v-if="actionable && message.reactions?.length"
      class="uchat__reactions"
    >
      <AppButton
        v-for="r in message.reactions"
        :key="r.emoji"
        :variant="r.reacted ? 'soft' : 'secondary'"
        size="s"
        tooltip
        :label="chatT(reactionAppearance(r.emoji).label) + ': ' + r.count"
        :aria-pressed="r.reacted"
        @click="emit('react', r.emoji)"
      >
        <AppIcon
          :name="reactionAppearance(r.emoji).icon"
          size="var(--icon-s)"
        />
        {{ r.count }}
      </AppButton>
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
            size="var(--icon-control)"
          />
        </AppIconButton>
        <template v-if="mine && actionable">
          <span
            v-tooltip="true"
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
              size="var(--icon-s)"
            />
          </span>
        </template>
      </span>

      <AppContextMenuTrigger
        v-if="actionable"
        v-bind="menuTriggerAttrs"
        :label="chatT('messageActions')"
        size="s"
      />
    </div>
  </article>
</template>
