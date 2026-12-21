import { computed, type Component } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import type { NavigationItem } from '@/shared/navigation/activeRoute';
import { useRouter } from 'vue-router';
import { usePlatformSession } from '@/core/auth/platformSession';
import { canOpenWorkspacePage, type WorkspaceAccess } from './workspaceAccess';
import {
  Bell,
  Book,
  Briefcase,
  Checklist,
  Diploma,
  FolderOpen,
  Headphones,
  Layers,
  Message,
  Search,
  Server,
  Trash2,
} from '@/shared/ui/icons';
import { useOperationsCenter } from './useOperationsCenter';

interface WorkspaceDestination {
  routeName: string;
  labelKey: string;
  icon: Component;
}

export const workspaceDestinations: readonly WorkspaceDestination[] = [
  {
    routeName: 'workspace',
    labelKey: 'nav.workspace',
    icon: Layers,
  },
  { routeName: 'drive', labelKey: 'nav.drive', icon: FolderOpen },
  { routeName: 'universal-chat', labelKey: 'navigation.chat', icon: Message },
  { routeName: 'universal-notifications', labelKey: 'nav.notifications', icon: Bell },
  { routeName: 'workspace-modules', labelKey: 'workspace.moduleDirectory', icon: Book },
  { routeName: 'search', labelKey: 'nav.search', icon: Search },
  { routeName: 'trash', labelKey: 'nav.trash', icon: Trash2 },
  {
    routeName: 'universal-activities',
    labelKey: 'workspace.directory.activity.name',
    icon: Checklist,
  },
  {
    routeName: 'education-contexts',
    labelKey: 'workspace.directory.education.name',
    icon: Diploma,
  },
  { routeName: 'cabinet', labelKey: 'nav.cabinet', icon: Briefcase },
  { routeName: 'admin-dashboard', labelKey: 'admin.title', icon: Server },
  { routeName: 'operator-console', labelKey: 'operator.title', icon: Headphones },
];

export function useWorkspaceAccess() {
  const auth = useAdminAuthStore();
  const session = usePlatformSession();
  const operations = useOperationsCenter();
  const router = useRouter();
  return computed<WorkspaceAccess>(() => ({
    isAdminAuthenticated: auth.isAuthenticated,
    isCommercialAuthenticated: session.hasPersonalAccount,
    hasOperatorAccess: session.hasOperatorAccess,
    can: auth.can,
    availableModules: operations.availableModules,
    notificationsAvailable: operations.notificationsAvailable,
    educationEnabled: router.hasRoute('education-contexts'),
    hasOrganization: !!operations.organizationId,
  }));
}

export function useGlobalSearchAccess() {
  const access = useWorkspaceAccess();
  return computed(() => canOpenWorkspacePage('search', access.value));
}

export function useWorkspaceMenuLinks() {
  const access = useWorkspaceAccess();
  const { t } = useI18n();
  return computed<NavigationItem[]>(() =>
    workspaceDestinations
      .filter(({ routeName }) => canOpenWorkspacePage(routeName, access.value))
      .map(({ routeName, labelKey, icon }) => ({
        routeName,
        label: t(labelKey),
        icon,
      })),
  );
}
