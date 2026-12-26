<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { useOrganizationMutation } from '@/shared/composables/useOrganizationResource';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { activityApi, type ActivityItem } from './activityApi';
import {
  useActivityEditorSource,
  useActivityModuleChanges,
  useActivityWorkspace,
} from './activityAccess';
import { actT, activityModuleLabel, activityStatusLabel } from './activityI18n';
import AssessmentConstructor from './AssessmentConstructor.vue';

const props = defineProps<{ activityId?: string }>();
const router = useRouter();
const route = useRoute();
const { t } = useI18n();
const { organizationId, context } = useActivityWorkspace();
const { organization, source, denied } = useActivityEditorSource(
  () => organizationId.value,
  () => props.activityId,
);
const plugins = computed(() => source.data.value?.plugins ?? []);
const loading = computed(() => context.loading.value || source.loading.value);
const failure = computed(() => context.error.value ?? source.error.value);
const mutation = useOrganizationMutation(
  () => (denied.value ? '' : organization.value),
  () => props.activityId,
);
const { busy: saving, uncertain, error: saveError } = mutation;
const editor = ref<InstanceType<typeof AssessmentConstructor>>();
const selectedPlugin = ref('');
const constructorPlugin = computed(() => {
  const code = selectedPlugin.value;
  return code === 'platform-assessment' || code === 'platform-quiz' ? code : undefined;
});
const requestedPlugin = computed(() =>
  typeof route.query.plugin === 'string' ? route.query.plugin : '',
);
const unavailable = computed(
  () =>
    (source.error.value instanceof ApiError && source.error.value.code === 'module_unavailable') ||
    (!props.activityId &&
      !!source.data.value &&
      !!(selectedPlugin.value || requestedPlugin.value) &&
      !plugins.value.some(
        (plugin) => plugin.code === (selectedPlugin.value || requestedPlugin.value),
      )),
);
const suspended = computed(
  () => !!selectedPlugin.value && (unavailable.value || source.loading.value),
);
const savedActivity = shallowRef<ActivityItem>();
const submitted = ref(false);
const saved = ref(false);

function values(item?: ActivityItem) {
  return {
    title: item?.title ?? '',
    description: item?.description ?? '',
    timeLimit: item?.timeLimitSeconds == null ? '' : String(item.timeLimitSeconds),
    passingScore: String(item?.passingScorePercent ?? 60),
  };
}
const form = ref(values());
function resetForm(item?: ActivityItem) {
  submitted.value = false;
  saved.value = false;
  savedActivity.value = item;
  form.value = values(item);
  saveError.value = null;
}
watch(
  [organization, coreAdminSessionEpoch, () => props.activityId],
  () => {
    selectedPlugin.value = '';
    resetForm();
  },
  { flush: 'sync' },
);
watch(
  source.data,
  (data) => {
    if (!data || selectedPlugin.value) return;
    selectedPlugin.value =
      data.activity?.pluginCode ??
      (requestedPlugin.value
        ? data.plugins.find((plugin) => plugin.code === requestedPlugin.value)?.code
        : (data.plugins.find((plugin) => plugin.code === 'platform-assessment') ?? data.plugins[0])
            ?.code) ??
      '';
    resetForm(data.activity);
  },
  { flush: 'sync' },
);
useActivityModuleChanges(organization, (code) => {
  if (!props.activityId || !code || !selectedPlugin.value || code === selectedPlugin.value)
    void source.refresh();
});

const dirty = computed(
  () => JSON.stringify(form.value) !== JSON.stringify(values(savedActivity.value)),
);
const { requestDiscard, discardOpen, confirmDiscard } = useUnsavedChangesGuard(dirty);
async function selectPlugin(code: string | string[]) {
  if (typeof code !== 'string' || editor.value?.busy) return;
  if (code === selectedPlugin.value || props.activityId || saving.value || uncertain.value) return;
  if (editor.value ? !(await editor.value.requestDiscard()) : !(await requestDiscard())) return;
  resetForm();
  selectedPlugin.value = code;
  if (requestedPlugin.value) void router.replace({ query: { ...route.query, plugin: code } });
}
const published = computed(() => savedActivity.value?.status === 'PUBLISHED');
const readOnly = computed(() => ['CLOSED', 'ARCHIVED'].includes(savedActivity.value?.status ?? ''));
const disabled = computed(
  () =>
    denied.value ||
    saving.value ||
    uncertain.value ||
    readOnly.value ||
    loading.value ||
    unavailable.value,
);
function integerInRange(value: string, min: number, max: number) {
  const numeric = Number(value);
  return value !== '' && Number.isInteger(numeric) && numeric >= min && numeric <= max;
}
const issues = computed(() => ({
  title: form.value.title.trim() ? '' : actT('titleRequired'),
  timeLimit:
    form.value.timeLimit && !integerInRange(form.value.timeLimit, 30, 14400)
      ? actT('invalidTimeLimit')
      : '',
  passingScore: integerInRange(form.value.passingScore, 0, 100) ? '' : actT('invalidPassingScore'),
}));

function openSaved(id: string) {
  void router.replace({ name: 'universal-activity-studio-edit', params: { activityId: id } });
}
function onAssessmentSaved(item: ActivityItem) {
  if (!props.activityId) openSaved(item.id);
}

