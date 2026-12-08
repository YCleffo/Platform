<script setup lang="ts">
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
import { educationPageErrorKind, useEducationError } from '../resources';
import { useHomeworkResource } from '../homework/resources';
import { educationMaterialFile } from '../downloads';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
const route = useRoute();
const { t, locale } = useEducationI18n();
const id = computed(() => String(route.params.id ?? ''));
const org = computed(() => studentSession.organizationId);
const issue = useEducationError();
const { data, loading, error, refresh } = useHomeworkResource(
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
    :heading-level="2"
    :loading="loading"
    :error="error ? issue(error) : null"
    :error-kind="educationPageErrorKind(error)"
    @retry="refresh"
  >
    <template
      v-if="data"
      #meta
    >
      <p class="edu-subtle">
        {{ date(data.startsAt) }} · {{ time(data.startsAt) }} – {{ time(data.endsAt) }} ·
        {{ data.groupName }}
      </p>
    </template>
    <template #actions>
      <RouterLink
        to="/student/diary"
        class="edu-link"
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
          {{
            t(
              `education.${data.resultStatus === 'needs_support' ? 'needsSupport' : data.resultStatus}`,
            )
          }}
        </p>
        <p
          v-if="data.resultComment"
          class="edu-subtle"
        >
          {{ data.resultComment }}
        </p>
        <EducationState
          v-if="data.resultStatus === 'pending' && !data.resultComment"
          :empty="t('education.noLessonResults')"
        />
      </AppPageSection>
      <AppPageSection :title="t('education.materials')">
        <EducationState
          v-if="!data.materials.length"
          :empty="t('education.noMaterials')"
        />
        <ul
          v-else
          class="edu-list"
        >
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
        </ul>
      </AppPageSection>
    </template>
  </AppEntityPage>
</template>
