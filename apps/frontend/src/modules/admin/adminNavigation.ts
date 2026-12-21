import type { Component } from 'vue';
import { interfaceRouteName } from '@/modules/settings/interfaceRoutes';
import {
  Blocks,
  Building2,
  ClipboardList,
  FolderSecurity,
  History,
  LayoutGrid,
  People,
  ShieldCheck,
  ShieldStar,
  Tuning,
  UserId,
} from '@/shared/ui/icons';

export interface AdminNavItem {
  label: string;
  name: string;
  icon: Component;
  permission?: string;
}

export interface AdminSection {
  key: string;
  title: string;
  items: AdminNavItem[];
}

export type AdminTranslate = (key: string) => string;

export const adminInterfaceRoute = interfaceRouteName('admin', 'settings-appearance');

export function createAdminSections(t: AdminTranslate): AdminSection[] {
  return [
    {
      key: 'overview',
      title: t('admin.overview'),
      items: [{ label: t('admin.dashboard'), name: 'admin-dashboard', icon: LayoutGrid }],
    },
    {
      key: 'platform',
      title: t('admin.platform'),
      items: [
        {
          label: t('admin.organizations'),
          name: 'admin-organizations',
          icon: Building2,
          permission: 'core.organizations.read',
        },
        {
          label: t('admin.persons'),
          name: 'admin-persons',
          icon: People,
          permission: 'core.persons.read',
        },
        {
          label: t('admin.accounts'),
          name: 'admin-accounts',
          icon: UserId,
          permission: 'core.accounts.read',
        },
        {
          label: t('admin.rbac'),
          name: 'admin-rbac',
          icon: ShieldCheck,
          permission: 'core.rbac.read',
        },
        {
          label: t('platformAdmin.superadmin'),
          name: 'admin-superadmin',
          icon: ShieldStar,
          permission: 'core.superadmin',
        },
        {
          label: t('admin.modules'),
          name: 'admin-modules',
          icon: Blocks,
          permission: 'core.modules.read',
        },
        {
          label: t('admin.settings'),
          name: 'admin-settings',
          icon: Tuning,
          permission: 'core.settings.read',
        },
      ],
    },
    {
      key: 'operations',
      title: t('admin.operations'),
      items: [
        {
          label: t('admin.privacy'),
          name: 'admin-privacy',
          icon: ClipboardList,
          permission: 'core.privacy.requests.read',
        },
        {
          label: t('admin.privacyRegistry'),
          name: 'admin-privacy-registry',
          icon: FolderSecurity,
          permission: 'core.privacy.read',
        },
        { label: t('admin.audit'), name: 'admin-audit', icon: History, permission: 'core.superadmin' },
      ],
    },
  ];
}

export function filterAdminSections(
  sections: readonly AdminSection[],
  can: (permission: string) => boolean,
): AdminSection[] {
  const filtered = sections.map((section) => ({
    ...section,
    items: section.items.filter((item) =>
      (item.permission !== undefined && can(item.permission)) ||
      (item.name === 'admin-settings' && can('core.feature_flags.read')),
    ),
  })).filter((section) => section.items.length > 0);
  const overview = sections.find((section) => section.key === 'overview');
  return filtered.length && overview ? [overview, ...filtered] : filtered;
}

export function canAdminister(can: (permission: string) => boolean): boolean {
  return filterAdminSections(createAdminSections((key) => key), can).length > 0;
}

export function normalizeAdminRouteName(name: unknown): string {
  const value = String(name ?? '');
  if (value.startsWith('admin-interface')) return adminInterfaceRoute;
  if (value.startsWith('admin-security')) return 'admin-security';
  if (value.startsWith('admin-profile')) return 'admin-profile';
  if (value.startsWith('admin-privacy-registry')) return 'admin-privacy-registry';
  if (value.startsWith('admin-privacy')) return 'admin-privacy';
  return value;
}
