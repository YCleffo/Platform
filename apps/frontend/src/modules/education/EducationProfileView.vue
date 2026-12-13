<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue';
import AccountLocaleTimeSettings from '@/modules/admin/profile/AccountLocaleTimeSettings.vue';
import { coreAdminSession } from '@/core/admin/session';
import ThemePreferenceField from '@/app/appearance/ThemePreferenceField.vue';
import { SupersededOperationError } from '@/shared/api/errors';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppSettingsPage from '@/shared/ui/settings/AppSettingsPage.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationMutation, useEducationFeedback } from './resources';
import { useEducationI18n } from './i18n';
import AppAvatar from '@/shared/ui/surfaces/AppAvatar.vue';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const { issue } = useEducationFeedback();
const name = ref(workspace.header!.displayName ?? '');
const avatar = ref(workspace.header!.avatarFileId);
const avatarImage = useOrganizationResource(
  () => workspace.organizationId,
  (organization, signal) => {
    const id = workspace.header?.avatarFileId;
    return id ? educationApi.download(organization, id, signal) : Promise.resolve(null);
  },
  [() => workspace.header?.avatarFileId, () => workspace.revision],
);
const removeAvatar = ref(false);
const file = ref<File | null>(null);
const localError = ref('');
const saved = ref(false);
const reconciling = ref(false);
const preferencesDirty = ref(false);
const mutation = useEducationMutation();
const { busy, error, uncertain } = mutation;
const disabled = computed(() => busy.value || uncertain.value);
const profileDirty = computed(
  () =>
    name.value.trim() !== (workspace.header?.displayName ?? '') ||
    !!file.value ||
    removeAvatar.value,
);
const { discardOpen, confirmDiscard } = useUnsavedChangesGuard(
  computed(() => profileDirty.value || preferencesDirty.value),
);
const actionError = computed(() =>
  uncertain.value
    ? t('education.uncertain')
    : localError.value || (error.value ? issue(error.value) : null),
);
let active = true;
onScopeDispose(() => {
  active = false;
});

watch(
  [name, file, removeAvatar],
  () => {
    saved.value = false;
  },
  { flush: 'sync' },
);

function resetProfileDraft(): void {
  name.value = workspace.header!.displayName ?? '';
  avatar.value = workspace.header!.avatarFileId;
  removeAvatar.value = false;
  file.value = null;
}

async function save(): Promise<void> {
  localError.value = '';
  saved.value = false;
  if (file.value && file.value.size > 2 * 1024 * 1024) {
    localError.value = t('education.avatarFileHint');
    return;
  }
  const organization = workspace.organizationId;
  const revision = workspace.revision;
  const epoch = coreAdminSession.epoch();
  const displayName = name.value.trim() || null;
  const avatarFileId = removeAvatar.value ? null : avatar.value;
  const selectedFile = file.value;
  await mutation.run(
    async () => {
      const uploaded = selectedFile
        ? await educationApi.upload(organization, selectedFile, undefined, true)
        : null;
      if (!active || workspace.revision !== revision || coreAdminSession.epoch() !== epoch)
        throw new SupersededOperationError();
      return educationApi.saveProfile(organization, displayName, uploaded?.id ?? avatarFileId);
    },
    (result) => {
      workspace.header = result;
      resetProfileDraft();
      saved.value = true;
    },
  );
}

async function reconcile(): Promise<void> {
  if (reconciling.value) return;
  const revision = workspace.revision;
  reconciling.value = true;
  try {
    await workspace.refreshHeader('reconcileProfile');
    if (active && revision === workspace.revision && !workspace.headerError && workspace.header) {
      uncertain.value = false;
      error.value = null;
      resetProfileDraft();
    }
  } finally {
    reconciling.value = false;
  }
}
</script>
<template>
  <AppSettingsPage
    :title="t('navigation.profile')"
    active="profile"
    :items="[]"
    :label="t('navigation.profile')"
    :save-state="saved ? 'saved' : 'idle'"
  >
    <AppSettingsSection :title="t('education.profile')">
      <AppFormPage
        width="full"
        :action-error="actionError"
        :submitting="busy"
        :submit-disabled="uncertain"
        :unsaved="profileDirty && !busy"
        :show-cancel="false"
        :submit-label="t('education.save')"
        @submit="save"
      >
        <AppAvatar
          :src="avatarImage.data.value"
          :name="workspace.header?.displayName"
          :label="t('education.avatar')"
          size="l"
        />
        <AppSettingsRow
          v-slot="{ labelId }"
          :label="t('education.displayName')"
          label-for="education-display-name"
          control-width="full"
        >
          <AppInput
            id="education-display-name"
            v-model="name"
            :label="t('education.displayName')"
            :aria-labelledby="labelId"
            hide-label
            :maxlength="160"
            :disabled="disabled"
          />
        </AppSettingsRow>
        <AppFileDropzone
          v-model="file"
          compact
          accept="image/png,image/jpeg,image/webp"
          :label="t('education.avatar')"
          :hint="t('education.avatarFileHint')"
          :disabled="disabled"
          :busy="busy"
        />
        <AppCheckbox
          v-if="avatar"
          id="education-remove-avatar"
          v-model="removeAvatar"
          :label="t('education.removeAvatar')"
          :disabled="disabled"
        />
        <AppButton
          v-if="uncertain"
          type="button"
          leading-icon="restart"
          :loading="reconciling"
          @click="reconcile"
        >
          {{ t('education.refresh') }}
        </AppButton>
      </AppFormPage>
    </AppSettingsSection>
    <AccountLocaleTimeSettings
      v-model:dirty="preferencesDirty"
      locale-id="education-language"
      timezone-id="education-timezone"
      @saved="workspace.refreshHeader('settings')"
    />
    <AppSettingsSection :title="t('education.appearance')">
      <ThemePreferenceField />
    </AppSettingsSection>
  </AppSettingsPage>
  <AppUnsavedChangesDialog
    v-model="discardOpen"
    @discard="confirmDiscard"
  />
</template>
