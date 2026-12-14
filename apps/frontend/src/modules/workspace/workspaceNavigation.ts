import type { Component } from 'vue';
import { Bell, Book, Layers, Message, Search, Trash2 } from '@/shared/ui/icons';

interface WorkspaceDestination {
  routeName: string;
  labelKey: string;
  menuLabelKey?: string;
  icon: Component;
}

export const workspaceDestinations: readonly WorkspaceDestination[] = [
  {
    routeName: 'workspace',
    labelKey: 'workspace.summaryTitle',
    menuLabelKey: 'nav.workspace',
    icon: Layers,
  },
  { routeName: 'workspace-modules', labelKey: 'workspace.moduleDirectory', icon: Book },
  { routeName: 'search', labelKey: 'nav.search', icon: Search },
  { routeName: 'trash', labelKey: 'nav.trash', icon: Trash2 },
  { routeName: 'universal-notifications', labelKey: 'nav.notifications', icon: Bell },
];

export const workspaceChatDestination: WorkspaceDestination = {
  routeName: 'universal-chat',
  labelKey: 'navigation.chat',
  icon: Message,
};

export function isWorkspaceDestination(routeName: unknown): boolean {
  return workspaceDestinations.some((destination) => destination.routeName === routeName);
}
