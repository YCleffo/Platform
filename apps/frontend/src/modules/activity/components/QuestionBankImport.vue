<script setup lang="ts">
import { onBeforeUnmount, ref, shallowRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { isRecord } from '@/shared/api/guards';
import { downloadBlob } from '@/shared/browser/download';
import { useSessionOperation } from '@/shared/composables/useSessionOperation';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFileDropzone from '@/shared/ui/fields/AppFileDropzone.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { activityApi, type QuestionImportResult } from '../activityApi';
import { actT } from '../activityI18n';

const props = defineProps<{ organizationId: string }>();
const emit = defineEmits<{ imported: [] }>();
const { n } = useI18n();
const operation = useSessionOperation(() => coreAdminSessionEpoch.value);
const controller = new AbortController();
onBeforeUnmount(() => controller.abort());
const file = shallowRef<File | null>(null);
const items = shallowRef<Record<string, unknown>[]>([]);
const pending = ref(false);
const error = ref('');
const result = shallowRef<QuestionImportResult | null>(null);

function downloadExample() {
  const example = {
    items: [
      {
        questionType: 'true_false',
        content: { prompt: actT('bankExamplePrompt') },
        answerKey: true,
        difficulty: 1,
        defaultPoints: 1,
      },
    ],
  };
  downloadBlob(
    new Blob([JSON.stringify(example, null, 2)], { type: 'application/json' }),
    'questions.json',
  );
}

async function select(files: File[]) {
  if (pending.value) return;
  const request = operation.begin();
  const selected = files[0];
  file.value = selected ?? null;
  items.value = [];
  result.value = null;
  error.value = '';
  if (!selected) return;
  if (!/\.json$/i.test(selected.name) || selected.size > 1024 * 1024) {
    error.value = actT('bankInvalidFile');
    return;
  }
  try {
    const data: unknown = JSON.parse(await selected.text());
    if (!operation.current(request)) return;
    if (
      !isRecord(data) ||
      !Array.isArray(data.items) ||
      !data.items.length ||
      data.items.length > 200
    ) {
      error.value = actT('bankInvalidFile');
      return;
    }
    if (!data.items.every(isRecord)) {
      error.value = actT('bankInvalidItem', {
        num: n(data.items.findIndex((row) => !isRecord(row)) + 1),
      });
      return;
    }
    items.value = data.items;
  } catch {
    if (operation.current(request)) error.value = actT('bankInvalidFile');
  }
}

async function submit() {
  if (pending.value || !items.value.length) return;
  const request = operation.begin();
  pending.value = true;
  error.value = '';
  try {
    const imported = await activityApi.importQuestionBank(
      props.organizationId,
      items.value,
      controller.signal,
    );
    if (!operation.current(request)) return;
    result.value = imported;
    file.value = null;
    items.value = [];
    emit('imported');
  } catch (failure) {
    if (!operation.current(request)) return;
    const item = failure instanceof ApiError ? failure.meta?.itemNumber : undefined;
    error.value =
      typeof item === 'number'
        ? actT('bankInvalidItem', { num: n(item) })
        : resolveErrorMessage(failure, actT('bankImportFailed'));
  } finally {
    if (operation.current(request)) pending.value = false;
  }
}
</script>

<template>
  <AppDisclosure
    :label="actT('importJson')"
    :disabled="pending"
  >
    <div class="app-field-stack">
      <AppFileDropzone
        :model-value="file"
        :label="actT('bankImportFile')"
        :hint="actT('bankImportHint')"
        :error="error"
        :disabled="pending"
        accept=".json,application/json"
        compact
        @select="select"
        @clear="select([])"
      />
      <div class="app-inline-actions">
        <AppButton
          variant="secondary"
          leading-icon="download"
          @click="downloadExample"
        >
          {{ actT('bankTemplate') }}
        </AppButton>
        <AppButton
          v-if="items.length"
          :loading="pending"
          leading-icon="upload"
          @click="submit"
        >
          {{ actT('bankImportSubmit', { count: n(items.length) }) }}
        </AppButton>
      </div>
      <p
        v-if="result"
        role="status"
      >
        {{
          actT('bankImportResult', {
            added: n(result.importedCount),
            skipped: n(result.skippedCount),
          })
        }}
      </p>
    </div>
  </AppDisclosure>
</template>
