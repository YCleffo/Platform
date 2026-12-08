<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import {
  formatCalendarDate,
  formatZonedTime,
  isoToZonedDateTime,
} from '@/shared/formatting/calendar';
import { studentPortalApi } from './api';
import { studentSession } from './session';
import { useEducationError } from '../resources';
import { useHomeworkResource } from '../homework/resources';
import { useEducationDownload } from '../downloads';
import { useEducationI18n } from '../i18n';
import EducationState from '../EducationState.vue';
const route = useRoute();
const { t, locale } = useEducationI18n();
const id = computed(() => String(route.params.id ?? ''));
const org = computed(() => studentSession.organizationId);
const issue = useEducationError();
const {
  busy: downloading,
  error: downloadError,
  download,
  preview,
} = useEducationDownload(
  () => org.value,
  () => id.value,
);
const { data, loading, error, refresh } = useHomeworkResource(
  () => org.value,
  (organization, signal) => studentPortalApi.lesson(organization, id.value, signal),
  [id],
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
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="data?.title ?? t('education.lesson')"
        :heading-level="2"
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
      </AppPageHeader>
    </template>
    <EducationState
      :loading="loading"
      :error="error"
      @retry="refresh"
    />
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
        <p
          v-if="downloadError"
          class="edu-error"
          role="alert"
        >
          {{ issue(downloadError) }}
        </p>
        <EducationState
          v-if="!data.materials.length"
          :empty="t('education.noMaterials')"
        />
        <ul
          v-else
          class="edu-list"
        >
          <li
            v-for="material in data.materials"
            :key="material.id"
            class="edu-list__item"
          >
            <strong>{{ material.name }}</strong>
            <span>{{ material.sizeBytes }}</span>
            <AppButton
              :label="t('media.preview')"
              type="button"
              @click="preview(material, data.materials)"
              variant="soft"
              tooltip
            >
              <AppIcon
                name="eye"
                :size="18"
              />
            </AppButton>
            <AppButton
              :label="t(downloading === material.id ? 'education.loading' : 'education.download')"
              type="button"
              :disabled="!!downloading"
              @click="download(material)"
              variant="soft"
              tooltip
            >
              <AppIcon
                :name="downloading === material.id ? 'spinner' : 'download'"
                :size="18"
              />
            </AppButton>
          </li>
        </ul>
      </AppPageSection>
    </template>
  </AppPage>
</template>
