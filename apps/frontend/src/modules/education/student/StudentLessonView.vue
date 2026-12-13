<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import { resultStatusKey } from '../journal';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import FileAttachment from '@/shared/ui/media/FileAttachment.vue';
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import {
  formatCalendarDate,
  formatZonedTime,
  isoToZonedDateTime,
} from '@/shared/formatting/calendar';
import { studentPortalApi } from './api';
import { studentSession } from './session';
import { useEducationFeedback } from '../resources';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { educationMaterialFile } from '../downloads';
import { useEducationI18n } from '../i18n';
const route = useRoute();
const { t, locale } = useEducationI18n();
const id = computed(() => String(route.params.id ?? ''));
const org = computed(() => studentSession.organizationId);
const { issue } = useEducationFeedback();
const { data, loading, error, refresh } = useOrganizationResource(
  () => org.value,
  (organization, signal) => studentPortalApi.lesson(organization, id.value, signal),
  [id],
);
const materials = computed(
  () => data.value?.materials.map((material) => educationMaterialFile(org.value, material)) ?? [],
);
function time(value: string): string {
  return formatZonedTime(value, locale.value, studentSession.timezone);
}
function date(value: string): string {
  return formatCalendarDate(
    isoToZonedDateTime(value, studentSession.timezone).slice(0, 10),
    locale.value,
    { dateStyle: 'medium' },
  );
}
</script>
<template>
  <AppEntityPage
    class="edu-page-title"
    :title="data?.title ?? t('education.lesson')"
    :loading="loading"
    :error="error ? issue(error) : null"
    :error-kind="resolvePageErrorKind(error)"
    @retry="refresh"
  >
    <template
      v-if="data"
      #meta
    >
      <p class="app-secondary-text">
        {{ date(data.startsAt) }} · {{ time(data.startsAt) }} – {{ time(data.endsAt) }} ·
        {{ data.groupName }}
      </p>
    </template>
    <template #actions>
      <RouterLink
        to="/student/diary"
        class="app-compact-link"
      >
        {{ t('education.myDiary') }}
      </RouterLink>
    </template>

    <template v-if="data">
      <AppPageSection :title="t('education.attendanceHistory')">
        <p>
          {{ t(`education.${data.attendance === 'absent' ? 'absentStatus' : data.attendance}`) }}
        </p>
      </AppPageSection>
      <AppPageSection :title="t('education.results')">
        <p v-if="data.resultStatus !== 'pending'">
          {{ t(`education.${resultStatusKey(data.resultStatus)}`) }}
        </p>
        <p
          v-if="data.resultComment"
          class="app-secondary-text"
        >
          {{ data.resultComment }}
        </p>
        <AppContentState
          v-if="data.resultStatus === 'pending' && !data.resultComment"
          :empty="t('education.noLessonResults')"
        />
      </AppPageSection>
      <AppPageSection :title="t('education.materials')">
        <AppContentState
          v-if="!data.materials.length"
          :empty="t('education.noMaterials')"
        />
        <AppItemList v-else>
          <li
            v-for="file in materials"
            :key="`${org}:${id}:${file.id}`"
          >
            <FileAttachment
              :file="file"
              :collection="materials"
              full-width
            />
          </li>
        </AppItemList>
      </AppPageSection>
    </template>
  </AppEntityPage>
</template>
