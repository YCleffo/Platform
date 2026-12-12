<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import type { CorePreferences } from '@/shared/api/core/account';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppLanguageSetting from '@/shared/ui/settings/AppLanguageSetting.vue';
import AppSettingsRow from '@/shared/ui/settings/AppSettingsRow.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';

const props = defineProps<{ headingLevel?: 2 | 3; localeId?: string; timezoneId?: string }>();
const dirtyModel = defineModel<boolean>('dirty', { default: false });
const emit = defineEmits<{ saved: [value: CorePreferences] }>();
const { t } = useI18n();
const auth = useAdminAuthStore();
const id = useId();
const localeId = computed(() => props.localeId ?? `${id}-locale`);
const timezoneId = computed(() => props.timezoneId ?? `${id}-timezone`);
const draft = ref<CorePreferences | null>(null);
const error = ref('');
const saved = ref(false);

function discard(): void {
  const identity = auth.identity;
  draft.value = identity ? { locale: identity.locale, timezone: identity.timezone } : null;
  error.value = '';
  saved.value = false;
}

watch(() => auth.identity, discard, { immediate: true, flush: 'sync' });
watch(
  draft,
  () => {
    saved.value = false;
    error.value = '';
  },
  { deep: true, flush: 'sync' },
);

const patch = computed<Partial<CorePreferences>>(() => {
  const changes: Partial<CorePreferences> = {};
  if (auth.identity && draft.value) {
    for (const key of ['locale', 'timezone'] as const) {
      if (auth.identity[key] !== draft.value[key]) changes[key] = draft.value[key];
    }
  }
  return changes;
});
const hasChanges = computed(() => Object.keys(patch.value).length > 0);
watch(
  hasChanges,
  (value) => {
    dirtyModel.value = value;
  },
  { flush: 'sync' },
);

const locale = computed({
  get: () => draft.value?.locale ?? null,
  set: (value: string | null) => {
    if (draft.value) draft.value.locale = value;
  },
});
const timezone = computed({
  get: () => draft.value?.timezone ?? 'default',
  set: (value: string | string[]) => {
    if (draft.value && typeof value === 'string')
      draft.value.timezone = value === 'default' ? null : value;
  },
});
const browserTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
const knownTimezones = (
  Intl as typeof Intl & { supportedValuesOf?: (key: 'timeZone') => string[] }
).supportedValuesOf?.('timeZone') ?? [
  'Europe/Moscow',
  'Asia/Yekaterinburg',
  'America/New_York',
  'Europe/London',
];
const timezoneOptions = computed(() => {
  const current = auth.identity?.timezone;
  const choices = new Set(['UTC', browserTimezone, ...knownTimezones]);
  if (current) choices.add(current);
  return [
    { value: 'default', label: t('coreProfile.defaultValue') },
    ...Array.from(choices)
      .sort()
      .map((value) => ({ value, label: value.replaceAll('_', ' ') })),
  ];
});

let active = true;
onBeforeUnmount(() => {
  active = false;
});

async function save(): Promise<void> {
  const session = auth.identity?.sessionId;
  if (!session || !hasChanges.value || auth.preferencesSaving) return;
  error.value = '';
  saved.value = false;
  try {
    const result = await auth.savePreferences(patch.value);
    if (active && auth.identity?.sessionId === session) {
      saved.value = true;
      emit('saved', result);
    }
  } catch (issue) {
    if (active && auth.identity?.sessionId === session) error.value = resolveErrorMessage(issue);
  }
}
</script>

<template>
  <AppSettingsSection
    v-if="draft"
    :title="t('coreProfile.languageTime')"
    :heading-level="props.headingLevel"
  >
    <AppFormPage
      width="full"
      :submitting="auth.preferencesSaving"
      :submit-disabled="!hasChanges"
      :show-cancel="hasChanges"
      :submit-label="t('coreProfile.savePreferences')"
      :cancel-label="t('coreProfile.cancelChanges')"
      :action-error="error"
      @submit="save"
      @cancel="discard"
    >
      <div class="account-locale-time-settings__fields">
        <AppLanguageSetting
          :id="localeId"
          v-model="locale"
          :label="t('coreProfile.language')"
          :default-label="t('coreProfile.defaultValue')"
          :retained-value="auth.identity?.locale"
          :disabled="auth.preferencesSaving"
          regional-tags
        />
        <AppSettingsRow
          :label="t('coreProfile.timezone')"
          :label-for="timezoneId"
          control-width="full"
        >
          <AppDropdown
            :id="timezoneId"
            v-model="timezone"
            :label="t('coreProfile.timezone')"
            :options="timezoneOptions"
            :disabled="auth.preferencesSaving"
            searchable
          />
        </AppSettingsRow>
      </div>
      <AppButton
        class="account-locale-time-settings__browser-zone"
        variant="secondary"
        :disabled="auth.preferencesSaving"
        @click="timezone = browserTimezone"
      >
        {{ t('coreProfile.useBrowserTimezone', { timezone: browserTimezone }) }}
      </AppButton>
      <p
        v-if="saved"
        role="status"
      >
        {{ t('coreProfile.saved') }}
      </p>
    </AppFormPage>
  </AppSettingsSection>
</template>

<style scoped>
.account-locale-time-settings__fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
  gap: var(--space-16);
}

.account-locale-time-settings__browser-zone {
  justify-self: start;
}
</style>
