import { computed, ref, type Ref } from 'vue';
import { Forward, Pencil, Pin, Reply, Trash2 } from '@/shared/ui/icons';
import type { MenuItem } from '@/shared/ui/menus/types';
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
  const messageMenuOpen = ref(false);
  const messageMenuAnchor = ref<HTMLElement | null>(null);
  const messageMenuPoint = ref<{ x: number; y: number } | null>(null);
  const messageMenuSource = ref<HTMLElement | null>(null);
  const messageMenuTarget = ref<ChatMessage | null>(null);

  const messageMenuItems = computed<MenuItem[]>(() => {
    const message = messageMenuTarget.value;
    if (!message) return [];
    const mine = message.senderPersonId === options.currentPersonId.value;
    const items: MenuItem[] = [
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
  });

  function openMessageMenu(message: ChatMessage, event?: MouseEvent | KeyboardEvent): void {
    if (message.deletedAt || message.optimisticPending) return;
    if (event instanceof MouseEvent && event.type === 'contextmenu') {
      if (event.shiftKey || event.defaultPrevented) return;
      event.preventDefault();
    }
    messageMenuTarget.value = message;
    messageMenuPoint.value = null;
    messageMenuAnchor.value = null;
    const trigger = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
    messageMenuSource.value = trigger?.closest<HTMLElement>('[data-message-id]') ?? trigger;
    if (event instanceof MouseEvent && event.type === 'contextmenu') {
      messageMenuPoint.value = { x: event.clientX, y: event.clientY };
    } else messageMenuAnchor.value = trigger;
    messageMenuOpen.value = true;
  }

  function onMessageMenuSelect(item: MenuItem): void {
    const message = messageMenuTarget.value;
    if (!message) return;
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

  function closeMessageMenu(): void {
    messageMenuOpen.value = false;
    messageMenuTarget.value = null;
  }

  return {
    messageMenuOpen,
    messageMenuAnchor,
    messageMenuPoint,
    messageMenuSource,
    messageMenuTarget,
    messageMenuItems,
    openMessageMenu,
    onMessageMenuSelect,
    closeMessageMenu,
  };
}
