<script setup lang="ts">
import { useEducationFeedback } from '../resources';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { studentSession } from './session';
import { activityApi } from '../activityApi';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { useEducationI18n } from '../i18n';
import AchievementList from '../AchievementList.vue';
const { stateError } = useEducationFeedback();

const { t } = useEducationI18n();
const { data, loading, error, refresh } = useOrganizationResource(
  () => studentSession.organizationId,
  activityApi.achievements,
);
</script>
<template>
  <AppCollectionPage
    :title="t('education.achievements')"
    title-class="edu-page-title"
    :loading="loading"
    v-bind="stateError(error)"
    :empty="data && !data.items.length ? t('education.parentNoAchievements') : null"
    loading-variant="card"
    :show-pagination="false"
    @retry="refresh"
  >
    <template #header-actions>
      <RouterLink
        to="/student/progress"
        class="app-compact-link"
      >
        {{ t('education.myProgress') }}
      </RouterLink>
    </template>
    <AchievementList
      v-if="data"
      :items="data.items"
    />
  </AppCollectionPage>
</template>
