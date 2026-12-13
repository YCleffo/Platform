import { computed, ref, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  canDownloadViewerFile,
  useViewerDownload,
  type ViewerFile,
} from '@/shared/media/fileViewer';
import { Download, Forward, Pencil, Pin, Reply, Trash2 } from '@/shared/ui/icons';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import type { ChatMessage, ChatRoomSummary } from './chatApi';
import { chatT } from './chatI18n';

export const quickReactions = [
  { id: 'react-like', key: '\u{1f44d}', icon: 'like', label: 'reactionLike' },
  { id: 'react-heart', key: '\u2764\ufe0f', icon: 'heart', label: 'reactionHeart' },
] as const;

export function messageActionsAvailable(message: ChatMessage): boolean {
  return !message.deletedAt && !message.optimisticPending && !message.optimisticFailed;
}

export function useChatMessageMenu(options: {
  currentPersonId: Ref<string>;
  roomDetails: Readonly<Ref<ChatRoomSummary | null>>;
  messages: Ref<ChatMessage[]>;
  attachmentsById: Readonly<Ref<ReadonlyMap<string, ViewerFile>>>;
  onReply: (message: ChatMessage) => void;
  onForward: (message: ChatMessage) => void;
  onPin: (messageId: string | null) => void;
  onReact: (message: ChatMessage, emoji: string) => void;
  onEdit: (message: ChatMessage) => void;
  onDelete: (message: ChatMessage, mode: 'for_me' | 'for_all') => void;
  onError: (message: string) => void;
}) {
  const { t } = useI18n();
  const messagesById = computed(
    () => new Map(options.messages.value.map((message) => [message.id, message])),
  );
  const downloadId = ref('');
  const { downloading, downloadError, download } = useViewerDownload(() =>
    options.attachmentsById.value.get(downloadId.value),
  );

  function sourceFor(target: HTMLElement): HTMLElement | null {
    return target.closest<HTMLElement>('[data-message-id]');
  }

  function messageFor(target: HTMLElement | null): ChatMessage | undefined {
    const id = target && sourceFor(target)?.dataset.messageId;
    const message = id ? messagesById.value.get(id) : undefined;
    if (
      message &&
      message.roomId === options.roomDetails.value?.id &&
      messageActionsAvailable(message)
    )
      return message;
    return undefined;
  }

  function quickActionsFor(target: HTMLElement): ContextMenuItem[] {
    const message = messageFor(target);
    if (!message) return [];
    return quickReactions.map(({ id, key, icon, label }) => ({
      id,
      icon,
      label: chatT(label),
      checked: message.reactions.some((reaction) => reaction.emoji === key && reaction.reacted),
    }));
  }

  function itemsFor(target: HTMLElement): ContextMenuItem[] {
    const message = messageFor(target);
    const room = options.roomDetails.value;
    if (!message || !room) return [];
    const mine = message.senderPersonId === options.currentPersonId.value;
    const items: ContextMenuItem[] = [];
    if (room.canWrite) items.push({ id: 'reply', label: chatT('reply'), icon: Reply });
    items.push({ id: 'forward', label: chatT('forward'), icon: Forward });
    const attachment = options.attachmentsById.value.get(message.id);
    if (attachment && canDownloadViewerFile(attachment)) {
      items.push({
        id: 'download',
        label: t('media.download'),
        icon: Download,
        disabled: downloading.value,
      });
    }
    const pin = room.pinnedMessageId === message.id ? 'unpin' : 'pin';
    items.push({ id: pin, label: chatT(pin), icon: Pin });
    if (room.canWrite && mine && message.body) {
      items.push({ id: 'edit', label: chatT('edit'), icon: Pencil });
    }
    items.push(
      { id: 'separator', label: '', kind: 'separator' },
      { id: 'delete-me', label: chatT('deleteForMe'), icon: Trash2, danger: true },
    );
    if (mine) {
      items.push({
        id: 'delete-all',
        label: chatT('deleteForAll'),
        icon: Trash2,
        danger: true,
      });
    }
    return items;
  }

  async function select(item: MenuItem, target: HTMLElement | null): Promise<void> {
    const message = messageFor(target);
    if (!target || !message) return;
    const reaction = quickReactions.find(({ id }) => id === item.id);
    if (reaction) {
      options.onReact(message, reaction.key);
      return;
    }
    if (!itemsFor(target).some((candidate) => candidate.id === item.id && !candidate.disabled))
      return;
    if (item.id === 'reply') {
      options.onReply(message);
    } else if (item.id === 'forward') {
      options.onForward(message);
    } else if (item.id === 'download') {
      downloadId.value = message.id;
      await download();
      if (downloadError.value) options.onError(t('media.unavailable'));
    } else if (item.id === 'pin' || item.id === 'unpin') {
      options.onPin(item.id === 'unpin' ? null : message.id);
    } else if (item.id === 'edit') {
      options.onEdit(message);
    } else if (item.id === 'delete-me') {
      options.onDelete(message, 'for_me');
    } else if (item.id === 'delete-all') {
      options.onDelete(message, 'for_all');
    }
  }

  return { itemsFor, quickActionsFor, sourceFor, select };
}
