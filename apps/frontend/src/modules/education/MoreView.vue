<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { ref } from 'vue';
import { coreAccount } from '@/shared/api/core/account';
import ThemePreferenceField from '@/app/appearance/ThemePreferenceField.vue';
import { applyAccountLocale, setLocale } from '@/shared/i18n';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import {
  teacherCourseLinks,
  teacherResourceLinks,
  teacherWorkspaceLinks,
} from './secondaryNavigation';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationMutation, useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import EducationAvatar from './EducationAvatar.vue';
const workspace = useEducationWorkspace();
const { t } = useEducationI18n();
const issue = useEducationError();
const name = ref(workspace.header!.displayName ?? '');
const avatar = ref(workspace.header!.avatarFileId);
const removeAvatar = ref(false);
const file = ref<File | null>(null);
const locale = ref(workspace.header!.locale.toLowerCase().startsWith('ru') ? 'ru-RU' : 'en-US');
const timezone = ref(workspace.header!.timezone);
const localError = ref('');
const saved = ref(false);
const mutation = useEducationMutation();
const { busy, error, uncertain } = mutation;
async function save(): Promise<void> {
  localError.value = '';
  saved.value = false;
  if (file.value && file.value.size > 2 * 1024 * 1024) {
    localError.value = t('education.avatarFileHint');
    return;
  }
  await mutation.run(
    async () => {
      const uploaded = file.value
        ? await educationApi.upload(workspace.organizationId, file.value, undefined, true)
        : null;
      return educationApi.saveProfile(
        workspace.organizationId,
        name.value.trim() || null,
        uploaded?.id ?? (removeAvatar.value ? null : avatar.value),
      );
    },
    (result) => {
      workspace.header = result;
      avatar.value = result.avatarFileId;
      removeAvatar.value = false;
      file.value = null;
      saved.value = true;
    },
  );
}
async function savePreferences(): Promise<void> {
  saved.value = false;
  localError.value = '';
  try {
    new Intl.DateTimeFormat('en', { timeZone: timezone.value });
  } catch {
    localError.value = t('education.invalid');
    return;
  }
  const requestedLocale = locale.value;
  const languageChanged =
    requestedLocale !==
    (workspace.header!.locale.toLowerCase().startsWith('ru') ? 'ru-RU' : 'en-US');
  await mutation.run(
    () => coreAccount.patchPreferences({ locale: requestedLocale, timezone: timezone.value }),
    async (result) => {
      applyAccountLocale(result.locale);
      if (languageChanged) setLocale(requestedLocale === 'ru-RU' ? 'ru' : 'en');
      await workspace.refreshHeader(true);
      saved.value = true;
    },
  );
}
async function reconcile(): Promise<void> {
  await workspace.refreshHeader();
  if (!workspace.headerError && workspace.header) {
    uncertain.value = false;
    error.value = null;
    name.value = workspace.header.displayName ?? '';
    avatar.value = workspace.header.avatarFileId;
    locale.value = workspace.header.locale.toLowerCase().startsWith('ru') ? 'ru-RU' : 'en-US';
    timezone.value = workspace.header.timezone;
  }
}
</script>
<template>
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="t('education.more')"
      />
    </template>
    <AppPageSection :title="t('menus.tools')">
      <nav
        class="edu-toolbar"
        :aria-label="t('menus.tools')"
      >
        <RouterLink
          v-for="link in [...teacherCourseLinks, ...teacherResourceLinks, ...teacherWorkspaceLinks]"
          :key="link.route"
          class="edu-link"
          :to="{ name: link.route }"
        >
          {{ t(link.label) }}
        </RouterLink>
      </nav>
    </AppPageSection>
    <p
      v-if="error || localError"
      class="edu-error"
      role="alert"
    >
      {{ localError || (uncertain ? t('education.uncertain') : issue(error)) }}
    </p>
    <AppButton
      :label="t('education.refresh')"
      v-if="uncertain"
      type="button"
      @click="reconcile"
      variant="soft"
      tooltip
    >
      <AppIcon
        name="restart"
        :size="18"
      />
    </AppButton>
    <p
      v-if="saved"
      class="edu-filter-summary"
      role="status"
    >
      {{ t('education.saved') }}
    </p>
    <AppSettingsSection :title="t('education.profile')">
      <form
        class="edu-form"
        @submit.prevent="save"
      >
        <EducationAvatar />
        <AppInput
          id="education-display-name"
          v-model="name"
          :label="t('education.displayName')"
          :maxlength="160"
          :disabled="busy || uncertain"
        />
        <AppFileDropzone
          v-model="file"
          compact
          accept="image/png,image/jpeg,image/webp"
          :label="t('education.avatar')"
          :hint="t('education.avatarFileHint')"
          :disabled="busy || uncertain"
          :busy="busy"
        />
        <AppCheckbox
          v-if="avatar"
          id="education-remove-avatar"
          v-model="removeAvatar"
          :label="t('education.removeAvatar')"
          :disabled="busy || uncertain"
        />
        <div class="edu-form-actions">
          <AppButton
            leading-icon="check"
            type="submit"
            :disabled="busy || uncertain"
            variant="primary"
          >
            {{ t('education.save') }}
          </AppButton>
        </div>
      </form>
    </AppSettingsSection>
    <AppSettingsSection :title="t('education.language')">
      <form
        class="edu-form"
        @submit.prevent="savePreferences"
      >
        <AppDropdown
          id="education-language"
          v-model="locale"
          :label="t('education.language')"
          show-label
          :options="[
            { value: 'ru-RU', label: 'Русский' },
            { value: 'en-US', label: 'English' },
          ]"
          :disabled="busy || uncertain"
        />
        <AppInput
          id="education-timezone"
          v-model="timezone"
          :label="t('education.timezone')"
          required
          :disabled="busy || uncertain"
        />
        <div class="edu-form-actions">
          <AppButton
            leading-icon="check"
            type="submit"
            :disabled="busy || uncertain"
            variant="primary"
          >
            {{ t('education.save') }}
          </AppButton>
        </div>
      </form>
    </AppSettingsSection>
    <AppSettingsSection :title="t('education.appearance')">
      <ThemePreferenceField />
    </AppSettingsSection>
  </AppPage>
</template>
