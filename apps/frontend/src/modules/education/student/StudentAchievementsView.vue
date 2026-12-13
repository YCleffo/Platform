<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from '../resources';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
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
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="t('education.achievements')"
      >
        <template #actions>
          <RouterLink
            to="/student/progress"
            class="app-compact-link"
          >
            {{ t('education.myProgress') }}
          </RouterLink>
        </template>
      </AppPageHeader>
    </template>
    <AppContentState
      :loading="loading"
      v-bind="stateError(error)"
      retry
      @retry="refresh"
    />
    <AchievementList
      v-if="data"
      :items="data.items"
    />
  </AppPage>
</template>
