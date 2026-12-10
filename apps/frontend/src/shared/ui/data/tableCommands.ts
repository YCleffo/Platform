import { Copy, Paste, Pencil, Scissors, Trash2 } from '@/shared/ui/icons';
import { shortcutLabel, type ShortcutAction } from '@/shared/navigation/shortcuts';
import type { MenuItem } from '@/shared/ui/menus/types';

const commands = {
  edit: { icon: Pencil },
  delete: { icon: Trash2, danger: true },
  duplicate: { icon: Copy, shortcut: 'rowDuplicate' },
  copy: { icon: Copy, shortcut: 'rowCopy' },
  cut: { icon: Scissors, shortcut: 'rowCut' },
  paste: { icon: Paste, shortcut: 'rowPaste' },
} satisfies Record<string, { icon: MenuItem['icon']; danger?: boolean; shortcut?: ShortcutAction }>;

export const tableCommandShortcuts = Object.entries(commands).flatMap(([id, item]) =>
  'shortcut' in item ? [{ id, shortcut: item.shortcut }] : [],
);

export function tableRowCommand(
  id: keyof typeof commands,
  t: (key: string) => string,
  disabled = false,
): MenuItem {
  const item = commands[id];
  return {
    id,
    label: t(`dataTable.command_${id}`),
    icon: item.icon,
    danger: 'danger' in item,
    disabled,
    shortcut: 'shortcut' in item ? shortcutLabel(item.shortcut) : undefined,
  };
}
