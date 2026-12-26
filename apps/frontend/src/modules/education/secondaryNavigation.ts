import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import {
  canOpenWorkspacePage,
  workspaceNotificationAccess,
} from '@/modules/workspace/workspaceAccess';
import { i18n } from '@/shared/i18n';
import { useWorkspaceAccess } from '@/modules/workspace/workspaceNavigation';
import { Bell, Book, Checklist, ClipboardList, FileText } from '@/shared/ui/icons';
import { actT } from '@/modules/activity/activityI18n';
import { useActivityCatalog, type EducationActivityCatalog } from './activityCatalog';

export const teacherCourseLinks = [
  { route: 'education-homework', label: 'education.homework', icon: Book, path: '/homework' },
  { route: 'education-programs', label: 'education.programs', icon: Book, path: '/programs' },
] as const;

export const activityCatalogLink = {
  route: 'universal-activities',
  label: 'activity.allActivities',
  icon: Checklist,
  path: '/activities',
} as const;

export const teacherResourceLinks = [
  {
    route: 'education-materials',
    label: 'education.materials',
    icon: FileText,
    path: '/materials',
  },
  {
    route: 'education-assessments',
    label: 'education.assessments',
    icon: ClipboardList,
    path: '/assessments',
  },
  activityCatalogLink,
  {
    route: 'education-notifications',
    label: 'education.notifications',
    icon: Bell,
    path: '/notifications',
  },
  { route: 'education-attention', label: 'education.attention', icon: Bell, path: '/attention' },
] as const;

const teacherSecondaryLinks = [...teacherCourseLinks, ...teacherResourceLinks];

const workspaceTools = new Map([
  ['education-messages', 'universal-chat'],
  ['education-create-message', 'universal-chat'],
  ['education-thread', 'universal-chat'],
  ['education-student-messages', 'universal-chat'],
  ['education-student-thread', 'universal-chat'],
  ['education-parent-messages', 'universal-chat'],
  ['education-notifications', 'universal-notifications'],
  ['education-student-notifications', 'universal-notifications'],
  ['education-parent-notifications', 'universal-notifications'],
  ['education-devices', 'education-devices'],
  [activityCatalogLink.route, activityCatalogLink.route],
  ['education-assessments', 'universal-activities'],
  ['education-assessment-create', 'universal-activity-studio'],
  ['education-assessment-edit', 'universal-activity-studio-edit'],
  ['education-assessment-results', 'universal-activities'],
  ['education-assessment-attempt-result', 'universal-activities'],
  ['education-student-assessment-runner', 'universal-activities'],
  ['education-student-typing', 'universal-activities'],
  ['education-student-logic', 'universal-activities'],
  ['education-student-activities', 'universal-activities'],
  ['education-group-activities', 'universal-activities'],
]);

const activityRoutes = new Map([
  ['education-assessments', 'platform-assessment'],
  ['education-assessment-create', 'platform-assessment'],
  ['education-assessment-edit', 'platform-assessment'],
  ['education-assessment-results', 'platform-assessment'],
  ['education-assessment-attempt-result', 'platform-assessment'],
  ['education-student-assessment-runner', 'platform-assessment'],
  ['education-student-typing', 'platform-typing'],
  ['education-student-logic', 'platform-logic'],
]);
const practiceRoutes = new Set(['education-student-activities', 'education-group-activities']);

export function useEducationNavigation(
  catalog: EducationActivityCatalog | null = useActivityCatalog(),
) {
  const access = useWorkspaceAccess();
  const current = useRoute();
  const operations = useOperationsCenter();
  function hasAccess(route: string): boolean {
    const tool = workspaceTools.get(route);
    if (tool && !canOpenWorkspacePage(tool, access.value)) return false;
    const can = (permission: string) =>
      access.value.isAdminAuthenticated && access.value.can?.(permission) === true;
    switch (route) {
      case 'education-people':
      case 'education-programs':
      case 'education-program':
      case 'education-curriculum-module':
      case 'education-student':
      case 'education-group':
      case 'education-group-attendance':
      case 'education-group-journal':
      case 'education-create-group':
      case 'education-enroll-student':
        return can('education.people.manage');
      case 'education-create-event':
      case 'education-edit-lesson':
      case 'education-create-lesson':
        return can('education.schedule.manage');
      case 'education-materials':
      case 'education-upload-material':
        return can('education.files.manage');
      case 'education-homework':
      case 'education-homework-detail':
      case 'education-homework-create':
      case 'education-homework-review':
        return can('education.homework.manage');
      case 'education-group-activities':
        return can('education.activities.manage');
      case 'education-assessment-results':
      case 'education-assessment-attempt-result':
        return can('activity.review');
      case 'education-student-typing':
      case 'education-student-logic':
      case 'education-student-assessment-runner':
      case 'education-student-activities':
      case 'education-student-achievements':
      case 'education-student-progress':
        return can('education.activities.use');
      default:
        return true;
    }
  }
  function canOpen(route: string): boolean {
    if (practiceRoutes.has(route)) return hasAccess(route) && !!catalog?.practice.value.length;
    const code = activityRoutes.get(route);
    return hasAccess(route) && (!code || catalog?.has(code) === true);
  }
  const secondaryLinks = computed(() =>
    teacherSecondaryLinks.filter((link) => canOpen(link.route)),
  );
  const blockedPage = computed(() => {
    const name = String(current.name ?? '');
    const tool = workspaceTools.get(name);
    if (tool && !operations.contextLoaded) {
      const error = operations.contextError;
      return error
        ? { errorKind: resolvePageErrorKind(error), error: resolveErrorMessage(error) }
        : { loading: true };
    }
    if (canOpen(name)) return null;
    if ((activityRoutes.has(name) || practiceRoutes.has(name)) && hasAccess(name)) {
      if (catalog?.error.value) {
        return {
          errorKind: resolvePageErrorKind(catalog.error.value),
          error: resolveErrorMessage(catalog.error.value),
        };
      }
      return catalog?.loading.value ? { loading: true } : { empty: actT('activityUnavailable') };
    }
    if (
      tool === 'universal-notifications' &&
      workspaceNotificationAccess(access.value) === 'unavailable'
    )
      return { error: i18n.global.t('workspace.notificationServiceUnavailable') };
    return { errorKind: 'access-denied' as const };
  });
  async function retryContext() {
    const name = String(current.name ?? '');
    if (catalog?.error.value && (activityRoutes.has(name) || practiceRoutes.has(name))) {
      await catalog.refresh();
      return;
    }
    await operations.ensureOrganization(true).catch(() => undefined);
  }
  return { canOpen, secondaryLinks, blockedPage, retryContext };
}
