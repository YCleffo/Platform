<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { AppIcon } from '@/shared/ui/icons';
import { useI18n } from 'vue-i18n';
import { actT } from '@/modules/activity/activityI18n';
import type { AssessmentVersion } from '../composables/useAssessmentPersistence';

defineProps<{
  versions: AssessmentVersion[];
}>();

const emit = defineEmits<{
  close: [];
}>();

const { t } = useI18n();
</script>

<template>
  <AppCard
    as="section"
    stacked
  >
    <header class="edu-versions-panel__head">
      <h2>{{ actT('versionHistory') }}</h2>
      <AppButton
        :label="t('common.close')"
        type="button"
        @click="emit('close')"
        variant="secondary"
        size="s"
        tooltip
      >
        <AppIcon
          name="close"
          :size="18"
        />
      </AppButton>
    </header>
    <ul class="edu-versions-list">
      <li
        v-for="ver in versions"
        :key="ver.id"
        class="edu-versions-list__item"
      >
        <span>
          <strong>v{{ ver.versionNumber }}</strong>
          · {{ ver.questionsCount ?? 0 }} {{ actT('questionsCount') }}
        </span>
        <span>
          {{ ver.attemptsCount ?? 0 }} {{ actT('completedAttemptCount') }} ·
          {{ ver.createdAt.slice(0, 10) }}
        </span>
      </li>
    </ul>
  </AppCard>
</template>

<style scoped>
.edu-versions-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.edu-versions-list__item {
  display: flex;
  justify-content: space-between;
  gap: var(--space-8);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  line-height: var(--type-body-large-line);
  padding: var(--space-6) 0;
  border-bottom: 1px solid var(--border);
}
</style>
