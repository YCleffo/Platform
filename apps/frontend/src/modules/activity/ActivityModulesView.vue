<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import {
  useOrganizationMutation,
  useOrganizationResource,
} from '@/shared/composables/useOrganizationResource';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsSwitchRow from '@/shared/ui/settings/AppSettingsSwitchRow.vue';
import { useActivityModuleChanges, useActivityWorkspace } from './activityAccess';
import { activityApi } from './activityApi';
import { actT, activityModuleLabel } from './activityI18n';

const { organizationId, organizationName, context, canUse, pluginAllowed } = useActivityWorkspace();
const organization = computed(() => (canUse.value ? organizationId.value : ''));
const modules = useOrganizationResource(() => organization.value, activityApi.listModules);
const mutation = useOrganizationMutation(() => organization.value, undefined, {
  onForbidden: () => void modules.refresh(),
});
const { busy, uncertain } = mutation;
const confirmMafia = ref(false);
const saved = ref(false);
const savingCode = ref('');
const canManage = computed(() => modules.data.value?.canManage === true);
const denied = computed(() => !canUse.value || modules.data.value?.canManage === false);
const failure = computed(() => context.error.value ?? modules.error.value);
const saveMessage = computed(() =>
  mutation.error.value ? resolveErrorMessage(mutation.error.value, actT('saveError')) : undefined,
);
const title = computed(() =>
  organizationName.value
    ? actT('activityModulesFor', { organization: organizationName.value })
    : actT('activityModules'),
);

watch(
  [organization, coreAdminSessionEpoch],
  () => {
    confirmMafia.value = false;
    saved.value = false;
    savingCode.value = '';
  },
  { flush: 'sync' },
);

function refresh() {
  confirmMafia.value = false;
  saved.value = false;
  if (!organization.value) return context.refresh();
  return modules.refresh();
}

useActivityModuleChanges(organization, () => {
  if (!busy.value) void refresh();
});

async function retry() {
  await refresh();
  if (modules.data.value) {
    mutation.uncertain.value = false;
    mutation.error.value = null;
  }
}

function toggle(code: string, enabled: boolean) {
  if (code === 'platform-mafia' && !enabled) {
    confirmMafia.value = true;
    return;
  }
  void save(code, enabled);
}

async function save(code: string, enabled: boolean) {
  if (
    !canManage.value ||
    !pluginAllowed(code) ||
    !organization.value ||
    busy.value ||
    uncertain.value
  )
    return;
  confirmMafia.value = false;
  savingCode.value = code;
  saved.value = false;
  await mutation.run(
    () => activityApi.setModule(organization.value, code, enabled),
    (result) => {
      modules.data.value = result;
      saved.value = true;
    },
  );
}
</script>

<template>
  <AppSettingsPage
    :title="title"
    :label="actT('activityModules')"
    active="modules"
    :items="[]"
    :loading="context.loading.value || modules.loading.value"
    :error-kind="
      denied ? 'access-denied' : uncertain ? 'recoverable' : resolvePageErrorKind(failure)
    "
    :error="
      uncertain
        ? actT('activityUncertain')
        : failure
          ? resolveErrorMessage(failure, actT('loadError'))
          : null
    "
    :save-state="
      busy ? 'saving' : mutation.error.value && !uncertain ? 'error' : saved ? 'saved' : 'idle'
    "
    :save-message="saveMessage"
    @retry="retry"
  >
    <template #actions>
      <AppButton
        variant="secondary"
        to="/activities"
      >
        {{ actT('catalogTitle') }}
      </AppButton>
    </template>
    <AppSettingsSection
      v-if="canManage"
      :empty="modules.data.value?.items.length ? null : actT('pluginsUnavailable')"
    >
      <AppSettingsSwitchRow
        v-for="item in modules.data.value?.items"
        :key="item.code"
        :id="`module-${item.code}`"
        :label="activityModuleLabel(item.code)"
        :description="
          !pluginAllowed(item.code)
            ? actT('activityUnavailable')
            : item.available
              ? undefined
              : actT('activityNotInstalled')
        "
        :disabled="!item.available || !pluginAllowed(item.code) || busy || uncertain"
        :saving="busy && savingCode === item.code"
        :model-value="item.enabled && !(confirmMafia && item.code === 'platform-mafia')"
        @update:model-value="toggle(item.code, $event)"
      />
    </AppSettingsSection>
    <AppSettingsSection
      v-else-if="!organization"
      :empty="$t('workspace.noOrganization')"
    />
    <AppConfirmDialog
      v-model="confirmMafia"
      :title="actT('disableMafia')"
      :description="actT('disableMafiaMessage')"
      :confirm-label="actT('disableModule')"
      danger
      @confirm="save('platform-mafia', false)"
    />
  </AppSettingsPage>
</template>
