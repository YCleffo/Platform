<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import { AppIcon } from '@/shared/ui/icons';
import { computed, onScopeDispose, ref, watch } from 'vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { formatDateTime } from '@/shared/formatting/date';
import { useEducationResource, useEducationFeedback } from '../resources';
import { useEducationWorkspace } from '../workspace';
import { useEducationI18n } from '../i18n';
import { parentApi, type Guardian, type ParentInvitation, type Relationship } from './api';
import type { PersonChoice } from '../educationTypes';
const props = defineProps<{ studentId: string }>();
const workspace = useEducationWorkspace();
const { t, locale } = useEducationI18n();
const { issue, stateError } = useEducationFeedback();
const historyOffset = ref(0),
  query = ref(''),
  person = ref(''),
  relationship = ref<Relationship>('guardian');
const candidates = ref<PersonChoice[]>([]),
  busy = ref(false),
  searching = ref(false),
  searched = ref(false),
  searchError = ref(''),
  actionError = ref('');
const invitation = ref<ParentInvitation | null>(null),
  pendingRevoke = ref('');
const { data, loading, error, refresh } = useEducationResource(
  async (org, signal) => {
    const [family, history] = await Promise.all([
      parentApi.guardians(org, props.studentId, signal),
      parentApi.history(org, props.studentId, historyOffset.value, signal),
    ]);
    return { ...family, history };
  },
  [() => props.studentId, historyOffset],
);
const relations = computed(() =>
  (['mother', 'father', 'guardian'] as const).map((value) => ({
    value,
    label: t(`education.${value}`),
  })),
);
const people = computed(() =>
  candidates.value.map((item) => ({ value: item.id, label: personLabel(item.name) })),
);
const changes = ref<Record<string, Relationship>>({});
const revokeTarget = computed(() =>
  data.value?.canManage
    ? (data.value.items.find(({ personId }) => personId === pendingRevoke.value) ?? null)
    : null,
);
const revokeOpen = computed({
  get: () => revokeTarget.value !== null,
  set: (open) => {
    if (!open) {
      pendingRevoke.value = '';
      actionError.value = '';
    }
  },
});
let controller: AbortController | null = null;
let searchController: AbortController | null = null;
let active = true;
function clearSearch(): void {
  searchController?.abort();
  candidates.value = [];
  person.value = '';
  searching.value = false;
  searched.value = false;
  searchError.value = '';
}
function clear(): void {
  controller?.abort();
  clearSearch();
  query.value = '';
  relationship.value = 'guardian';
  invitation.value = null;
  actionError.value = '';
  pendingRevoke.value = '';
  changes.value = {};
  busy.value = false;
}
watch(
  [
    () => workspace.organizationId,
    () => workspace.revision,
    () => props.studentId,
    coreAdminSessionEpoch,
  ],
  clear,
  { flush: 'sync' },
);
watch(query, clearSearch, { flush: 'sync' });

