<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import AccountLocaleTimeSettings from './AccountLocaleTimeSettings.vue';
import { useCoreAccountSettings } from '@/core/admin/accountSettingsStore';
import { useCorePresence } from '@/core/admin/presenceStore';
import { useAdminOperation } from '../useAdminOperation';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import {
  changedSettings,
  copySettings,
  resetSettings,
  type ProfileSettings,
} from './profileSettings';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSettingsSwitchRow from '@/shared/ui/settings/AppSettingsSwitchRow.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';

const store = useCoreAccountSettings();
const presence = useCorePresence();
const settingsGuard = useAdminOperation();
const form = ref<ProfileSettings | null>(null);
const savedSettings = ref<ProfileSettings | null>(null);
const prefDirty = ref(false);
const settingsLoading = ref(true);
const settingsSaving = ref(false);
const settingsError = ref('');
const settingsSuccess = ref('');
const resetOpen = ref(false);
watch(
  form,
  () => {
    settingsSuccess.value = '';
  },
  { deep: true, flush: 'sync' },
);
const settingsDirty = computed(
  () =>
    form.value !== null &&
    savedSettings.value !== null &&
    Object.keys(changedSettings(savedSettings.value, form.value)).length > 0,
);
const { discardOpen, confirmDiscard } = useUnsavedChangesGuard(
  computed(() => prefDirty.value || settingsDirty.value),
);
async function loadSettings(): Promise<void> {
  const request = settingsGuard.begin();
  settingsLoading.value = true;
  settingsError.value = '';
  try {
    const result = await store.load();
    if (settingsGuard.current(request)) {
      savedSettings.value = copySettings(result.settings);
      form.value = copySettings(result.settings);
    }
  } catch (error) {
    if (settingsGuard.current(request)) settingsError.value = resolveErrorMessage(error);
  } finally {
    if (settingsGuard.current(request)) settingsLoading.value = false;
  }
}
async function saveSettings(reset = false): Promise<void> {
  if (
    settingsSaving.value ||
    !form.value ||
    !savedSettings.value ||
    (!reset && !settingsDirty.value)
  )
    return;
  const patch = reset ? resetSettings : changedSettings(savedSettings.value, form.value);
  const request = settingsGuard.begin();
  settingsSaving.value = true;
  settingsError.value = '';
  settingsSuccess.value = '';
  try {
    const result = await store.patch(patch);
    if (settingsGuard.current(request)) {
      form.value = copySettings(result.settings);
      savedSettings.value = copySettings(result.settings);
      resetOpen.value = false;
      settingsSuccess.value = reset ? 'coreProfile.resetDone' : 'coreProfile.saved';
    }
  } catch (error) {
    if (settingsGuard.current(request)) settingsError.value = resolveErrorMessage(error);
  } finally {
    if (settingsGuard.current(request)) settingsSaving.value = false;
  }
}
onMounted(loadSettings);

function discardSettings(): void {
  if (savedSettings.value) form.value = copySettings(savedSettings.value);
  settingsError.value = '';
}

function openReset(): void {
  settingsError.value = '';
  resetOpen.value = true;
}
</script>
<template>
  <AppPage
    class="core-preferences"
    embedded
  >
    <AccountLocaleTimeSettings
      v-model:dirty="prefDirty"
      :heading-level="3"
      locale-id="core-profile-locale"
      timezone-id="core-profile-timezone"
    />
    <AppSettingsSection
      :title="$t('coreProfile.preferences')"
      :heading-level="3"
      :loading="settingsLoading"
      :loading-lines="6"
      :error="!form ? settingsError : undefined"
      retry
      @retry="loadSettings"
    >
      <template
        v-if="form && !settingsLoading"
        #actions
      >
        <AppButton
          variant="secondary"
          :disabled="settingsSaving"
          @click="openReset"
        >
          {{ $t('coreProfile.resetSettings') }}
        </AppButton>
      </template>
      <AppFormPage
        v-if="form"
        class="core-preferences__settings"
        width="full"
        :submitting="settingsSaving"
        :submit-disabled="!settingsDirty"
        :show-cancel="settingsDirty"
        :submit-label="$t('coreProfile.saveSettings')"
        :cancel-label="$t('coreProfile.cancelChanges')"
        :action-error="resetOpen ? undefined : settingsError"
        @submit="saveSettings(false)"
        @cancel="discardSettings"
      >
        <div class="app-settings-fields">
          <AppSettingsSection
            :title="$t('coreProfile.interface')"
            :heading-level="4"
            :surface="false"
          >
            <AppSettingsSwitchRow
              id="core-profile-animations"
              v-model="form.interface.animations"
              :label="$t('coreProfile.animations')"
              :disabled="settingsSaving"
            />
            <AppSettingsSwitchRow
              id="core-profile-transparency"
              v-model="form.interface.transparency"
              :label="$t('coreProfile.transparency')"
              :disabled="settingsSaving"
            />
            <RouterLink :to="{ name: 'admin-interface-appearance' }">
              {{ $t('coreProfile.browserAppearance') }}
            </RouterLink>
          </AppSettingsSection>
          <AppSettingsSection
            :title="$t('coreProfile.notifications')"
            :heading-level="4"
            :surface="false"
          >
            <AppSettingsSwitchRow
              v-for="key in ['browser', 'sound', 'email'] as const"
              :id="`core-profile-${key}`"
              :key="key"
              v-model="form.notifications[key]"
              :label="$t(`coreProfile.channel_${key}`)"
              :disabled="settingsSaving"
            />
          </AppSettingsSection>
          <AppSettingsSection
            :title="$t('coreProfile.privacy')"
            :heading-level="4"
            :surface="false"
          >
            <p role="status">{{ $t(`corePresence.${presence.state}`) }}</p>
            <AppSettingsSwitchRow
              id="core-profile-online"
              v-model="form.privacy.show_online_status"
              :label="$t('coreProfile.showOnline')"
              :disabled="settingsSaving"
            />
          </AppSettingsSection>
        </div>
        <p
          v-if="settingsSuccess"
          role="status"
        >
          {{ $t(settingsSuccess) }}
        </p>
      </AppFormPage>
    </AppSettingsSection>
    <template #overlays>
      <AppConfirmDialog
        v-model="resetOpen"
        :title="$t('coreProfile.resetSettings')"
        :description="$t('coreProfile.resetHint')"
        :confirm-label="$t('coreProfile.resetSettings')"
        :busy="settingsSaving"
        @confirm="saveSettings(true)"
      >
        <p
          v-if="settingsError"
          role="alert"
        >
          {{ settingsError }}
        </p>
      </AppConfirmDialog>
      <AppUnsavedChangesDialog
        v-model="discardOpen"
        @discard="confirmDiscard"
      />
    </template>
  </AppPage>
</template>
