<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { computed, ref } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { X } from '@/shared/ui/icons';
import type { Group } from './educationTypes';
import { educationApi } from './api';
import EducationGroupPicker from './EducationGroupPicker.vue';
import { useEducationI18n } from './i18n';
import { useEducationFeedback, useEducationMutation, useEducationResource } from './resources';
import { useEducationWorkspace } from './workspace';
const { stateError, actionFailure } = useEducationFeedback();

const props = defineProps<{ groupId: string; archived: boolean; canManage: boolean }>();
const { t } = useEducationI18n();
const workspace = useEducationWorkspace();
const offset = ref(0);
const { data, error, loading, refresh } = useEducationResource(
  (org, signal) => educationApi.groupLinks(org, props.groupId, offset.value, signal),
  [offset],
);
const pickerOpen = ref(false);
const target = ref('');
const selection = ref<Group | null>(null);
const unlinkTarget = ref<Group | null>(null);
const unlinkOpen = computed({
  get: () => unlinkTarget.value !== null,
  set: (open) => {
    if (!open) unlinkTarget.value = null;
  },
});
const mutation = useEducationMutation();
const { busy, uncertain, error: actionError } = mutation;
const pending = ref<{ id: string; linked: boolean } | null>(null);
function finish(linked: boolean): void {
  if (linked) {
    pickerOpen.value = false;
    target.value = '';
    selection.value = null;
  } else unlinkTarget.value = null;
}
async function save(linked: boolean): Promise<void> {
  const group = linked ? selection.value : unlinkTarget.value;
  if (!group || !props.canManage || (linked && props.archived) || busy.value || uncertain.value)
    return;
  pending.value = { id: group.id, linked };
  await mutation.run(
    () => educationApi.setGroupLink(workspace.organizationId, props.groupId, group.id, linked),
    async () => {
      finish(linked);
      offset.value = 0;
      await refresh();
    },
  );
}
async function reconcile(): Promise<void> {
  // PUT and DELETE are idempotent. Invalidate the unknown response through readback first.
  const version = workspace.revision;
  await refresh();
  if (error.value || version !== workspace.revision) return;
  const request = pending.value;
  if (request && data.value) {
    const visible = data.value.items.some((group) => group.id === request.id);
    if (
      (request.linked && visible) ||
      (!request.linked && !visible && offset.value === 0 && data.value.nextOffset === null)
    ) {
      finish(request.linked);
    }
  }
  uncertain.value = false;
  actionError.value = null;
}
</script>

<template>
  <AppPageSection
    :title="t('education.relatedGroups')"
    padding="compact"
  >
    <template
      v-if="canManage && !archived"
      #actions
    >
      <AppButton
        v-if="!pickerOpen"
        size="s"
        variant="soft"
        :disabled="busy || uncertain"
        @click="pickerOpen = true"
      >
        {{ t('education.linkGroup') }}
      </AppButton>
    </template>
    <p
      v-if="pickerOpen"
      class="app-secondary-text"
    >
      {{ t('education.groupLinkExplanation') }}
    </p>
    <AppContentState
      v-if="loading || error || !data?.items.length"
      :loading="loading"
      v-bind="stateError(error)"
      :empty="t('education.noRelatedGroups')"
      retry
      @retry="refresh"
    />
    <AppItemList
      v-if="data?.items.length"
      flush
    >
      <li
        v-for="group in data.items"
        :key="group.id"
        class="app-item-list__row"
      >
        <RouterLink
          :to="`/groups/${group.id}`"
          class="app-item-list__main"
        >
          <strong>{{ group.name }}</strong>
        </RouterLink>
        <AppBadge v-if="group.archivedAt">{{ t('education.archived') }}</AppBadge>
        <AppIconButton
          v-if="canManage"
          size="s"
          :label="t('education.unlinkNamedGroup', { group: group.name })"
          :disabled="busy || uncertain"
          @click="unlinkTarget = group"
        >
          <X aria-hidden="true" />
        </AppIconButton>
      </li>
    </AppItemList>
    <AppPagination
      v-if="data"
      mode="offset"
      :label="t('education.relatedGroups')"
      :offset="offset"
      :limit="data.limit"
      :next-offset="data.nextOffset"
      :loading="loading || busy"
      @update:offset="offset = $event"
    />
    <AppFormPage
      v-if="pickerOpen && canManage && !archived"
      width="full"
      :submitting="busy"
      :submit-disabled="uncertain || !selection"
      @submit="save(true)"
    >
      <EducationGroupPicker
        id="education-link-target"
        v-model="target"
        :label="t('education.linkGroup')"
        :exclude-id="groupId"
        :disabled="busy || uncertain"
        @update:selection="selection = $event"
      />
      <template #actions>
        <AppButton
          size="s"
          variant="secondary"
          :disabled="busy"
          @click="pickerOpen = false"
        >
          {{ t('education.cancel') }}
        </AppButton>
        <AppButton
          size="s"
          type="submit"
          :disabled="busy || uncertain || !selection"
        >
          {{ t('education.linkGroup') }}
        </AppButton>
      </template>
    </AppFormPage>
    <AppErrorState
      inline
      v-if="!unlinkOpen"
      v-bind="actionFailure(actionError, uncertain)"
      @retry="reconcile"
    />
    <AppConfirmDialog
      v-model="unlinkOpen"
      :title="t('education.unlinkGroup')"
      :description="t('education.unlinkGroupConfirm', { group: unlinkTarget?.name ?? '' })"
      :confirm-label="t('education.unlinkGroup')"
      :cancel-label="t('education.cancel')"
      :confirm-disabled="uncertain"
      :busy="busy"
      @confirm="save(false)"
    >
      <AppErrorState
        inline
        v-bind="actionFailure(actionError, uncertain)"
        @retry="reconcile"
      />
    </AppConfirmDialog>
  </AppPageSection>
</template>
