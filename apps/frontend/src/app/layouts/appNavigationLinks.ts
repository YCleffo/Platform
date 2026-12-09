import { computed, type Component } from 'vue';
import { useRoute, type RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import {
  Bell,
  Building2,
  Eye,
  Inbox,
  Layers,
  LayoutGrid,
  Message,
  Search,
  Settings,
  ShieldCheck,
  Tag,
  Trash2,
} from '@/shared/ui/icons';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useAccountStore } from '@/core/account/accountStore';
import { useAuthStore } from '@/core/auth/authStore';

export interface MenuLink {
  label: string;
  to: RouteLocationRaw;
  routeName: string;
  icon: Component;
}

export function usePersonalSettingsLinks() {
  const auth = useAuthStore();
  const { t } = useI18n();
  return computed<MenuLink[]>(() =>
    auth.isAuthenticated
      ? [
          {
            label: t('nav.security'),
            to: { name: 'security' },
            routeName: 'security',
            icon: ShieldCheck,
          },
          { label: t('privacy.title'), to: { name: 'privacy' }, routeName: 'privacy', icon: Eye },
          {
            label: t('developer.title'),
            to: { name: 'settings-developer' },
            routeName: 'settings-developer',
            icon: Settings,
          },
        ]
      : [],
  );
}

export function useMobileMenuLinks() {
  const adminAuth = useAdminAuthStore();
  const accountStore = useAccountStore();
  const route = useRoute();
  const { t } = useI18n();

  const accountId = computed(() =>
    typeof route.params.accountId === 'string' ? route.params.accountId : null,
  );
  const detail = computed(() => accountStore.accountDetail);
  const accountInitials = computed(() => {
    const name = detail.value?.display_name?.trim() ?? '';
    return name === ''
      ? '•'
      : name
          .split(/\s+/)
          .slice(0, 2)
          .map((part) => part[0]?.toUpperCase() ?? '')
          .join('');
  });

  const mainLinks = computed<MenuLink[]>(() => [
    { label: t('nav.catalog'), to: { name: 'catalog' }, routeName: 'catalog', icon: LayoutGrid },
    { label: t('nav.cabinet'), to: { name: 'cabinet' }, routeName: 'cabinet', icon: Building2 },
    { label: t('nav.drive'), to: { name: 'drive' }, routeName: 'drive', icon: Inbox },
    { label: t('nav.settings'), to: { name: 'settings' }, routeName: 'settings', icon: Settings },
  ]);

  const workspaceLinks = computed<MenuLink[]>(() => {
    if (!adminAuth.isAuthenticated) return [];
    return [
      {
        label: t('nav.workspace'),
        to: { name: 'workspace' },
        routeName: 'workspace',
        icon: Layers,
      },
      { label: t('nav.search'), to: { name: 'search' }, routeName: 'search', icon: Search },
      {
        label: t('nav.notifications'),
        to: { name: 'universal-notifications' },
        routeName: 'universal-notifications',
        icon: Bell,
      },
      { label: t('nav.trash'), to: { name: 'trash' }, routeName: 'trash', icon: Trash2 },
      {
        label: t('navigation.chat'),
        to: { name: 'universal-chat' },
        routeName: 'universal-chat',
        icon: Message,
      },
    ];
  });

  const accountLinks = computed<MenuLink[]>(() => {
    if (accountId.value === null || detail.value === null) {
      return [];
    }
    const links: MenuLink[] = [
      {
        label: t('account.overview'),
        to: { name: 'account-overview', params: { accountId: accountId.value } },
        routeName: 'account-overview',
        icon: LayoutGrid,
      },
    ];
    if (detail.value.permissions.view_members) {
      links.push({
        label: t('account.members'),
        to: { name: 'account-members', params: { accountId: accountId.value } },
        routeName: 'account-members',
        icon: Building2,
      });
    }
    if (detail.value.permissions.manage_members) {
      links.push({
        label: t('invitations.title'),
        to: { name: 'account-invitations', params: { accountId: accountId.value } },
        routeName: 'account-invitations',
        icon: Eye,
      });
    }
    if (detail.value.permissions.manage_billing) {
      links.push({
        label: t('billing.title'),
        to: { name: 'account-billing', params: { accountId: accountId.value } },
        routeName: 'account-billing',
        icon: Tag,
      });
    }
    links.push({
      label: t('usage.title'),
      to: { name: 'account-usage', params: { accountId: accountId.value } },
      routeName: 'account-usage',
      icon: Layers,
    });
    links.push({
      label: t('analytics.title'),
      to: { name: 'account-analytics', params: { accountId: accountId.value } },
      routeName: 'account-analytics',
      icon: Layers,
    });
    if (detail.value.permissions.manage_members) {
      links.push({
        label: t('audit.title'),
        to: { name: 'account-audit', params: { accountId: accountId.value } },
        routeName: 'account-audit',
        icon: ShieldCheck,
      });
    }
    return links;
  });

  const personalLinks = usePersonalSettingsLinks();

  return {
    accountId,
    detail,
    accountInitials,
    mainLinks,
    workspaceLinks,
    accountLinks,
    personalLinks,
  };
}
