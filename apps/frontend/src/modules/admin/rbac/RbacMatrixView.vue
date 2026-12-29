<script setup lang="ts">
import { labelWithCode } from '@/shared/i18n/codeLabel';
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { moduleLabel } from '@/shared/i18n/codeLabel';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { coreRbacApi, type CorePermission, type CoreRole } from '@/shared/api/core/rbac';
import { isMutationOutcomeUnknown, ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { useTableLayout } from '@/shared/ui/data/useTableLayout';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import AppTableToolbar from '@/shared/ui/data/AppTableToolbar.vue';
import { matchesTableSearch, tableSearchTerms } from '@/shared/ui/data/tableSearch';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { coreOperations } from '../workbench/catalog';
import OperationDialog from '../workbench/OperationDialog.vue';

const { t, locale } = useI18n();
const toast = useToast();
const auth = useAdminAuthStore();
const canAccessMatrix = computed(() => auth.can('core.rbac.read') && auth.can('core.rbac.manage'));
const createRoleOperation = coreOperations.find(({ key }) => key === 'role.create')!;
const createRoleRow = {};

type MatrixRole = CoreRole & { permissions: string[] };

const loading = ref(true);
const error = ref('');
const roles = ref<MatrixRole[]>([]);
const permissions = ref<CorePermission[]>([]);
const saving = ref(false);
const { measure, compact: mobile } = useTableLayout();
const uid = useId();
const selectedRoleId = ref('');
const permissionQuery = ref('');
const pendingPermission = ref<{ role: string; permission: string; enabled: boolean }>();
const showCreateRoleModal = ref(false);
let request: AbortController | undefined;

function cancelRequest(): void {
  request?.abort();
  request = undefined;
}

function roleLabel(role: CoreRole): string {
  return labelWithCode(role.name, role.code);
}

const roleOptions = computed(() =>
  roles.value.map((role) => ({ value: role.id, label: roleLabel(role) })),
);
const selectedRole = computed(() => roles.value.find((role) => role.id === selectedRoleId.value));
watch(roles, (items) => {
  if (!items.some((role) => role.id === selectedRoleId.value)) {
    selectedRoleId.value = items[0]?.id ?? '';
  }
});

function chooseRole(value: string | string[]): void {
  if (typeof value === 'string') selectedRoleId.value = value;
}

const categories = computed(() => {
  const groups = new Map<string, CorePermission[]>();
  const terms = tableSearchTerms(permissionQuery.value, locale.value);
  for (const perm of permissions.value) {
    if (!matchesTableSearch(terms, [perm.name, perm.code, perm.description ?? ''], locale.value))
      continue;
    const namespace = perm.code.split('.')[0] ?? 'core';
    const group = groups.get(namespace);
    if (group) group.push(perm);
    else groups.set(namespace, [perm]);
  }
  return groups;
});
const matrixEmpty = computed(
  () => !roles.value.length || !categories.value.size || (mobile.value && !selectedRole.value),
);

async function loadData(): Promise<void> {
  if (!canAccessMatrix.value || saving.value) return;
  cancelRequest();
  const controller = new AbortController();
  request = controller;
  const { signal } = controller;
  loading.value = true;
  error.value = '';
  try {
    const [rolesData, permsData] = await Promise.all([
      coreRbacApi.listRoles(signal),
      coreRbacApi.listPermissions(signal),
    ]);
    const matrixRoles: MatrixRole[] = [];
    const concurrentLimit = 6;
    for (let start = 0; start < rolesData.length && !signal.aborted; start += concurrentLimit) {
      const page = await Promise.all(
        rolesData.slice(start, start + concurrentLimit).map(async (role) => ({
          ...role,
          permissions: await coreRbacApi.getRolePermissions(role.id, signal),
        })),
      );
      matrixRoles.push(...page);
    }
    if (signal.aborted) return;
    roles.value = matrixRoles;
    permissions.value = permsData;
  } catch (caught) {
    if (!signal.aborted) error.value = resolveErrorMessage(caught);
  } finally {
    if (request === controller) {
      cancelRequest();
      loading.value = false;
    }
  }
}

function hasPermission(role: MatrixRole, permCode: string): boolean {
  const pending = pendingPermission.value;
  return pending?.role === role.id && pending.permission === permCode
    ? pending.enabled
    : role.permissions.includes(permCode);
}

function cannotEdit(role: CoreRole): boolean {
  return !canAccessMatrix.value || role.isSystem || role.isProtected || saving.value;
}

async function togglePermission(
  role: MatrixRole,
  permCode: string,
  enabled: boolean,
): Promise<void> {
  if (cannotEdit(role)) return;

  const current = new Set(role.permissions);
  if (enabled) current.add(permCode);
  else current.delete(permCode);

  const updatedPerms = Array.from(current);
  pendingPermission.value = { role: role.id, permission: permCode, enabled };
  saving.value = true;
  const controller = new AbortController();
  request = controller;
  const { signal } = controller;
  try {
    const saved = await coreRbacApi.setRolePermissions(
      role.id,
      updatedPerms,
      role.permissions,
      signal,
    );
    if (signal.aborted) return;
    role.permissions = saved;
    toast.success(t('admin.rbacMatrixUpdated', { role: roleLabel(role) }));
  } catch (caught) {
    if (signal.aborted) return;
    const conflict = caught instanceof ApiError && caught.status === 409;
    if (!conflict && !isMutationOutcomeUnknown(caught)) {
      toast.error(resolveErrorMessage(caught));
      return;
    }
    try {
      const currentPermissions = await coreRbacApi.getRolePermissions(role.id, signal);
      if (signal.aborted) return;
      role.permissions = currentPermissions;
      const message = conflict ? 'admin.rbacMatrixConflict' : 'admin.rbacMatrixRechecked';
      toast.error(t(message, { role: roleLabel(role) }));
    } catch (readError) {
      if (!signal.aborted) error.value = resolveErrorMessage(readError);
    }
  } finally {
    if (request === controller) {
      request = undefined;
      pendingPermission.value = undefined;
      saving.value = false;
    }
  }
}

watch(
  [coreAdminSessionEpoch, canAccessMatrix],
  () => {
    cancelRequest();
    roles.value = [];
    permissions.value = [];
    selectedRoleId.value = '';
    permissionQuery.value = '';
    pendingPermission.value = undefined;
    saving.value = false;
    showCreateRoleModal.value = false;
    void loadData();
  },
  { immediate: true },
);
onBeforeUnmount(cancelRequest);
</script>

<template>
  <div
    :ref="measure"
    class="rbac-matrix"
  >
    <AppPageHeader
      class="rbac-matrix__header"
      :title="$t('admin.rbacMatrixTitle')"
      :heading-level="2"
      title-class="rbac-matrix__title"
      size="m"
    />

    <AppTableToolbar
      :compact="mobile"
      v-if="canAccessMatrix && !loading && !error && roles.length && permissions.length"
      :label="$t('admin.actions')"
    >
      <template #search>
        <AppSearchField
          id="rbac-permission-search"
          v-model="permissionQuery"
          :label="$t('workbench.searchPage')"
          header-search="local"
        />
      </template>
      <template
        v-if="mobile"
        #filters
      >
        <AppDropdown
          id="rbac-mobile-role"
          :model-value="selectedRoleId"
          :label="$t('admin.selectRole')"
          :options="roleOptions"
          show-label
          @update:model-value="chooseRole"
        />
      </template>
      <template #actions="{ compact }">
        <AppButton
          icon="plus"
          :show-label="compact"
          :label="$t('admin.createRole')"
          :disabled="saving"
          @click="showCreateRoleModal = true"
        />
      </template>
    </AppTableToolbar>

    <AppContentState
      :loading="loading"
      loading-variant="table"
      :loading-rows="6"
      :loading-columns="5"
      :error="canAccessMatrix ? error : t('workbench.noAccess')"
      :error-kind="canAccessMatrix ? undefined : 'access-denied'"
      :retry="canAccessMatrix"
      :empty="matrixEmpty ? t('workbench.noRecords') : null"
      :search-empty="matrixEmpty && permissionQuery.trim() ? t('workbench.noMatches') : null"
      @retry="loadData"
      @clear-search="permissionQuery = ''"
    >
      <template #empty-action>
        <AppButton
          icon="restart"
          show-label
          :label="t('common.refresh')"
          variant="secondary"
          @click="loadData"
        />
        <AppButton
          icon="plus"
          show-label
          :label="t('admin.createRole')"
          :disabled="saving"
          @click="showCreateRoleModal = true"
        />
      </template>
      <template v-if="mobile && selectedRole">
        <div class="rbac-matrix__selected-role">
          <strong>{{ roleLabel(selectedRole) }}</strong>
          <AppBadge
            :variant="selectedRole.isSystem ? 'neutral' : 'info'"
            size="s"
          >
            {{ $t(selectedRole.isSystem ? 'admin.systemRole' : 'admin.customRole') }}
          </AppBadge>
        </div>
        <AppSettingsSection
          v-for="[moduleKey, perms] in categories"
          :key="moduleKey"
          :title="moduleLabel(moduleKey)"
        >
          <AppSettingsRow
            v-for="perm in perms"
            :key="perm.id"
            :label="perm.name"
            :description="perm.description || perm.code"
            :label-for="`${uid}-${selectedRole.id}-${perm.id}`"
          >
            <AppCheckbox
              :id="`${uid}-${selectedRole.id}-${perm.id}`"
              :label="`${roleLabel(selectedRole)}: ${perm.name}`"
              :model-value="hasPermission(selectedRole, perm.code)"
              :disabled="cannotEdit(selectedRole)"
              hide-label
              @update:model-value="togglePermission(selectedRole, perm.code, $event)"
            />
          </AppSettingsRow>
        </AppSettingsSection>
      </template>

      <AppDataTable
        v-else
        :label="$t('admin.rbacMatrixTitle')"
      >
        <template #structure>
          <thead>
            <tr>
              <th class="rbac-matrix__col-perm">
                {{ $t('admin.permission') }}
              </th>
              <th
                v-for="role in roles"
                :key="role.id"
                class="rbac-matrix__col-role"
              >
                <div class="rbac-matrix__role-header">
                  <span class="rbac-matrix__role-name">{{ roleLabel(role) }}</span>
                  <AppBadge
                    v-if="role.isSystem"
                    variant="neutral"
                    size="s"
                  >
                    {{ $t('admin.systemRole') }}
                  </AppBadge>
                  <AppBadge
                    v-else
                    variant="info"
                    size="s"
                  >
                    {{ $t('admin.customRole') }}
                  </AppBadge>
                </div>
              </th>
            </tr>
          </thead>
          <tbody>
            <template
              v-for="[moduleKey, perms] in categories"
              :key="moduleKey"
            >
              <tr class="rbac-matrix__category-row">
                <td :colspan="roles.length + 1">
                  <strong>{{ moduleLabel(moduleKey) }}</strong>
                </td>
              </tr>
              <tr
                v-for="perm in perms"
                :key="perm.id"
                class="rbac-matrix__row"
              >
                <td class="rbac-matrix__perm-cell">
                  <div class="rbac-matrix__perm-info">
                    <span class="rbac-matrix__perm-name">{{ perm.name }}</span>
                    <code class="rbac-matrix__perm-code">{{ perm.code }}</code>
                    <span
                      v-if="perm.description"
                      class="rbac-matrix__perm-desc"
                    >
                      {{ perm.description }}
                    </span>
                  </div>
                </td>
                <td
                  v-for="role in roles"
                  :key="role.id"
                  class="rbac-matrix__cell"
                >
                  <AppCheckbox
                    :id="`${uid}-${role.id}-${perm.id}`"
                    :label="`${roleLabel(role)}: ${perm.name}`"
                    :model-value="hasPermission(role, perm.code)"
                    :disabled="cannotEdit(role)"
                    hide-label
                    @update:model-value="togglePermission(role, perm.code, $event)"
                  />
                </td>
              </tr>
            </template>
          </tbody>
        </template>
      </AppDataTable>
    </AppContentState>

    <OperationDialog
      v-if="canAccessMatrix"
      v-model="showCreateRoleModal"
      :operation="createRoleOperation"
      :row="createRoleRow"
      :session-key="coreAdminSessionEpoch"
      @done="loadData"
    />
  </div>
</template>

<style scoped>
.rbac-matrix {
  display: grid;
  gap: var(--space-20);
}

.rbac-matrix__selected-role {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}

.rbac-matrix__col-perm {
  width: 38%;
  min-width: 260px;
  padding: var(--space-12) var(--space-16);
  background: var(--surface-2);
  border-bottom: var(--control-stroke-strong) solid var(--border);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  text-transform: uppercase;
  color: var(--text-2);
}

.rbac-matrix__col-role {
  min-width: 130px;
  padding: var(--space-12) var(--space-16);
  background: var(--surface-2);
  border-bottom: var(--control-stroke-strong) solid var(--border);
  text-align: center;
}

.rbac-matrix__role-header {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-4);
}

.rbac-matrix__role-name {
  overflow-wrap: anywhere;
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-1);
}

.rbac-matrix__category-row td {
  padding: var(--space-8) var(--space-16);
  background: var(--selected-surface);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  color: var(--text-2);
  border-top: var(--control-stroke) solid var(--border);
  border-bottom: var(--control-stroke) solid var(--border);
}

.rbac-matrix__row {
  border-bottom: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}

.rbac-matrix__row:hover {
  background: var(--surface-2);
}

.rbac-matrix__perm-cell {
  padding: var(--space-12) var(--space-16);
}

.rbac-matrix__perm-info {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.rbac-matrix__perm-name {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  color: var(--text-1);
}

.rbac-matrix__perm-code {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--accent-text);
  background: var(--surface-2);
  padding: var(--space-2) var(--space-4);
  border-radius: var(--radius-control-s);
  display: inline-block;
  width: fit-content;
}

.rbac-matrix__perm-desc {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--text-2);
}

.rbac-matrix__cell {
  padding: var(--space-12) var(--space-16);
  text-align: center;
  vertical-align: middle;
}
</style>
