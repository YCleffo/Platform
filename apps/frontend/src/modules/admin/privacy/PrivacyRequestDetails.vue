<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { OwnPrivacyRequest, PrivacyDeadline } from '@/shared/api/core/privacy';
import { formatDateTime } from '@/shared/formatting/date';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppMetadataList, { type AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import { usePrivacyRequestLabel } from './usePrivacyRequestLabel';

const props = withDefaults(
  defineProps<{
    request: OwnPrivacyRequest;
    additionalMetadata?: AppMetadataItem[];
    headingLevel?: 2 | 3;
  }>(),
  { headingLevel: 2 },
);
defineSlots<{
  context?: () => unknown;
  'summary-footer'?: () => unknown;
  'deadline-actions'?: (props: { deadline: PrivacyDeadline }) => unknown;
}>();

const { t, locale } = useI18n();
const label = usePrivacyRequestLabel();
const metadata = computed<AppMetadataItem[]>(() => {
  const { id, submittedAt, completedAt, resolutionCode } = props.request;
  const items: AppMetadataItem[] = [
    { label: t('corePrivacy.reference'), value: id },
    ...(props.additionalMetadata ?? []),
    { label: t('corePrivacy.submittedAt'), value: formatDateTime(submittedAt, locale.value) },
  ];
  if (completedAt) {
    items.push({
      label: t('corePrivacy.completedAt'),
      value: formatDateTime(completedAt, locale.value),
    });
  }
  if (resolutionCode) items.push({ label: t('corePrivacy.resolutionCode'), value: resolutionCode });
  return items;
});

function deadlineDates(deadline: PrivacyDeadline): AppMetadataItem[] {
  const items = [
    { label: t('corePrivacy.dueAt'), value: formatDateTime(deadline.effectiveDueAt, locale.value) },
  ];
  if (deadline.extendedDueAt) {
    items.push({
      label: t('corePrivacy.extendedFrom'),
      value: formatDateTime(deadline.dueAt, locale.value),
    });
  }
  if (deadline.satisfiedAt) {
    items.push({
      label: t('corePrivacy.satisfiedAt'),
      value: formatDateTime(deadline.satisfiedAt, locale.value),
    });
  }
  return items;
}
</script>

<template>
  <AppPageSection>
    <slot name="context" />
    <AppMetadataList :items="metadata" />
    <slot name="summary-footer" />
  </AppPageSection>
  <AppPageSection
    :title="t('corePrivacy.deadlines')"
    :heading-level="headingLevel"
  >
    <AppContentState
      :empty="request.deadlines.length === 0 ? t('corePrivacy.noDeadline') : undefined"
      compact
    >
      <ul class="privacy-request-details__deadlines">
        <li
          v-for="deadline in request.deadlines"
          :key="deadline.code"
          class="privacy-request-details__deadline"
        >
          <p class="privacy-request-details__deadline-name">
            {{ label('deadline', deadline.code) }}
          </p>
          <AppMetadataList
            :items="deadlineDates(deadline)"
            :columns="3"
          />
          <AppBadge
            v-if="deadline.overdue"
            variant="danger"
          >
            {{ t('corePrivacy.overdue') }}
          </AppBadge>
          <slot
            name="deadline-actions"
            :deadline="deadline"
          />
        </li>
      </ul>
    </AppContentState>
  </AppPageSection>
</template>

<style scoped>
.privacy-request-details__deadlines,
.privacy-request-details__deadline {
  display: grid;
  gap: var(--space-12);
  min-width: 0;
}

.privacy-request-details__deadlines {
  margin: 0;
  padding: 0;
  list-style: none;
}

.privacy-request-details__deadline {
  justify-items: start;
}

.privacy-request-details__deadline + .privacy-request-details__deadline {
  border-top: var(--control-stroke) solid var(--border);
  padding-block-start: var(--space-12);
}

.privacy-request-details__deadline-name {
  font-weight: var(--type-body-medium-emphasis-weight);
}
</style>
