<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreProfile, type CoreOwnProfile } from '@/shared/api/core/profile';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useAdminOperation } from '../useAdminOperation';
import AppProfileAvatarField from '@/shared/ui/settings/AppProfileAvatarField.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';

const auth = useAdminAuthStore();
const { t } = useI18n();
const operation = useAdminOperation();
const fields = ['familyName', 'givenName', 'middleName', 'displayName', 'birthDate'] as const;
type Field = (typeof fields)[number];
const draft = ref<Record<Field, string> | null>(null);
const avatar = ref<string | null | undefined>();
const file = ref<File | null>(null);
const loading = ref(true);
const preparing = ref(false);
const saving = ref(false);
const error = ref('');
const done = ref(false);
const linked = computed(() => Boolean(auth.identity?.account.personId));
let submit: AbortController | undefined;
onBeforeUnmount(() => submit?.abort());

function reset(value: CoreOwnProfile): void {
  const person = value.person;
  draft.value = {
    familyName: person.familyName,
    givenName: person.givenName,
    middleName: person.middleName ?? '',
    displayName: person.displayName ?? '',
    birthDate: person.birthDate ?? '',
  };
  avatar.value = undefined;
  file.value = null;
  error.value = '';
  done.value = false;
}

const image = computed(() =>
  avatar.value === undefined ? auth.profile?.avatarBase64 : avatar.value,
);
const avatarSrc = computed(() => (image.value ? `data:image/jpeg;base64,${image.value}` : null));
const changes = computed(() => {
  const values = draft.value;
  const saved = auth.profile?.person;
  if (!values || !saved) return {};
  const patch = Object.fromEntries(
    fields.flatMap((field) => {
      const required = field === 'familyName' || field === 'givenName';
      const value = required ? values[field].trim() : values[field].trim() || null;
      return value === saved[field] ? [] : [[field, value]];
    }),
  );
  return avatar.value === undefined ? patch : { ...patch, avatarBase64: avatar.value };
});
const dirty = computed(() => preparing.value || Object.keys(changes.value).length > 0);
const canSave = computed(() => !preparing.value && Object.keys(changes.value).length > 0);
const { discardOpen, confirmDiscard } = useUnsavedChangesGuard(dirty);

async function load(): Promise<void> {
  loading.value = linked.value;
  if (!linked.value) return;
  const request = operation.begin();
  error.value = '';
  try {
    const value = await auth.loadProfile();
    if (operation.current(request)) reset(value);
  } catch (failure) {
    if (operation.current(request)) error.value = resolveErrorMessage(failure);
  } finally {
    if (operation.current(request)) loading.value = false;
  }
}

async function choose(files: File[]): Promise<void> {
  const selected = files[0];
  if (!selected || preparing.value || saving.value) return;
  preparing.value = true;
  done.value = false;
  error.value = '';
  const request = operation.begin();
  try {
    if (
      !['image/jpeg', 'image/png', 'image/webp'].includes(selected.type) ||
      selected.size > 8 * 1024 * 1024
    )
      throw new Error();
    const bitmap = await createImageBitmap(selected);
    try {
      if (!operation.current(request)) return;
      const canvas = document.createElement('canvas');
      canvas.width = canvas.height = 256;
      const context = canvas.getContext('2d');
      if (!context) throw new Error();
      const edge = Math.min(bitmap.width, bitmap.height);
      context.fillStyle = '#fff';
      context.fillRect(0, 0, canvas.width, canvas.height);
      context.drawImage(
        bitmap,
        (bitmap.width - edge) / 2,
        (bitmap.height - edge) / 2,
        edge,
        edge,
        0,
        0,
        canvas.width,
        canvas.height,
      );
      const data = canvas.toDataURL('image/jpeg', 0.85);
      if (!data.startsWith('data:image/jpeg;base64,')) throw new Error();
      avatar.value = data.slice('data:image/jpeg;base64,'.length);
      file.value = selected;
    } finally {
      bitmap.close();
    }
  } catch {
    if (operation.current(request)) error.value = t('coreProfile.avatarInvalid');
  } finally {
    if (operation.current(request)) preparing.value = false;
  }
}

