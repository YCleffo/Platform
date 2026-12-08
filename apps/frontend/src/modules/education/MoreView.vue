<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { ref } from 'vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAccount } from '@/shared/api/core/account';
import { useTheme } from '@/app/theme';
import { applyAccountLocale, setLocale } from '@/shared/i18n';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationMutation, useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import EducationAvatar from './EducationAvatar.vue';
const workspace = useEducationWorkspace();
const auth = useAdminAuthStore();
const { t } = useEducationI18n();
const issue = useEducationError();
const { theme, setTheme } = useTheme();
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
        :description="t('education.settingsDescription')"
      >
        <template #actions>
          <AppButton
            type="button"
            variant="soft"
            @click="auth.logout()"
          >
            {{ t('education.signOut') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <nav
      class="edu-toolbar"
      :aria-label="t('education.more')"
    >
      <AppButton
        to="/programs"
        variant="soft"
      >
        {{ t('education.programs') }}
      </AppButton>
      <AppButton
        to="/homework"
        variant="soft"
      >
        {{ t('education.homework') }}
      </AppButton>
      <AppButton
        to="/messages"
        variant="soft"
      >
        {{ t('education.messages') }}
      </AppButton>
      <AppButton
        to="/materials"
        variant="soft"
      >
        {{ t('education.materials') }}
      </AppButton>
      <AppButton
        to="/search"
        variant="soft"
      >
        {{ t('nav.search') }}
      </AppButton>
      <AppButton
        to="/workspace"
        variant="soft"
      >
        {{ t('nav.workspace') }}
      </AppButton>
      <AppButton
        to="/trash"
        variant="soft"
      >
        {{ t('nav.trash') }}
      </AppButton>
      <AppButton
        to="/assessments"
        variant="soft"
      >
        {{ t('education.assessments') }}
      </AppButton>
      <AppButton
        to="/notifications"
        variant="soft"
      >
        {{ t('education.notifications') }}
      </AppButton>
      <AppButton
        to="/attention"
        variant="soft"
      >
        {{ t('education.attention') }}
      </AppButton>
    </nav>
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
    <AppPageSection
      :title="t('education.profile')"
      :description="t('education.profileDescription')"
    >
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
            type="submit"
            :disabled="busy || uncertain"
            variant="primary"
          >
            {{ t('education.save') }}
          </AppButton>
        </div>
      </form>
    </AppPageSection>
    <AppPageSection
      :title="t('education.language')"
      :description="t('education.languageDescription')"
    >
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
            type="submit"
            :disabled="busy || uncertain"
            variant="primary"
          >
            {{ t('education.save') }}
          </AppButton>
        </div>
      </form>
    </AppPageSection>
    <AppPageSection
      :title="t('education.appearance')"
      :description="t('education.appearanceDescription')"
    >
      <div class="edu-toolbar">
        <AppButton
          type="button"
          :aria-pressed="theme === 'light'"
          variant="soft"
          @click="setTheme('light')"
        >
          {{ t('education.light') }}
        </AppButton>
        <AppButton
          type="button"
          :aria-pressed="theme === 'dark'"
          variant="soft"
          @click="setTheme('dark')"
        >
          {{ t('education.dark') }}
        </AppButton>
      </div>
    </AppPageSection>
  </AppPage>
</template>
