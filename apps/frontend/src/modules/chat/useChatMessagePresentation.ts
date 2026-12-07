import { computed, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { mediaController } from '@/shared/media/mediaController';
import { assetImagePreview } from '@/shared/media/assetPlayback';
import type { MediaQueueItem } from '@/shared/media/types';
import type { ViewerFile } from '@/shared/media/fileViewer';
import type { ChatMessage } from './chatApi';
import { chatT } from './chatI18n';
import { chatMessageAssetId, chatMessagePlayback } from './chatMedia';
import type { MessageMeta } from './chatTypes';

export function useChatMessagePresentation(options: {
  organizationId: Ref<string>;
  currentPersonId: Ref<string>;
  messages: Ref<ChatMessage[]>;
  timezone: Ref<string>;
}) {
  const { t, locale } = useI18n();

  const timelineZone = computed(() => {
    try {
      new Intl.DateTimeFormat('en', { timeZone: options.timezone.value });
      return options.timezone.value || undefined;
    } catch {
      return undefined;
    }
  });
  const dayFormatter = computed(
    () =>
      new Intl.DateTimeFormat(locale.value, {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        timeZone: timelineZone.value,
      }),
  );
  const clockFormatter = computed(
    () =>
      new Intl.DateTimeFormat(locale.value, {
        hour: '2-digit',
        minute: '2-digit',
        timeZone: timelineZone.value,
      }),
  );
  const dayKeyFormatter = computed(
    () =>
      new Intl.DateTimeFormat('en-CA', {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        timeZone: timelineZone.value,
      }),
  );
  const shortDateFormatter = computed(
    () =>
      new Intl.DateTimeFormat(locale.value, {
        day: 'numeric',
        month: 'short',
        timeZone: timelineZone.value,
      }),
  );

  function validDate(value: string | null | undefined): Date | null {
    if (!value) return null;
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? null : date;
  }

  function dayKey(date: Date): string {
    return dayKeyFormatter.value.format(date);
  }

  function formatRoomTime(value: string | null | undefined): string {
    const date = validDate(value);
    if (!date) return '';
    return dayKey(date) === dayKey(new Date())
      ? clockFormatter.value.format(date)
      : shortDateFormatter.value.format(date);
  }

  const messageMeta = computed(() => {
    const result = new Map<string, MessageMeta>();
    const groupWindow = 5 * 60 * 1000;
    let previous: ChatMessage | undefined;
    let previousDay = '';
    for (const message of options.messages.value) {
      const date = validDate(message.createdAt);
      const currentDay = date ? dayKey(date) : '';
      const startsDay = Boolean(currentDay && currentDay !== previousDay);
      const previousDate = previous ? validDate(previous.createdAt) : null;
      const sameSender = previous?.senderPersonId === message.senderPersonId;
      const closeEnough =
        date && previousDate ? date.getTime() - previousDate.getTime() < groupWindow : false;
      const mine = message.senderPersonId === options.currentPersonId.value;
      result.set(message.id, {
        showSender:
          Boolean(message.senderName) && !mine && (startsDay || !sameSender || !closeEnough),
        dayLabel: startsDay && date ? dayFormatter.value.format(date) : '',
        timeLabel: date ? clockFormatter.value.format(date) : '',
      });
      previous = message;
      if (currentDay) previousDay = currentDay;
    }
    return result;
  });

  function metaFor(message: ChatMessage): MessageMeta {
    return messageMeta.value.get(message.id) ?? { showSender: false, dayLabel: '', timeLabel: '' };
  }

  function messageViewer(message: ChatMessage): ViewerFile {
    const assetId = chatMessageAssetId(message);
    return {
      id: message.id,
      name: message.media?.name || t('media.preview'),
      mime: message.media?.mime,
      sizeBytes: message.media?.size,
      kind: message.kind === 'image' ? 'image' : undefined,
      ...chatMessagePlayback(options.organizationId.value, message),
      previewSource:
        message.kind === 'image' && assetId
          ? assetImagePreview(options.organizationId.value, assetId)
          : undefined,
    };
  }

  const attachmentFiles = computed(() =>
    options.messages.value
      .filter(
        (message) =>
          !message.deletedAt &&
          ['image', 'file', 'document'].includes(message.kind) &&
          chatMessageAssetId(message) &&
          (!message.media?.status || message.media.status === 'READY'),
      )
      .map(messageViewer),
  );
  const attachmentsById = computed(
    () => new Map(attachmentFiles.value.map((file) => [file.id, file])),
  );

  function activateMessageAudioQueue(message: ChatMessage): void {
    const playable = options.messages.value.filter(
      (item) =>
        !item.deletedAt &&
        (item.kind === 'voice' || item.kind === 'audio') &&
        Boolean(chatMessageAssetId(item)),
    );
    if (playable.length === 0) return;
    const items: MediaQueueItem[] = playable.map((item) => ({
      id: `chat-msg-${item.id}`,
      ...chatMessagePlayback(options.organizationId.value, item),
      kind: item.kind === 'voice' ? 'voice' : 'audio',
      src: '',
      title: item.media?.name || (item.kind === 'voice' ? chatT('voiceMessage') : t('media.audio')),
      artist: item.senderName || undefined,
      durationHint: item.media?.duration ?? undefined,
    }));
    const startIndex = playable.findIndex((item) => item.id === message.id);
    mediaController.setQueue(items, startIndex >= 0 ? startIndex : 0);
  }

  return {
    messageMeta,
    metaFor,
    formatRoomTime,
    attachmentFiles,
    attachmentsById,
    activateMessageAudioQueue,
  };
}
