import type { RouteLocationRaw } from 'vue-router';
import { canOpenWorkspacePage, type WorkspaceAccess } from './workspaceAccess';

export type CommandCategory = 'navigation' | 'action' | 'preferences' | 'entity';

export interface CommandEntry {
  id: string;
  title: string;
  subtitle?: string;
  category: CommandCategory;
  keywords?: string[];
  route?: RouteLocationRaw;
  actionCode?: string;
  dangerous?: boolean;
  confirmTitle?: string;
  confirmDescription?: string;
  permission?: string;
  module?: string;
  shortcut?: string;
  run?: () => void | Promise<void>;
}

export interface CommandRegistryContext extends WorkspaceAccess {
  t: (key: string) => string;
  toggleTheme: () => void;
  toggleLocale: () => void;
  openOperations: () => void;
}

export function buildStaticCommands(ctx: CommandRegistryContext): CommandEntry[] {
  const candidates: CommandEntry[] = [
    ...(ctx.isAdminAuthenticated
      ? [
          {
            id: 'nav-workspace',
            title: ctx.t('workspace.cmdWorkspace'),
            category: 'navigation' as const,
            route: { name: 'workspace' },
            keywords: ['workspace', 'dashboard', 'home', 'рабочее', 'пространство'],
          },
          {
            id: 'nav-search',
            title: ctx.t('workspace.cmdSearch'),
            category: 'navigation' as const,
            route: { name: 'search' },
            keywords: ['search', 'find', 'поиск', 'найти'],
          },
          {
            id: 'nav-trash',
            title: ctx.t('workspace.cmdTrash'),
            category: 'navigation' as const,
            route: { name: 'trash' },
            keywords: ['trash', 'deleted', 'restore', 'корзина', 'удаленные'],
          },
          {
            id: 'nav-notifications',
            title: ctx.t('workspace.cmdNotifications'),
            category: 'navigation' as const,
            route: { name: 'universal-notifications' },
            keywords: ['notifications', 'alerts', 'inbox', 'уведомления'],
          },
          {
            id: 'nav-drive',
            title: ctx.t('workspace.cmdDrive'),
            category: 'navigation' as const,
            route: { name: 'drive' },
            keywords: ['drive', 'files', 'storage', 'диск', 'файлы'],
          },
          {
            id: 'nav-chat',
            title: ctx.t('workspace.cmdChat'),
            category: 'navigation' as const,
            route: { name: 'universal-chat' },
            keywords: ['chat', 'messages', 'чаты', 'сообщения'],
          },
          {
            id: 'nav-activities',
            title: ctx.t('workspace.cmdActivities'),
            category: 'navigation' as const,
            route: { name: 'universal-activities' },
            keywords: ['activities', 'quiz', 'активности'],
          },
          {
            id: 'nav-admin',
            title: ctx.t('workspace.cmdAdmin'),
            category: 'navigation' as const,
            route: { name: 'admin-dashboard' },
            keywords: ['admin', 'core', 'админ'],
          },
          {
            id: 'nav-education',
            title: ctx.t('workspace.cmdEducation'),
            category: 'navigation' as const,
            route: { name: 'education-contexts' },
            keywords: ['education', 'lessons', 'school', 'обучение', 'уроки'],
          },
          {
            id: 'action-operations',
            title: ctx.t('workspace.cmdOpenOperations'),
            category: 'action' as const,
            keywords: ['operations', 'uploads', 'background', 'undo', 'операции', 'загрузки'],
            run: ctx.openOperations,
          },
          {
            id: 'action-empty-trash',
            title: ctx.t('workspace.trashEmptyAction'),
            subtitle: ctx.t('workspace.trashEmptyConfirmDesc'),
            category: 'action' as const,
            actionCode: 'trash.empty',
            dangerous: true,
            confirmTitle: ctx.t('workspace.trashEmptyConfirmTitle'),
            confirmDescription: ctx.t('workspace.trashEmptyConfirmDesc'),
            keywords: ['trash', 'empty', 'purge', 'очистить', 'корзина'],
          },
        ]
      : []),
    {
      id: 'nav-operator',
      title: ctx.t('operator.title'),
      category: 'navigation',
      route: { name: 'operator-console' },
      keywords: ['operator', 'оператор'],
    },
    {
      id: 'nav-cabinet',
      title: ctx.t('nav.cabinet'),
      category: 'navigation',
      route: { name: 'cabinet' },
      keywords: ['cabinet', 'subscription', 'кабинет', 'подписка'],
    },
    {
      id: 'nav-settings',
      title: ctx.t('workspace.cmdSettings'),
      category: 'navigation',
      route: { name: 'settings' },
      keywords: ['settings', 'appearance', 'theme', 'настройки', 'оформление'],
    },
    {
      id: 'nav-shortcuts',
      title: ctx.t('shortcuts.title'),
      category: 'navigation',
      route: { name: 'settings-shortcuts' },
      keywords: ['keyboard', 'shortcuts', 'keys', 'клавиши', 'сочетания'],
    },
    {
      id: 'nav-catalog',
      title: ctx.t('nav.catalog'),
      category: 'navigation',
      route: { name: 'catalog' },
      keywords: ['catalog', 'plans', 'тарифы', 'каталог'],
    },
    {
      id: 'pref-theme',
      title: ctx.t('workspace.cmdToggleTheme'),
      category: 'preferences',
      keywords: ['theme', 'dark', 'light', 'тема', 'тёмная', 'светлая'],
      run: ctx.toggleTheme,
    },
    {
      id: 'pref-locale',
      title: ctx.t('workspace.cmdToggleLanguage'),
      category: 'preferences',
      keywords: ['language', 'locale', 'ru', 'en', 'язык'],
      run: ctx.toggleLocale,
    },
  ];

  return candidates.filter((entry) => {
    if (entry.actionCode === 'trash.empty') return canOpenWorkspacePage('trash', ctx);
    if (!entry.route || typeof entry.route === 'string' || !('name' in entry.route)) return true;
    const name = String(entry.route.name);
    return (
      ['catalog', 'settings', 'settings-shortcuts'].includes(name) ||
      canOpenWorkspacePage(name, ctx)
    );
  });
}

export function filterCommands(commands: CommandEntry[], rawQuery: string): CommandEntry[] {
  const query = rawQuery.trim().toLowerCase();
  if (!query) return commands;

  const scored: Array<{ entry: CommandEntry; score: number }> = [];
  for (const entry of commands) {
    const title = entry.title.toLowerCase();
    const subtitle = (entry.subtitle ?? '').toLowerCase();
    const keywords = (entry.keywords ?? []).join(' ').toLowerCase();

    let score = 0;
    if (title === query) score = 100;
    else if (title.startsWith(query)) score = 80;
    else if (title.includes(query)) score = 60;
    else if (subtitle.includes(query)) score = 40;
    else if (keywords.includes(query)) score = 30;

    if (score > 0) {
      scored.push({ entry, score });
    }
  }

  return scored.sort((a, b) => b.score - a.score).map((item) => item.entry);
}
