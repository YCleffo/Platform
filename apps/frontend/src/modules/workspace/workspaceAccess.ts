import { canAdminister } from '@/modules/admin/adminNavigation';

declare module 'vue-router' {
  interface RouteMeta {
    workspaceTool?: boolean;
    notificationStudent?: () => { id: string; organizationId: string } | null;
  }
}

export interface WorkspaceAccess {
  isAdminAuthenticated: boolean;
  isCommercialAuthenticated?: boolean;
  hasOperatorAccess?: boolean;
  can?: (permission: string) => boolean;
  availableModules?: readonly string[];
  notificationsAvailable?: boolean | null;
  educationEnabled?: boolean;
  hasOrganization?: boolean;
}

export function workspaceNotificationAccess(
  context: WorkspaceAccess,
): 'available' | 'unavailable' | 'denied' {
  if (
    !context.isAdminAuthenticated ||
    !context.availableModules?.includes('notifications') ||
    !context.can?.('notifications.use')
  )
    return 'denied';
  return context.notificationsAvailable === false ? 'unavailable' : 'available';
}

/** One policy for the sidebar, mobile menu, directory and command palette.
 * Resource access is always checked again by the owning API.
 */
export function canOpenWorkspacePage(name: string, context: WorkspaceAccess): boolean {
  if (name === 'cabinet') return !!context.isCommercialAuthenticated;
  if (name === 'operator-console')
    return !!context.isCommercialAuthenticated && !!context.hasOperatorAccess;
  const can = context.can ?? (() => false);
  const enabled = (code: string) => context.availableModules?.includes(code) === true;
  if (!context.isAdminAuthenticated) return false;
  switch (name) {
    case 'admin-dashboard':
      return canAdminister(can);
    case 'education-contexts':
      return !!context.educationEnabled && enabled('education') && can('education.access');
    case 'education-profile':
      return (
        canOpenWorkspacePage('education-contexts', context) &&
        (can('education.schedule.manage') || can('education.student.use'))
      );
    case 'education-devices':
      return (
        !!context.educationEnabled &&
        enabled('education') &&
        enabled('device_management') &&
        can('education.access') &&
        can('education.devices.manage')
      );
    case 'universal-activity-studio':
    case 'universal-activity-studio-edit':
      return canOpenWorkspacePage('universal-activities', context) && can('activity.create');
    case 'activity-modules':
      return (
        canOpenWorkspacePage('universal-activities', context) && can('core.organizations.manage')
      );
    case 'activity-mafia':
    case 'activity-mafia-game':
    case 'universal-activity-run':
    case 'universal-activity-attempt':
    case 'universal-activities':
      return enabled('activity') && can('activity.use');
    case 'universal-chat-room':
    case 'universal-chat':
      return enabled('chat') && can('chat.use');
    case 'universal-notifications':
      return workspaceNotificationAccess(context) === 'available';
    case 'drive':
      // Personal files use the Media API and a workspace membership.
      return !!context.hasOrganization && enabled('media');
    case 'workspace':
    case 'search':
    case 'trash':
      return enabled('workspace') && can('workspace.use');
    case 'workspace-modules':
      return true;
    default:
      return false;
  }
}
