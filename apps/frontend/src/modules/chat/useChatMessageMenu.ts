import type { Ref } from 'vue';
import { Forward, Pencil, Pin, Reply, Trash2 } from '@/shared/ui/icons';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import type { ChatMessage } from './chatApi';
import { chatT } from './chatI18n';

export function useChatMessageMenu(options: {
  currentPersonId: Ref<string>;
  onReply: (message: ChatMessage) => void;
  onForward: (message: ChatMessage) => void;
  onPin: (messageId: string) => void;
  onEdit: (message: ChatMessage) => void;
  onDelete: (message: ChatMessage, mode: 'for_me' | 'for_all') => void;
}) {
  function items(message: ChatMessage): ContextMenuItem[] {
    if (message.deletedAt || message.optimisticPending) return [];
    const mine = message.senderPersonId === options.currentPersonId.value;
    const items: ContextMenuItem[] = [
      { id: 'reply', label: chatT('reply'), icon: Reply },
      { id: 'forward', label: chatT('forward'), icon: Forward },
      { id: 'pin', label: chatT('pin'), icon: Pin },
    ];
    if (mine && message.body) {
      items.push({ id: 'edit', label: chatT('edit'), icon: Pencil });
    }
    items.push(
      { id: 'separator', label: '', kind: 'separator' },
      { id: 'delete-me', label: chatT('deleteForMe'), icon: Trash2 },
    );
    if (mine) {
      items.push({
        id: 'delete-all',
        label: chatT('deleteForAll'),
        icon: Trash2,
      });
    }
    return items;
  }

  function select(item: MenuItem, message: ChatMessage): void {
    if (!items(message).some((candidate) => candidate.id === item.id && !candidate.disabled)) return;
    if (item.id === 'reply') {
      options.onReply(message);
    } else if (item.id === 'forward') {
      options.onForward(message);
    } else if (item.id === 'pin') {
      options.onPin(message.id);
    } else if (item.id === 'edit') {
      options.onEdit(message);
    } else if (item.id === 'delete-me') {
      options.onDelete(message, 'for_me');
    } else if (item.id === 'delete-all') {
      options.onDelete(message, 'for_all');
    }
  }

  return { items, select };
}
