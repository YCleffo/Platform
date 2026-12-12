<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { computed, ref, watch } from 'vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { isTerminalPageError } from '@/shared/ui/feedback/AppErrorState.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import { educationApi, type EducationProgram } from './api';
import { useEducationWorkspace } from './workspace';
import {
  educationPageErrorKind,
  useEducationResource,
  useEducationMutation,
  useEducationError,
} from './resources';
import { useEducationI18n } from './i18n';
import { useRouter } from 'vue-router';
const workspace = useEducationWorkspace();
const router = useRouter();
const { t } = useEducationI18n();
const issue = useEducationError();
const offset = ref(0);
const name = ref('');
const description = ref('');
const creating = ref(false);
watch(creating, (open) => {
  if (!open) {
    name.value = '';
    description.value = '';
  }
});
const columns = computed<AppDataTableColumn<EducationProgram>[]>(() => [
  { key: 'name', label: t('education.program'), mobile: 'primary' },
  { key: 'description', label: t('common.description'), mobile: 'hidden' },
]);
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.programs(org, offset.value, signal),
  [offset],
);
const errorKind = computed(() => educationPageErrorKind(error.value));
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
watch(
  () => workspace.revision,
  () => {
    name.value = '';
    description.value = '';
    creating.value = false;
  },
  { flush: 'sync' },
);
async function create(): Promise<void> {
  await mutation.run(
    () =>
      educationApi.createProgram(workspace.organizationId, {
        name: name.value,
        description: description.value,
      }),
    async (result) => {
      creating.value = false;
      await router.push(`/programs/${result.id}`);
    },
  );
}
</script>
<template>
  <AppCollectionPage
    :title="t('education.programs')"
    title-visually-hidden
    :error="isTerminalPageError(errorKind) ? issue(error) : null"
    :error-kind="errorKind"
    @retry="refresh"
    :show-pagination="false"
  >
    <template #overlays>
      <AppDialog
        v-model="creating"
        :title="t('education.createProgram')"
        :persistent="busy"
        :confirm-close="Boolean(name || description)"
        size="s"
      >
        <template #default="{ requestClose }">
          <AppFormPage
            width="full"
            :submitting="busy"
            :submit-disabled="uncertain"
            :submit-label="t('education.save')"
            :cancel-label="t('education.cancel')"
            :action-error="
              actionError ? (uncertain ? t('education.uncertain') : issue(actionError)) : null
            "
            @submit="create"
            @cancel="requestClose()"
          >
            <AppInput
              id="program-name"
              v-model="name"
              :label="t('education.name')"
              :maxlength="160"
              required
              :disabled="busy || uncertain"
            />
            <AppInput
              id="program-description"
              v-model="description"
              :label="t('common.description')"
              multiline
              :rows="4"
              maxlength="5000"
              :disabled="busy || uncertain"
            />
          </AppFormPage>
        </template>
      </AppDialog>
    </template>
    <AppDataTable
      :columns="columns"
      :pagination="
        data
          ? {
              offset: data.offset,
              limit: data.limit,
              total: null,
              nextOffset: data.nextOffset,
              loading,
            }
          : undefined
      "
      :loading="loading"
      :error="error ? issue(error) : null"
      :empty="t('education.noPrograms')"
      :search-empty="t('education.noSearchResults')"
      :search-label="t('education.search')"
      local-search
      @retry="refresh"
      @update:offset="offset = $event"
      :rows="data?.items ?? []"
      :label="t('education.programs')"
      row-key="id"
      mobile-layout="accordion"
    >
      <template #toolbar-actions="{ compact }">
        <AppButton
          :label="t('education.refresh')"
          :icon="compact ? undefined : 'restart'"
          :leading-icon="compact ? 'restart' : undefined"
          :loading="loading"
          variant="secondary"
          @click="refresh"
        >
          <template v-if="compact">{{ t('education.refresh') }}</template>
        </AppButton>
        <AppButton
          leading-icon="plus"
          type="button"
          variant="primary"
          @click="creating = true"
        >
          {{ t('education.createProgram') }}
        </AppButton>
      </template>
      <template #cell-name="{ row }">
        <div class="app-row-meta">
          <RouterLink
            :to="`/programs/${row.id}`"
            class="app-compact-link"
          >
            {{ row.name }}
          </RouterLink>
          <EducationStatusBadge
            v-if="row.archivedAt"
            status="archived"
          >
            {{ t('education.archived') }}
          </EducationStatusBadge>
        </div>
      </template>
    </AppDataTable>
  </AppCollectionPage>
</template>
