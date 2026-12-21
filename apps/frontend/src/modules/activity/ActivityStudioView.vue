<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { useOrganizationMutation } from '@/shared/composables/useOrganizationResource';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { activityApi, type ActivityItem } from './activityApi';
import { useActivityEditorSource, useActivityWorkspace } from './activityAccess';
import { actT, activityCategoryLabel, activityStatusLabel } from './activityI18n';
import AssessmentConstructor from './AssessmentConstructor.vue';

const props = defineProps<{ activityId?: string }>();
const router = useRouter();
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
const selectedPlugin = ref('platform-assessment');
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
  source.data,
  (data) => {
    resetForm(data?.activity);
    selectedPlugin.value =
      data?.activity?.pluginCode ??
      (data?.plugins.find((plugin) => plugin.code === 'platform-assessment') ?? data?.plugins[0])
        ?.code ??
      '';
  },
  { flush: 'sync' },
);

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
}
const published = computed(() => savedActivity.value?.status === 'PUBLISHED');
const readOnly = computed(() => ['CLOSED', 'ARCHIVED'].includes(savedActivity.value?.status ?? ''));
const disabled = computed(
  () => denied.value || saving.value || uncertain.value || readOnly.value || loading.value,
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
    :loading="loading"
    :error-kind="denied ? 'access-denied' : resolvePageErrorKind(failure)"
    :error="failure && !denied ? resolveErrorMessage(failure, actT('loadError')) : null"
    :empty="
      !organization
        ? t('workspace.noOrganization')
        : !activityId && !plugins.length
          ? actT('pluginsUnavailable')
          : null
    "
    @retry="organization ? source.refresh() : context.refresh()"
  >
    <template #header>
      <AppPageHeader :title="actT('studioTitle')">
        <template
          v-if="savedActivity && !denied && selectedPlugin !== 'platform-assessment'"
          #status
        >
          {{ activityStatusLabel(savedActivity.status) }}
        </template>
      </AppPageHeader>
    </template>

    <AppDropdown
      v-if="!activityId"
      :model-value="selectedPlugin"
      :disabled="saving || uncertain || editor?.busy"
      :label="actT('pluginLabel')"
      :options="
        plugins.map((plugin) => ({
          value: plugin.code,
          label: `${plugin.title} (${activityCategoryLabel(plugin.category)})`,
        }))
      "
      @update:model-value="selectPlugin"
    />

    <AssessmentConstructor
      v-if="selectedPlugin === 'platform-assessment'"
      ref="editor"
      :key="[organization, activityId].join(':')"
      :initial-activity="source.data.value?.activity"
      :organization-id="organization"
      :heading-level="2"
      :show-back-button="false"
      @saved="onAssessmentSaved"
      @published="onAssessmentSaved"
      @duplicated="openSaved"
    />
    <AppFormPage
      v-else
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
