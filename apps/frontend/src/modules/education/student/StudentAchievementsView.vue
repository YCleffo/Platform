<script setup lang="ts">
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { studentSession } from './session';
import { activityApi } from '../activityApi';
import { useHomeworkResource } from '../homework/resources';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
import AchievementList from '../AchievementList.vue';
const { t } = useEducationI18n();
const { data, loading, error, refresh } = useHomeworkResource(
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
        :description="t('education.achievementHint')"
        :heading-level="2"
      >
        <template #actions>
          <RouterLink
            to="/student/progress"
            class="edu-link"
          >
            {{ t('education.myProgress') }}
          </RouterLink>
        </template>
      </AppPageHeader>
    </template>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
    <AchievementList
      v-if="data"
      :items="data.items"
    />
  </AppPage>
</template>
