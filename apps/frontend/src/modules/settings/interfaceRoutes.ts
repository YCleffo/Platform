import type { RouteRecordRaw } from 'vue-router';

type Scope = 'admin' | 'teacher' | 'student' | 'parent' | 'operator';
export type InterfaceSection =
  | 'settings'
  | 'settings-appearance'
  | 'settings-shortcuts'
  | 'settings-navigation'
  | 'settings-bottom-nav';

export function interfaceRouteName(scope: unknown, section: InterfaceSection = 'settings'): string {
  return scope ? `${scope}-interface${section.slice('settings'.length)}` : section;
}

export function interfaceRoutes(scope?: Scope, extra: RouteRecordRaw[] = []): RouteRecordRaw {
  const appearance = () => import('./AppearanceSettingsView.vue');
  const sections = [
    ['settings', '', appearance],
    ['settings-appearance', 'appearance', appearance],
    ['settings-shortcuts', 'shortcuts', () => import('./ShortcutSettingsView.vue')],
    ['settings-navigation', 'navigation', () => import('./NavigationSettingsView.vue')],
    ['settings-bottom-nav', 'bottom-nav', () => import('./BottomNavigationSettingsView.vue')],
  ] as const;
  return {
    path: scope ? 'interface' : 'settings',
    component: () => import('./SettingsLayout.vue'),
    meta: scope ? { interfaceSettings: true } : { primaryNavigation: 'settings' },
    children: [
      ...sections.map(([section, path, component]) => ({
        path,
        name: interfaceRouteName(scope, section),
        component,
        meta: { interfaceSection: section },
      })),
      ...extra,
    ],
  };
}
