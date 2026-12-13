<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { formatDate } from '@/shared/formatting/date';
import { formatNumber } from '@/shared/formatting/number';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { activityApi } from '../activityApi';
import { actT } from '../activityI18n';

const props = defineProps<{ organizationId: string; activityId: string }>();
const emit = defineEmits<{ close: [] }>();
const { t, locale } = useI18n();
const {
  data: versions,
  loading,
  error,
  refresh,
} = useOrganizationResource(
  () => props.organizationId,
  (org, signal) => activityApi.listVersions(org, props.activityId, signal),
  [() => props.activityId],
);
</script>

<template>
  <AppPageSection :title="actT('versionHistory')">
    <template #actions>
      <AppButton
        icon="close"
        variant="ghost"
        :label="t('common.close')"
        @click="emit('close')"
      />
    </template>
    <AppContentState
      :loading="loading"
      loading-variant="list"
      :error="error ? resolveErrorMessage(error, actT('loadError')) : null"
      :error-kind="resolvePageErrorKind(error)"
      :empty="versions?.length ? null : actT('noVersions')"
      compact
      retry
      @retry="refresh"
    >
      <AppItemList flush>
        <li
          v-for="version in versions"
          :key="version.id"
          class="app-item-list__row"
        >
          <div>
            <strong>
              {{ t('configuration.version') }} {{ formatNumber(version.versionNumber, locale) }}
            </strong>
            <p class="app-secondary-text">{{ formatDate(version.createdAt, locale) }}</p>
          </div>
          <dl class="app-inline-actions">
            <dt>{{ actT('versionQuestions') }}</dt>
            <dd>{{ formatNumber(version.questionsCount, locale) }}</dd>
            <dt>{{ actT('allAttempts') }}</dt>
            <dd>{{ formatNumber(version.attemptsCount, locale) }}</dd>
          </dl>
        </li>
      </AppItemList>
    </AppContentState>
  </AppPageSection>
</template>
