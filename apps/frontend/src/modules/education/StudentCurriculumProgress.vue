<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import CurriculumProgressList from './CurriculumProgressList.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { educationApi } from './api';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { useEducationFeedback, useEducationResource } from './resources';
import { studentSession } from './student/session';
import { useEducationI18n } from './i18n';
const { stateError } = useEducationFeedback();

const props = defineProps<{ studentId?: string }>();
const { t } = useEducationI18n();
const { data, loading, error, refresh } =
  props.studentId === undefined
    ? useOrganizationResource(
        () => studentSession.organizationId,
        educationApi.myCurriculumProgress,
      )
    : useEducationResource(
        (org, signal) => educationApi.studentCurriculumProgress(org, props.studentId ?? '', signal),
        [() => props.studentId],
        () => Boolean(props.studentId),
      );
</script>
<template>
  <AppCard
    as="article"
    stacked
  >
    <h2>{{ t('education.programs') }}</h2>
    <AppContentState
      :loading="loading && !data"
      v-bind="stateError(error)"
      :empty="data && !data.programs.length ? t('education.noAssignedPrograms') : undefined"
      retry
      @retry="refresh"
    />
    <CurriculumProgressList
      v-if="data?.programs.length"
      :programs="data.programs"
    />
  </AppCard>
</template>