function clearAvatar(): void {
  avatar.value = null;
  file.value = null;
  done.value = false;
}

async function save(): Promise<void> {
  if (!canSave.value || saving.value) return;
  const request = operation.begin();
  submit = new AbortController();
  saving.value = true;
  error.value = '';
  done.value = false;
  try {
    const value = await coreProfile.patch(changes.value, submit.signal);
    if (!operation.current(request)) return;
    auth.takeProfile(value);
    reset(value);
    done.value = true;
  } catch (failure) {
    if (operation.current(request)) error.value = resolveErrorMessage(failure);
  } finally {
    submit = undefined;
    if (operation.current(request)) saving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <AppSettingsSection
    :title="$t('coreProfile.personal')"
    :loading="loading"
    :loading-lines="5"
    :error="!draft ? error : undefined"
    :empty="!linked ? t('coreProfile.noPerson') : undefined"
    retry
    @retry="load"
  >
    <AppFormPage
      v-if="draft"
      class="core-personal__form"
      width="full"
      :submitting="saving"
      :submit-disabled="!canSave"
      :show-cancel="canSave"
      :action-error="error"
      :cancel-label="t('coreProfile.cancelChanges')"
      @submit="save"
      @cancel="auth.profile && reset(auth.profile)"
    >
      <AppProfileAvatarField
        class="core-personal__avatar"
        :src="avatarSrc"
        :model-value="file"
        :label="$t('coreProfile.chooseAvatar')"
        :hint="$t('coreProfile.avatarHint')"
        :busy="preparing"
        :disabled="saving"
        @select="choose"
        @clear="clearAvatar"
      >
        <template #remove>
          <AppButton
            v-if="image"
            variant="secondary"
            leading-icon="trash"
            :disabled="saving || preparing"
            @click="clearAvatar"
          >
            {{ $t('coreProfile.removeAvatar') }}
          </AppButton>
        </template>
      </AppProfileAvatarField>
      <div class="core-personal__fields app-settings-fields">
        <AppSettingsRow
          v-for="field in fields"
          :key="field"
          v-slot="{ labelId, describedBy }"
          :label="$t(`workbench.fields.${field}`)"
          :description="field === 'displayName' ? t('coreProfile.displayNameHint') : undefined"
          :label-for="`core-profile-${field}`"
          control-width="full"
        >
          <AppInput
            :id="`core-profile-${field}`"
            v-model="draft[field]"
            :label="$t(`workbench.fields.${field}`)"
            :aria-labelledby="labelId"
            :aria-describedby="describedBy"
            hide-label
            :type="field === 'birthDate' ? 'date' : 'text'"
            :maxlength="field === 'displayName' ? 255 : 120"
            :required="
              (field === 'familyName' || field === 'givenName') &&
              Boolean(auth.profile?.person[field])
            "
            :disabled="saving"
          />
        </AppSettingsRow>
        <AppSettingsRow
          v-slot="{ labelId }"
          :label="$t('workbench.fields.jobTitle')"
          label-for="core-profile-job-title"
          control-width="full"
        >
          <AppInput
            id="core-profile-job-title"
            :model-value="auth.profile?.person.jobTitle || '—'"
            :label="$t('workbench.fields.jobTitle')"
            :aria-labelledby="labelId"
            hide-label
            :hint="$t('coreProfile.jobTitleHint')"
            readonly
          />
        </AppSettingsRow>
      </div>
      <p
        v-if="done"
        role="status"
      >
        {{ $t('coreProfile.saved') }}
      </p>
    </AppFormPage>
    <AppUnsavedChangesDialog
      v-model="discardOpen"
      @discard="confirmDiscard"
    />
  </AppSettingsSection>
</template>
