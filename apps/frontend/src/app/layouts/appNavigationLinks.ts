import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Building2, Eye, Layers, Message, Settings, ShieldCheck, Tag } from '@/shared/ui/icons';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useAccountStore } from '@/core/account/accountStore';
import { useAuthStore } from '@/core/auth/authStore';
import type { NavigationItem } from '@/shared/navigation/activeRoute';
import {
  isWorkspaceDestination,
  workspaceDestinations,
} from '@/modules/workspace/workspaceNavigation';

export type MenuLink = NavigationItem;

export interface MenuGroup {
  key: string;
  title: string;
  links: MenuLink[];
  activeRoute?: string;
}

export function usePersonalSettingsLinks() {
  const auth = useAuthStore();
  const adminAuth = useAdminAuthStore();
  const { t } = useI18n();
  return computed<MenuLink[]>(() => [
    ...(auth.isAuthenticated
      ? [
          {
            label: t('nav.security'),
            to: { name: 'security' },
            routeName: 'security',
            icon: ShieldCheck,
          },
          { label: t('privacy.title'), to: { name: 'privacy' }, routeName: 'privacy', icon: Eye },
        ]
      : []),
    ...(adminAuth.isAuthenticated &&
    adminAuth.can('core.accounts.read') &&
    (adminAuth.can('core.service_credentials.read') ||
      adminAuth.can('core.service_credentials.manage'))
      ? [
          {
            label: t('developer.title'),
            to: { name: 'admin-accounts' },
            routeName: 'admin-accounts',
            icon: Settings,
          },
        ]
      : []),
  ]);
}

export function useMobileMenuLinks() {
  const adminAuth = useAdminAuthStore();
  const accountStore = useAccountStore();
  const route = useRoute();
  const { t } = useI18n();

  const accountId = computed(() =>
    typeof route.params.accountId === 'string' ? route.params.accountId : null,
  );
  const detail = computed(() =>
    accountStore.accountDetail?.id === accountId.value ? accountStore.accountDetail : null,
  );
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

  const workspaceLinks = computed<MenuLink[]>(() => {
    if (!adminAuth.isAuthenticated) return [];
    return [
      ...(isWorkspaceDestination(route.name)
        ? []
        : workspaceDestinations.map(({ routeName, labelKey, menuLabelKey, icon }) => ({
            label: t(menuLabelKey ?? labelKey),
            routeName,
            icon,
          }))),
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
    const links: MenuLink[] = [];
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
    workspaceLinks,
    accountLinks,
    personalLinks,
  };
}
