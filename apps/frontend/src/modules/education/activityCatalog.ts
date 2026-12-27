import {
  computed,
  inject,
  provide,
  shallowRef,
  watch,
  type InjectionKey,
  type Ref,
  type WatchSource,
} from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  useActivityModuleChanges,
  useActivityPluginAccess,
} from '@/modules/activity/activityAccess';
import { activityApi as engine } from '@/modules/activity/activityApi';
import { canOpenWorkspacePage } from '@/modules/workspace/workspaceAccess';
import { useWorkspaceAccess } from '@/modules/workspace/workspaceNavigation';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { activityApi } from './activityApi';
import { studentPortalApi } from './student/api';
import { studentSession } from './student/session';
import { useEducationWorkspace } from './workspace';

interface ActivityEntry {
  code: string;
  enabled: boolean;
  available?: boolean;
  name?: string;
}

type CatalogReader = (
  organization: string,
  signal: AbortSignal,
) => Promise<{ items: ActivityEntry[] }>;

function createCatalog(
  organization: Ref<string>,
  read: CatalogReader,
  sources: WatchSource[] = [],
) {
  const resource = useOrganizationResource(
    () => organization.value,
    (org, signal) => read(org, signal),
    sources,
  );
  const pluginAllowed = useActivityPluginAccess();
  const entries = shallowRef<ActivityEntry[] | null>(null);
  const items = computed(() => entries.value?.filter((item) => pluginAllowed(item.code)) ?? null);
  const changes = shallowRef<{ code?: string; enabled?: boolean } | null>(null);
  watch(
    [organization, coreAdminSessionEpoch, ...sources],
    () => {
      entries.value = null;
      changes.value = null;
    },
    { flush: 'sync' },
  );
  watch(
    resource.data,
    (page) => {
      if (page)
        entries.value = page.items.filter((item) => item.enabled && item.available !== false);
    },
    { immediate: true, flush: 'sync' },
  );
  watch(resource.error, (error) => {
    if (error) entries.value = null;
  });
  useActivityModuleChanges(organization, (code, enabled) => {
    if (!code) entries.value = null;
    else if (!enabled && entries.value)
      entries.value = entries.value.filter((item) => item.code !== code);
    changes.value = { code, enabled };
    void resource.refresh();
  });
  const has = (code: string) => items.value?.some((item) => item.code === code) === true;
  const practice = computed(() =>
    (items.value ?? []).filter((item) => ['platform-typing', 'platform-logic'].includes(item.code)),
  );
  return {
    items,
    has,
    practice,
    changes,
    loading: resource.loading,
    error: resource.error,
    refresh: resource.refresh,
  };
}

export type EducationActivityCatalog = ReturnType<typeof createCatalog>;
const catalogKey: InjectionKey<EducationActivityCatalog> = Symbol('educationActivityCatalog');

function provideActivityCatalog(catalog: EducationActivityCatalog) {
  provide(catalogKey, catalog);
  return catalog;
}

export function provideTeacherActivityCatalog(active: Ref<boolean>) {
  const workspace = useEducationWorkspace();
  const access = useWorkspaceAccess();
  const organization = computed(() =>
    active.value && canOpenWorkspacePage('universal-activities', access.value)
      ? workspace.organizationId
      : '',
  );
  const canManage = computed(() => access.value.can?.('education.activities.manage') === true);
  return provideActivityCatalog(
    createCatalog(
      organization,
      (org, signal) =>
        canManage.value ? activityApi.catalog(org, signal) : engine.listModules(org, signal),
      [canManage],
    ),
  );
}

export function provideStudentActivityCatalog() {
  const access = useWorkspaceAccess();
  const organization = computed(() =>
    canOpenWorkspacePage('universal-activities', access.value) &&
    access.value.can?.('education.activities.use')
      ? studentSession.organizationId
      : '',
  );
  return provideActivityCatalog(createCatalog(organization, studentPortalApi.activities));
}

export function useActivityCatalog() {
  return inject(catalogKey, null);
}

export function useTeacherActivityCatalog(group = false) {
  const provided = useActivityCatalog();
  if (provided) return provided;
  const workspace = useEducationWorkspace();
  return createCatalog(
    computed(() => workspace.organizationId),
    group ? activityApi.catalog : engine.listModules,
  );
}

export function useStudentActivityCatalog() {
  return (
    useActivityCatalog() ??
    createCatalog(
      computed(() => studentSession.organizationId),
      studentPortalApi.activities,
    )
  );
}
