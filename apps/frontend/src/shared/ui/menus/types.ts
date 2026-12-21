import type { Component } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import type { ShortcutAction } from '@/shared/navigation/shortcuts';

export const MENU_PANEL_WIDTH = 280;
export const MENU_DESKTOP_WIDTH = 768;
export const CONTEXT_MENU_MODAL_QUERY = `(max-width: ${MENU_DESKTOP_WIDTH - 1}px)`;
export const CONTEXT_MENU_LONG_PRESS_MS = 500;
export const CONTEXT_MENU_PRESS_SLOP = 10;
export const SEARCH_CONTEXT_TARGET = 'input[type="search"][data-app-search-context]';

export interface MenuContext {
  target: HTMLElement;
  generation: number;
}

export interface ContextMenuTriggerAttrs {
  'data-context-trigger': string;
  'data-context-key': string | undefined;
  'aria-haspopup': 'dialog' | 'menu';
  'aria-expanded': boolean;
  'aria-controls': string | undefined;
  'aria-keyshortcuts': string | undefined;
  onClick: (event: MouseEvent) => void;
}

/** IDs must be unique throughout a menu tree. Labels are plain text, never HTML. */
export interface MenuItem {
  id: string;
  label: string;
  kind?: 'item' | 'separator' | 'group';
  description?: string;
  shortcut?: string;
  shortcutAction?: ShortcutAction;
  icon?: Component | string;
  disabled?: boolean;
  danger?: boolean;
  to?: RouteLocationRaw;
  newTab?: boolean;
  checked?: boolean;
  checkType?: 'radio' | 'checkbox';
  children?: readonly MenuItem[];
}

/** One visible level of the same menu tree, in a cascade or a drill-down view. */
export interface MenuLevel {
  items: readonly MenuItem[];
  label: string;
  depth: number;
  choices: boolean;
  links: ReadonlyMap<string, string>;
  currentId?: string;
}

/** Context menu actions always have a Solar icon. Headings and separators are not actions. */
export type ContextMenuItem = Omit<MenuItem, 'kind' | 'icon' | 'children'> &
  (
    | { kind?: 'item'; icon: NonNullable<MenuItem['icon']>; children?: readonly ContextMenuItem[] }
    | { kind: 'separator' | 'group'; icon?: never; children?: never }
  );

export interface DropdownOption<Value extends string = string> {
  value: Value;
  label: string;
  description?: string;
  icon?: Component;
  disabled?: boolean;
  children?: readonly DropdownOption<Value>[];
}

/** Search leaves across all levels, retaining their path and inherited disabled state. */
export function searchMenu(
  items: readonly MenuItem[],
  query: string,
  path: string[] = [],
  disabled = false,
): MenuItem[] {
  const needle = query.trim().toLocaleLowerCase();
  return items.flatMap((item) => {
    if (item.kind === 'separator' || item.kind === 'group') return [];
    if (item.children?.length)
      return searchMenu(
        item.children,
        query,
        [...path, item.label],
        disabled || item.disabled === true,
      );
    const breadcrumb = path.join(' / ');
    return `${breadcrumb} ${item.label} ${item.description ?? ''}`
      .toLocaleLowerCase()
      .includes(needle)
      ? [
          {
            ...item,
            disabled: disabled || item.disabled,
            description: [breadcrumb, item.description].filter(Boolean).join(' · '),
          },
        ]
      : [];
  });
}
