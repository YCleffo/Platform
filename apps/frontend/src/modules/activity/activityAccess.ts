import { computed, watch, type Ref } from 'vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { activityApi, type ActivityItem } from './activityApi';

export function useActivityPluginAccess() {
  const operations = useOperationsCenter();
  return (code: string) =>
    code !== 'platform-typing' ||
    operations.capabilities?.features['activity.platform-typing'] === true;
}

export function useActivityAccess() {
  const auth = useAdminAuthStore();
  const personId = computed(() => auth.identity?.account.personId ?? '');
  const canUse = computed(
    () => auth.isAuthenticated && !!personId.value && auth.can('activity.use'),
  );
  const canCreate = computed(() => canUse.value && auth.can('activity.create'));
  function canEdit(item: Pick<ActivityItem, 'authorPersonId'>) {
    return (
      canCreate.value &&
      (item.authorPersonId === personId.value ||
        auth.roles.includes('core.superadmin') ||
        auth.roles.includes('core.admin'))
    );
  }
  return {
    personId,
    pluginAllowed: useActivityPluginAccess(),
    canUse,
    canCreate,
    canEdit,
    canAssign: computed(() => canUse.value && auth.can('activity.assign')),
    canReview: computed(() => canUse.value && auth.can('activity.review')),
  };
}

export function useActivityWorkspace() {
  const operations = useOperationsCenter();
  const access = useActivityAccess();
  const organizationId = computed(() => operations.organizationId ?? '');
  const organizationName = computed(
    () => operations.organizations.find((org) => org.id === organizationId.value)?.name ?? '',
  );
  // The shell normally resolves the organization. A direct visit can retry a failed lookup.
  const context = useOrganizationResource(
    () => (access.canUse.value && !organizationId.value ? access.personId.value : ''),
    () => operations.ensureOrganization(),
  );
  return { ...access, organizationId, organizationName, context };
}

export function useActivityModuleChanges(
  organization: Ref<string>,
  onChange: (code?: string, enabled?: boolean) => void,
) {
  watch(
    [organization, coreAdminSessionEpoch],
    ([org], _, onCleanup) => {
      if (!org) return;
      let subscribed = false;
      onCleanup(
        realtimeClient.subscribe(
          `org:${org}`,
          ({ eventType, payload }) => {
            if (eventType !== 'activity.modules.changed') return;
            if (typeof payload.code === 'string' && typeof payload.enabled === 'boolean') {
              onChange(payload.code, payload.enabled);
            }
          },
          (status) => {
            if (subscribed || status === 'revoked') onChange();
            subscribed = status === 'subscribed';
          },
        ),
      );
    },
    { immediate: true, flush: 'sync' },
  );
}

export function useActivityEditorSource(
  currentOrganization: () => string,
  activityId: () => string | undefined,
  requiredPlugin?: string,
) {
  const { canCreate, canEdit, pluginAllowed } = useActivityAccess();
  const organization = computed(() => (canCreate.value ? currentOrganization() : ''));
  const source = useOrganizationResource(
    () => organization.value,
    async (org, signal) => {
      const id = activityId();
      if (id) return { activity: await activityApi.getActivity(org, id, signal), plugins: [] };
      return {
        activity: undefined,
        plugins: requiredPlugin
          ? []
          : (await activityApi.listPlugins(org, signal)).items.filter((plugin) =>
              pluginAllowed(plugin.code),
            ),
      };
    },
    [activityId],
  );
  const denied = computed(() => {
    const item = source.data.value?.activity;
    return (
      !canCreate.value ||
      (!!item &&
        (item.id !== activityId() ||
          !pluginAllowed(item.pluginCode) ||
          !canEdit(item) ||
          (!!requiredPlugin && item.pluginCode !== requiredPlugin)))
    );
  });
  return { organization, source, denied };
}