async function search(): Promise<void> {
  if (busy.value || searching.value || !data.value?.canManage) return;
  clearSearch();
  const request = new AbortController();
  searchController = request;
  const org = workspace.organizationId;
  const epoch = coreAdminSession.epoch();
  const revision = workspace.revision;
  const student = props.studentId;
  searching.value = true;
  const current = () =>
    active &&
    !request.signal.aborted &&
    epoch === coreAdminSession.epoch() &&
    revision === workspace.revision &&
    student === props.studentId;
  try {
    const result = await parentApi.candidates(org, query.value.trim(), request.signal);
    if (current() && data.value?.canManage) {
      candidates.value = result.items;
      searched.value = true;
    }
  } catch (failure) {
    if (current()) searchError.value = issue(failure);
  } finally {
    if (current()) searching.value = false;
  }
}
async function mutate(
  action: (org: string, student: string, signal: AbortSignal) => Promise<unknown>,
): Promise<void> {
  if (busy.value) return;
  controller?.abort();
  const request = new AbortController();
  controller = request;
  const org = workspace.organizationId;
  const student = props.studentId;
  const revision = workspace.revision;
  const epoch = coreAdminSession.epoch();
  busy.value = true;
  actionError.value = '';
  invitation.value = null;
  const current = () =>
    active &&
    !request.signal.aborted &&
    revision === workspace.revision &&
    epoch === coreAdminSession.epoch() &&
    student === props.studentId;
  try {
    const result = await action(org, student, request.signal);
    if (!current()) return;
    if (typeof result === 'object' && result !== null && 'code' in result)
      invitation.value = result as ParentInvitation;
    pendingRevoke.value = '';
    await refresh();
  } catch (failure) {
    if (current()) actionError.value = issue(failure);
  } finally {
    if (current()) busy.value = false;
  }
}
function add(): void {
  if (data.value?.canManage && candidates.value.some(({ id }) => id === person.value))
    void mutate((org, student, signal) =>
      parentApi.addGuardian(org, student, person.value, relationship.value, signal),
    );
}
function action(
  personId: string,
  operation: 'confirm' | 'revoke' | 'invite' | 'invite/revoke',
): void {
  if (operation === 'confirm' ? !data.value?.canConfirm : !data.value?.canManage) return;
  void mutate((org, student, signal) =>
    operation === 'invite'
      ? parentApi.invite(org, student, personId, signal)
      : parentApi.familyAction(org, student, personId, operation, signal),
  );
}
function familyActions(guardian: Guardian): ContextMenuItem[] {
  if (!data.value?.canManage) return [];
  const items: ContextMenuItem[] = [];
  if (guardian.status === 'confirmed')
    items.push({
      id: 'invite',
      label: t(guardian.invitation ? 'education.familyReinvite' : 'education.familyInvite'),
      icon: 'mail',
      disabled: busy.value,
    });
  if (guardian.invitation && !guardian.invitation.usedAt && !guardian.invitation.revokedAt)
    items.push({
      id: 'invite/revoke',
      label: t('education.familyRevokeInvite'),
      icon: 'undo',
      disabled: busy.value,
    });
  if (guardian.status !== 'revoked' && pendingRevoke.value !== guardian.personId) {
    if (items.length) items.push({ id: 'separator', kind: 'separator', label: '' });
    items.push({
      id: 'revoke',
      label: t('education.familyRevoke'),
      icon: 'user-minus',
      disabled: busy.value,
      danger: true,
    });
  }
  return items;
}
function selectFamilyAction(guardian: Guardian, item: MenuItem): void {
  if (busy.value || !data.value?.canManage) return;
  if (item.id === 'revoke') {
    pendingRevoke.value = guardian.personId;
    actionError.value = '';
  } else if (item.id === 'invite' || item.id === 'invite/revoke')
    action(guardian.personId, item.id);
}
function update(personId: string, original: Relationship): void {
  if (!data.value?.canManage) return;
  void mutate((org, student, signal) =>
    parentApi.relationship(org, student, personId, changes.value[personId] ?? original, signal),
  );
}
const when = (value: string) =>
  formatDateTime(value, locale.value, workspace.header?.timezone ?? 'UTC');
