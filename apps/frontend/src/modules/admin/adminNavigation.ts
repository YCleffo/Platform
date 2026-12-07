import type { Component } from 'vue';
import {
  Bell,
  Building2,
  Eye,
  Layers,
  LayoutGrid,
  Search,
  Settings,
  ShieldCheck,
  Tag,
  Trash2,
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

export function createAdminSections(t: AdminTranslate): AdminSection[] {
  return [
    {
      key: 'overview',
      title: t('admin.overview'),
      items: [
        { label: t('admin.dashboard'), name: 'admin-dashboard', icon: LayoutGrid },
        { label: t('nav.workspace'), name: 'workspace', icon: Layers },
        { label: t('nav.search'), name: 'search', icon: Search },
        { label: t('nav.notifications'), name: 'universal-notifications', icon: Bell },
        { label: t('nav.trash'), name: 'trash', icon: Trash2 },
      ],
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
          icon: Layers,
          permission: 'core.persons.read',
        },
        {
          label: t('admin.accounts'),
          name: 'admin-accounts',
          icon: Tag,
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
          icon: ShieldCheck,
          permission: 'core.superadmin',
        },
        {
          label: t('admin.modules'),
          name: 'admin-modules',
          icon: Settings,
          permission: 'core.modules.read',
        },
        {
          label: t('admin.settings'),
          name: 'admin-settings',
          icon: Settings,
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
          icon: Eye,
          permission: 'core.privacy.requests.read',
        },
        {
          label: t('admin.privacyRegistry'),
          name: 'admin-privacy-registry',
          icon: Eye,
          permission: 'core.privacy.read',
        },
        { label: t('admin.audit'), name: 'admin-audit', icon: Eye, permission: 'core.superadmin' },
        { label: t('admin.security'), name: 'admin-security', icon: ShieldCheck },
        { label: t('coreProfile.title'), name: 'admin-profile', icon: Settings },
        { label: t('admin.finance'), name: 'admin-finance', icon: Tag },
      ],
    },
  ];
}

export function filterAdminSections(
  sections: readonly AdminSection[],
  can: (permission: string) => boolean,
): AdminSection[] {
  return sections
    .map((section) => ({
      ...section,
      items: section.items.filter(
        (item) =>
          item.permission === undefined ||
          can(item.permission) ||
          (item.name === 'admin-settings' && can('core.feature_flags.read')),
      ),
    }))
    .filter((section) => section.items.length > 0);
}

export function normalizeAdminRouteName(name: unknown): string {
  const value = String(name ?? '');
  if (value.startsWith('admin-security')) return 'admin-security';
  if (value.startsWith('admin-profile')) return 'admin-profile';
  if (value.startsWith('admin-privacy-registry')) return 'admin-privacy-registry';
  if (value.startsWith('admin-privacy')) return 'admin-privacy';
  return value;
}
