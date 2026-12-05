<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import { ref, watch, onScopeDispose } from 'vue';
import { parentApi, type HomeworkMaterial, type ParentHomework } from './api';
import { useParentWorkspace } from './workspace';
import { useEducationI18n } from '../i18n';
import { downloadViewerFile, useFileViewer, type ViewerFile } from '@/shared/media/fileViewer';
import { blobPlayback } from '@/shared/media/assetPlayback';
import EducationState from '../EducationState.vue';
const props = defineProps<{ items: ParentHomework[]; timezone: string; compact?: boolean }>();
const workspace = useParentWorkspace();
const { t, locale } = useEducationI18n();
const downloadingId = ref<string | null>(null);
const viewer = useFileViewer();
let downloadRequest: AbortController | undefined;
const downloadError = ref(false);

function describe(child: NonNullable<typeof workspace.child>, item: HomeworkMaterial): ViewerFile {
  return {
    ...item,
    trackKey: JSON.stringify([child.organizationId, child.id, 'homework', item.id]),
    resolveSource: blobPlayback((signal) =>
      parentApi.downloadHomeworkMaterial(child, item.id, signal),
    ),
  };
}

function openMaterial(item: HomeworkMaterial, items: HomeworkMaterial[]) {
  const child = workspace.child;
  if (child)
    viewer.open(
      describe(child, item),
      items.map((entry) => describe(child, entry)),
    );
}

function reset() {
  viewer.close();
  downloadRequest?.abort();
  downloadRequest = undefined;
  downloadingId.value = null;
  downloadError.value = false;
}

watch(() => workspace.selectedKey, reset, { flush: 'sync' });
onScopeDispose(reset);

const when = (value: string) =>
  new Intl.DateTimeFormat(locale.value, {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: props.timezone,
  }).format(new Date(value));

async function downloadMaterial(material: HomeworkMaterial): Promise<void> {
  const child = workspace.child;
  if (!child || downloadingId.value) return;
  const request = new AbortController();
  downloadRequest = request;
  downloadingId.value = material.id;
  downloadError.value = false;
  try {
    await downloadViewerFile(describe(child, material), request.signal);
  } catch {
    if (!request.signal.aborted) downloadError.value = true;
  } finally {
    if (downloadRequest === request) {
      downloadRequest = undefined;
      downloadingId.value = null;
    }
  }
}
</script>
<template>
  <EducationState
    v-if="!items.length"
    :empty="t('education.noHomework')"
  />
  <ul
    v-else
    class="edu-list"
  >
    <li
      v-for="assignment in items"
      :key="assignment.id"
      class="edu-list__item"
    >
      <div>
        <strong>{{ assignment.title }}</strong>
        <p class="edu-subtle">
          {{ t('education.homeworkDue') }}:
          {{ assignment.dueAt ? when(assignment.dueAt) : t('education.homeworkNoDue') }}
        </p>
        <p
          v-if="!compact"
          class="edu-message"
        >
          {{ assignment.description }}
        </p>
        <p
          v-if="!compact"
          class="edu-message"
        >
          {{ assignment.instructions }}
        </p>
        <p
          v-if="assignment.submittedAt"
          class="edu-subtle"
        >
          {{ t('education.homeworkSubmitted') }}: {{ when(assignment.submittedAt) }}
        </p>
        <template v-if="assignment.review">
          <p>
            {{ t(`education.homework${assignment.review.decision.toUpperCase()}`) }}
            <span v-if="assignment.review.resultStatus">
              ·
              {{
                t(
                  `education.${assignment.review.resultStatus === 'needs_support' ? 'needsSupport' : assignment.review.resultStatus}`,
                )
              }}
            </span>
          </p>
          <p
            v-if="assignment.review.comment"
            class="edu-message"
          >
            {{ assignment.review.comment }}
          </p>
        </template>
        <template v-if="!compact && assignment.materials?.length">
          <p class="edu-subtle">{{ t('education.parentStudyMaterials') }}:</p>
          <div class="edu-form-actions">
            <template
              v-for="material in assignment.materials"
              :key="material.id"
            >
              <button
                type="button"
                class="edu-link"
                data-testid="parent-material-preview"
                @click="openMaterial(material, assignment.materials)"
              >
                {{ material.name }} ({{ t('media.preview') }})
              </button>
              <button
                type="button"
                class="edu-link"
                :disabled="downloadingId === material.id"
                @click="downloadMaterial(material)"
              >
                {{ material.name }} ({{ t('education.parentDownloadMaterial') }})
              </button>
            </template>
          </div>
        </template>
      </div>
      <EducationStatusBadge :status="assignment.submissionState">
        {{ t(`education.homework${assignment.submissionState}`) }}
      </EducationStatusBadge>
    </li>
  </ul>
  <p
    v-if="downloadError"
    role="alert"
  >
    {{ t('media.unavailable') }}
  </p>
</template>
