<script setup lang="ts">
import CurriculumProgressList from './CurriculumProgressList.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { educationApi } from './api';
import { useOrganizationResource } from './organizationResource';
import { useEducationResource } from './resources';
import { studentSession } from './student/session';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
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
    <EducationState
      :loading="loading && !data"
      :error="error"
      :empty="data && !data.programs.length ? t('education.noAssignedPrograms') : undefined"
      @retry="refresh"
    />
    <CurriculumProgressList
      v-if="data?.programs.length"
      :programs="data.programs"
    />
  </AppCard>
</template>
