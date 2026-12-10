<script setup lang="ts">
import { computed, ref } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { X } from '@/shared/ui/icons';
import { educationApi, type Group } from './api';
import EducationActionError from './EducationActionError.vue';
import EducationGroupPicker from './EducationGroupPicker.vue';
import EducationState from './EducationState.vue';
import { useEducationI18n } from './i18n';
import { useEducationMutation, useEducationResource } from './resources';
import { useEducationWorkspace } from './workspace';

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
    <p class="edu-subtle">{{ t('education.groupLinkExplanation') }}</p>
    <EducationState
      v-if="loading || error || !data?.items.length"
      :loading="loading"
      :error="error"
      :empty="t('education.noRelatedGroups')"
      @retry="refresh"
    />
    <ul
      v-if="data?.items.length"
      class="edu-list edu-list--flush"
    >
      <li
        v-for="group in data.items"
        :key="group.id"
        class="edu-list__item"
      >
        <RouterLink
          :to="`/groups/${group.id}`"
          class="edu-list__main"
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
    </ul>
    <AppPagination
      v-if="data"
      mode="offset"
      :label="t('education.relatedGroups')"
      :offset="offset"
      :limit="data.limit"
      :has-more="data.nextOffset !== null"
      @prev="offset = Math.max(0, offset - data.limit)"
      @next="offset = data.nextOffset ?? offset"
    />
    <form
      v-if="pickerOpen && canManage && !archived"
      class="edu-form"
      @submit.prevent="save(true)"
    >
      <EducationGroupPicker
        id="education-link-target"
        v-model="target"
        :label="t('education.linkGroup')"
        :exclude-id="groupId"
        :disabled="busy || uncertain"
        @update:selection="selection = $event"
      />
      <div class="edu-form-actions">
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
      </div>
    </form>
    <EducationActionError
      v-if="!unlinkOpen"
      :error="actionError"
      :uncertain="uncertain"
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
      <EducationActionError
        :error="actionError"
        :uncertain="uncertain"
        @retry="reconcile"
      />
    </AppConfirmDialog>
  </AppPageSection>
</template>
