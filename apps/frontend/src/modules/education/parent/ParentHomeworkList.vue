<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from '../status';
import { resultStatusKey } from '../journal';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { formatDateTime } from '@/shared/formatting/date';
import { computed } from 'vue';
import { parentApi, type ParentHomework } from './api';
import { useParentWorkspace } from './workspace';
import { useEducationI18n } from '../i18n';
import FileAttachment from '@/shared/ui/media/FileAttachment.vue';
import { educationViewerFile } from '../downloads';
const props = defineProps<{ items: ParentHomework[]; timezone: string; compact?: boolean }>();
const workspace = useParentWorkspace();
const { t, locale } = useEducationI18n();
const materialsByAssignment = computed(() => {
  const child = workspace.child;
  if (!child) return new Map();
  return new Map(
    props.items.map((assignment) => [
      assignment.id,
      assignment.materials?.map((item) =>
        educationViewerFile(
          item,
          [child.organizationId, child.id, 'parent-homework', assignment.id],
          (signal) => parentApi.downloadHomeworkMaterial(child, item.id, signal),
        ),
      ) ?? [],
    ]),
  );
});
</script>
<template>
  <AppContentState
    v-if="!items.length"
    :empty="t('education.noHomework')"
  />
  <AppItemList v-else>
    <li
      v-for="assignment in items"
      :key="assignment.id"
      class="app-item-list__row"
    >
      <div>
        <strong>{{ assignment.title }}</strong>
        <p class="app-secondary-text">
          {{ t('education.homeworkDue') }}:
          {{
            assignment.dueAt
              ? formatDateTime(assignment.dueAt, locale, timezone)
              : t('education.homeworkNoDue')
          }}
        </p>
        <p
          v-if="!compact"
          class="app-multiline"
        >
          {{ assignment.description }}
        </p>
        <p
          v-if="!compact"
          class="app-multiline"
        >
          {{ assignment.instructions }}
        </p>
        <p
          v-if="assignment.submittedAt"
          class="app-secondary-text"
        >
          {{ t('education.homeworkSubmitted') }}:
          {{ formatDateTime(assignment.submittedAt, locale, timezone) }}
        </p>
        <template v-if="assignment.review">
          <p>
            {{ t(`education.homework${assignment.review.decision.toUpperCase()}`) }}
            <span v-if="assignment.review.resultStatus">
              ·
              {{ t(`education.${resultStatusKey(assignment.review.resultStatus)}`) }}
            </span>
          </p>
          <p
            v-if="assignment.review.comment"
            class="app-multiline"
          >
            {{ assignment.review.comment }}
          </p>
        </template>
        <template v-if="!compact && materialsByAssignment.get(assignment.id)?.length">
          <p class="app-secondary-text">{{ t('education.parentStudyMaterials') }}:</p>
          <AppItemList>
            <li
              v-for="file in materialsByAssignment.get(assignment.id)"
              :key="file.trackKey"
            >
              <FileAttachment
                :file="file"
                :collection="materialsByAssignment.get(assignment.id)"
                full-width
                compact-actions
              />
            </li>
          </AppItemList>
        </template>
      </div>
      <div class="app-inline-actions">
        <AppBadge
          size="s"
          :variant="educationStatusVariant(assignment.status)"
        >
          {{ t(`education.homework${assignment.status}`) }}
        </AppBadge>
        <AppBadge
          size="s"
          :variant="educationStatusVariant(assignment.submissionState)"
        >
          {{ t(`education.homework${assignment.submissionState}`) }}
        </AppBadge>
      </div>
    </li>
  </AppItemList>
</template>
