<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AssessmentConstructor from '@/modules/activity/AssessmentConstructor.vue';
import { useActivityEditorSource } from '@/modules/activity/activityAccess';
import { actT } from '@/modules/activity/activityI18n';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { useI18n } from 'vue-i18n';
import type { ActivityItem } from '@/modules/activity/activityApi';
import { useEducationWorkspace } from '../workspace';
import { useTeacherActivityCatalog } from '../activityCatalog';

const props = defineProps<{
  assessmentId?: string;
}>();

const emit = defineEmits<{
  saved: [item: ActivityItem];
  published: [item: ActivityItem];
  cancel: [];
}>();

const route = useRoute();
const router = useRouter();
const workspace = useEducationWorkspace();
const catalog = useTeacherActivityCatalog();
const available = computed(() => catalog.has('platform-assessment'));
const { t } = useI18n();

const resolvedId = computed<string | undefined>(() => {
  if (props.assessmentId) return props.assessmentId;
  const param = route?.params?.id;
  return typeof param === 'string' && param !== '' ? param : undefined;
});
const { organization, source, denied } = useActivityEditorSource(
  () => (available.value ? workspace.organizationId : ''),
  () => resolvedId.value,
  'platform-assessment',
);
const error = computed(() => catalog.error.value ?? source.error.value);

function handleSaved(item: ActivityItem): void {
  emit('saved', item);
  if (!resolvedId.value && item?.id && router) {
    void router.replace({ name: 'education-assessment-edit', params: { id: item.id } });
  }
}

function handlePublished(item: ActivityItem): void {
  emit('published', item);
  if (!resolvedId.value && item?.id && router) {
    void router.replace({ name: 'education-assessment-edit', params: { id: item.id } });
  }
}

function handleDuplicated(newId: string): void {
  if (router) {
    void router.replace({ name: 'education-assessment-edit', params: { id: newId } });
  }
}

function handleCancel(): void {
  emit('cancel');
  if (router) {
    void router.push({ name: 'education-assessments' });
  }
}
</script>

<template>
  <AppPage
    v-if="denied || !available || !source.data.value"
    :loading="source.loading.value || (!available && catalog.loading.value)"
    :error-kind="denied ? 'access-denied' : resolvePageErrorKind(error)"
    :error="error && !denied ? resolveErrorMessage(error, actT('loadError')) : null"
    :empty="
      !workspace.organizationId
        ? t('workspace.noOrganization')
        : !available && !catalog.loading.value && !error
          ? actT('activityUnavailable')
          : null
    "
    @retry="catalog.error.value ? catalog.refresh() : source.refresh()"
  >
    <template #header>
      <AppPageHeader :title="resolvedId ? actT('editAssessment') : actT('createAssessment')" />
    </template>
  </AppPage>
  <AssessmentConstructor
    v-else
    :key="[organization, resolvedId].join(':')"
    :initial-activity="source.data.value.activity"
    :organization-id="organization"
    @saved="handleSaved"
    @published="handlePublished"
    @duplicated="handleDuplicated"
    @cancel="handleCancel"
  />
</template>