onScopeDispose(() => {
  active = false;
  clear();
});
</script>
<template>
  <AppPageSection
    class="edu-family"
    :title="t('education.guardians')"
  >
    <template #actions>
      <AppIconButton
        :label="t('education.refresh')"
        :disabled="loading || busy"
        @click="refresh"
      >
        <AppIcon
          name="restart"
          size="var(--icon-control)"
        />
      </AppIconButton>
    </template>
    <AppContentState
      :loading="loading"
      v-bind="stateError(error)"
      retry
      @retry="refresh"
    />
    <p
      v-if="actionError && !revokeOpen"
      role="alert"
      class="app-feedback-error"
    >
      {{ actionError }}
    </p>
    <template v-if="data">
      <AppContentState
        v-if="!data.items.length"
        :empty="t('education.familyEmpty')"
      />
      <AppItemList v-else>
        <li
          v-for="guardian in data.items"
          :key="guardian.personId"
          class="app-item-list__row"
        >
          <div class="edu-family-row">
            <div>
              <strong>{{ personLabel(guardian.name) }}</strong>
              <p>
                {{ t(`education.${guardian.relationship}`) }} ·
                {{ t(`education.family${guardian.status}`) }}
              </p>
              <p class="app-secondary-text">
                {{ t(guardian.account ? 'education.accountActive' : 'education.accountPending') }}
              </p>
              <p
                v-if="guardian.invitation"
                class="app-secondary-text"
              >
                {{
                  t(
                    guardian.invitation.revokedAt
                      ? 'education.familyInviteRevoked'
                      : guardian.invitation.usedAt
                        ? 'education.familyInviteUsed'
                        : 'education.familyInviteExpires',
                  )
                }}
                <span v-if="!guardian.invitation.usedAt && !guardian.invitation.revokedAt">
                  : {{ when(guardian.invitation.expiresAt) }}
                </span>
              </p>
            </div>
            <div
              v-if="data.canManage"
              class="app-inline-actions"
            >
              <AppDropdown
                :id="`family-relationship-${guardian.personId}`"
                :label="t('education.familyRelationship')"
                :model-value="changes[guardian.personId] ?? guardian.relationship"
                :options="relations"
                :disabled="busy"
                @update:model-value="
                  (value) => (changes[guardian.personId] = String(value) as Relationship)
                "
              />
              <AppButton
                leading-icon="check"
                type="button"
                :disabled="
                  busy ||
                  !changes[guardian.personId] ||
                  changes[guardian.personId] === guardian.relationship
                "
                @click="update(guardian.personId, guardian.relationship)"
                variant="soft"
              >
                {{ t('education.save') }}
              </AppButton>
              <AppContextMenu
                show-trigger
                :contextual="false"
                :items="familyActions(guardian)"
                :label="t('menus.actionsFor', { name: personLabel(guardian.name) })"
                @select="selectFamilyAction(guardian, $event)"
              />
            </div>
            <div
              v-if="data.canConfirm && guardian.status !== 'confirmed'"
              class="app-inline-actions"
            >
              <p class="app-secondary-text">{{ t('education.familyConfirmHint') }}</p>
              <AppButton
                type="button"
                :disabled="busy"
                @click="action(guardian.personId, 'confirm')"
                variant="soft"
              >
                {{ t('education.familyConfirm') }}
              </AppButton>
            </div>
          </div>
        </li>
      </AppItemList>
      <div
        v-if="invitation"
        class="edu-family-invite"
        role="status"
      >
        <strong>{{ t('education.familyInviteReady') }}</strong>
        <p>{{ t('education.familyInviteCodeHint') }}</p>
        <p>
          <code>{{ invitation.code }}</code>
        </p>
        <p>{{ t('education.familyInviteExpires') }}: {{ when(invitation.expiresAt) }}</p>
        <p class="app-secondary-text">
          {{ t('education.familyActivationAddress') }}
          <RouterLink to="/parent/activate">/parent/activate</RouterLink>
        </p>
        <AppButton
          type="button"
          variant="soft"
          size="s"
          @click="invitation = null"
        >
          {{ t('education.familyHideCode') }}
        </AppButton>
      </div>
      <template v-if="data.canManage">
        <h3>{{ t('education.familyAdd') }}</h3>
        <AppFormPage
          width="full"
          :action-error="searchError"
          :submitting="searching"
          :submit-disabled="busy"
          :submit-label="t('education.search')"
          submit-icon="search"
          :show-cancel="false"
          @submit="search"
        >
          <AppSearchField
            id="family-person-search"
            v-model="query"
            :label="t('education.familySearch')"
            show-label
            :disabled="searching || busy"
            maxlength="120"
          />
        </AppFormPage>
        <AppFormPage
          v-if="candidates.length"
          width="full"
          :submitting="busy"
          :submit-disabled="!person"
          :submit-label="t('education.familyAdd')"
          :show-cancel="false"
          @submit="add"
        >
          <AppDropdown
            id="family-person"
            v-model="person"
            :label="t('education.familyPerson')"
            :options="people"
            :disabled="busy"
          />
          <AppDropdown
            id="family-new-relationship"
            v-model="relationship"
            :label="t('education.familyRelationship')"
            :options="relations"
            :disabled="busy"
          />
          <p class="app-secondary-text">{{ t('education.familyPendingHint') }}</p>
        </AppFormPage>
        <p
          v-else-if="searched"
          class="app-secondary-text"
        >
          {{ t('education.familyNoCandidates') }}
        </p>
      </template>
      <AppDisclosure :label="t('education.familyHistory')">
        <AppContentState
          v-if="!data.history.items.length"
          :empty="t('education.familyNoHistory')"
        />
        <AppScrollArea
          v-else
          v-slot="{ viewport }"
          overlay
          :label="t('education.familyHistory')"
        >
          <AppItemList
            v-bind="viewport"
            ordered
            class="edu-family-history"
          >
            <li
              v-for="entry in data.history.items"
              :key="entry.id"
            >
              <strong>{{ t(`education.familyAction_${entry.action}`) }}</strong>
              <p class="app-secondary-text">
                {{ when(entry.createdAt) }} ·
                {{
                  personLabel(
                    data.items.find((item) => item.personId === entry.personId)?.name ??
                      t('education.familyPerson'),
                  )
                }}
                · {{ t(`education.family${entry.status}`) }}
              </p>
            </li>
          </AppItemList>
        </AppScrollArea>
        <AppPagination
          :label="t('education.familyHistory')"
          :offset="historyOffset"
          :limit="50"
          :next-offset="data.history.nextOffset"
          :loading="loading"
          @update:offset="historyOffset = $event"
        />
      </AppDisclosure>
    </template>
    <AppConfirmDialog
      v-model="revokeOpen"
      :title="t('education.familyRevoke')"
      :description="t('education.familyRevokeHint')"
      :confirm-label="t('education.confirm')"
      :busy="busy"
      danger
      @confirm="revokeTarget && action(revokeTarget.personId, 'revoke')"
    >
      <p
        v-if="actionError"
        role="alert"
        class="app-feedback-error"
      >
        {{ actionError }}
      </p>
    </AppConfirmDialog>
  </AppPageSection>
</template>

<style scoped>
.edu-family {
  min-inline-size: 0;
  margin-block-start: var(--space-16);
}
.edu-family-invite {
  padding: var(--space-12);
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-card-m);
  overflow-wrap: anywhere;
}
.edu-family-invite code {
  -webkit-user-select: all;
  user-select: all;
  white-space: pre-wrap;
}
.edu-family-row {
  display: grid;
  gap: var(--space-12);
}
.edu-family-history {
  max-height: 360px;
}
</style>
