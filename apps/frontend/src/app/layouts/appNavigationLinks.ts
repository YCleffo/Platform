import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Eye, Monitor, Settings, ShieldCheck } from '@/shared/ui/icons';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useAccountStore } from '@/core/account/accountStore';
import { usePlatformSession } from '@/core/auth/platformSession';
import type { NavigationItem } from '@/shared/navigation/activeRoute';
import { useWorkspaceMenuLinks } from '@/modules/workspace/workspaceNavigation';
import { interfaceRouteName } from '@/modules/settings/interfaceRoutes';

export type MenuLink = NavigationItem;

export interface MenuGroup {
  key: string;
  title: string;
  links: MenuLink[];
  activeRoute?: string;
}

export function useInterfaceSettingsLink() {
  const route = useRoute();
  const session = usePlatformSession();
  const { t } = useI18n();
  return computed(() => ({
    routeName: interfaceRouteName(
      route.meta.interfaceScope === 'operator' && !session.hasOperatorAccess ? 'operator' : undefined,
      'settings-appearance',
    ),
    label: t('nav.interfaceSettings'),
    icon: Monitor,
  }));
}

export function usePersonalSettingsLinks() {
  const session = usePlatformSession();
  const adminAuth = useAdminAuthStore();
  const { t } = useI18n();
  return computed<MenuLink[]>(() => [
    ...(session.hasPersonalAccount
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

export function useSiteNavigationLinks() {
  const accountStore = useAccountStore();
  const route = useRoute();

  const accountId = computed(() =>
    typeof route.params.accountId === 'string' ? route.params.accountId : null,
  );
  const detail = computed(() =>
    accountStore.accountDetail?.id === accountId.value ? accountStore.accountDetail : null,
  );

  const workspaceLinks = useWorkspaceMenuLinks();

  const personalLinks = usePersonalSettingsLinks();

  return {
    detail,
    workspaceLinks,
    personalLinks,
  };
}