async function saveActivity(publish: boolean): Promise<void> {
  if (disabled.value || !organization.value || (!publish && published.value)) return;
  submitted.value = true;
  if (Object.values(issues.value).some(Boolean)) return;
  // This form edits metadata only. Omitted content and settings stay on the active version.
  const payload = {
    title: form.value.title.trim(),
    description: form.value.description.trim(),
    timeLimitSeconds: form.value.timeLimit ? Number(form.value.timeLimit) : null,
    passingScorePercent: Number(form.value.passingScore),
    publish,
  };
  await mutation.run(
    () =>
      props.activityId
        ? activityApi.updateActivity(organization.value, props.activityId, {
            ...payload,
            expectedUpdatedAt: savedActivity.value?.updatedAt,
          })
        : activityApi.createActivity(organization.value, {
            ...payload,
            pluginCode: selectedPlugin.value,
          }),
    (result) => {
      resetForm(result);
      saved.value = true;
      if (!props.activityId) openSaved(result.id);
    },
  );
}
</script>

<template>
  <AppPage
    width="wide"
    :loading="loading && !suspended"
    :error-kind="denied ? 'access-denied' : unavailable ? undefined : resolvePageErrorKind(failure)"
    :error="
      failure && !denied && !unavailable ? resolveErrorMessage(failure, actT('loadError')) : null
    "
    :empty="
      !organization
        ? t('workspace.noOrganization')
        : suspended
          ? null
          : unavailable
            ? actT('activityUnavailable')
            : !activityId && !plugins.length
              ? actT('pluginsUnavailable')
              : null
    "
    @retry="organization ? source.refresh() : context.refresh()"
  >
    <template #header>
      <AppPageHeader :title="actT('studioTitle')">
        <template
          v-if="savedActivity && !denied && !constructorPlugin && !suspended"
          #status
        >
          {{ activityStatusLabel(savedActivity.status) }}
        </template>
      </AppPageHeader>
    </template>

    <AppContentState
      v-if="suspended"
      :loading="loading"
      :empty="unavailable ? actT('activityUnavailable') : null"
    />
    <AppDropdown
      v-if="!activityId && !suspended"
      :model-value="selectedPlugin"
      :disabled="saving || uncertain || editor?.busy"
      :label="actT('pluginLabel')"
      :options="
        plugins.map((plugin) => ({
          value: plugin.code,
          label: activityModuleLabel(plugin.code),
        }))
      "
      @update:model-value="selectPlugin"
    />

    <AssessmentConstructor
      v-if="constructorPlugin"
      ref="editor"
      :key="[organization, activityId, constructorPlugin].join(':')"
      :plugin-code="constructorPlugin"
      :initial-activity="savedActivity"
      :suspended="suspended"
      :organization-id="organization"
      :heading-level="2"
      :show-back-button="false"
      @saved="onAssessmentSaved"
      @published="onAssessmentSaved"
      @duplicated="openSaved"
    />
    <AppFormPage
      v-else-if="!suspended"
      width="full"
      :unsaved="dirty"
      :submitting="saving"
      :native-validation="false"
      :show-actions="!readOnly"
      :show-cancel="false"
      :action-error="
        saveError && !uncertain ? resolveErrorMessage(saveError, actT('saveError')) : null
      "
      :uncertain="uncertain ? actT('activityUncertain') : null"
      :success="
        saved && savedActivity && !dirty
          ? savedActivity.title + ' · ' + activityStatusLabel(savedActivity.status)
          : null
      "
      @submit="saveActivity(false)"
    >
      <div class="uact-studio__form">
        <AppInput
          id="uact-title"
          v-model="form.title"
          :label="actT('titleLabel')"
          :disabled="disabled"
          :error="submitted ? issues.title : ''"
          required
        />
        <AppInput
          id="uact-desc"
          v-model="form.description"
          :label="t('common.description')"
          :disabled="disabled"
        />
        <AppInput
          id="uact-tl"
          v-model="form.timeLimit"
          :label="actT('timeLimitSec')"
          :disabled="disabled"
          :error="submitted ? issues.timeLimit : ''"
          type="number"
          :min="30"
          :max="14400"
        />
        <AppInput
          id="uact-pass"
          v-model="form.passingScore"
          :label="actT('passingScorePct')"
          :disabled="disabled"
          :error="submitted ? issues.passingScore : ''"
          type="number"
          :min="0"
          :max="100"
          required
        />
      </div>
      <template #actions>
        <AppButton
          v-if="!published"
          type="submit"
          variant="secondary"
          :disabled="disabled"
        >
          {{ actT('saveDraft') }}
        </AppButton>
        <AppButton
          type="button"
          :disabled="disabled"
          @click="saveActivity(true)"
        >
          {{ published ? actT('publishNewVersion') : actT('publish') }}
        </AppButton>
      </template>
    </AppFormPage>
  </AppPage>
  <AppUnsavedChangesDialog
    v-model="discardOpen"
    @discard="confirmDiscard"
  />
</template>

<style scoped>
.uact-studio__form {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
  gap: var(--space-12);
}
</style>
