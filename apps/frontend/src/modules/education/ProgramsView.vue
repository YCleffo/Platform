<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { computed, ref, watch } from 'vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import { educationApi, type EducationProgram } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationResource, useEducationMutation, useEducationError } from './resources';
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
  { key: 'description', label: t('education.description'), mobile: 'hidden' },
]);
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.programs(org, offset.value, signal),
  [offset],
);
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
    :loading="loading && !data"
    :error="error ? issue(error) : null"
    :empty="data && !data.items.length ? t('education.noPrograms') : null"
    mode="offset"
    :offset="offset"
    :limit="50"
    :has-more="data?.nextOffset !== null && data?.nextOffset !== undefined"
    :show-pagination="Boolean(data)"
    @update:offset="offset = $event"
    @prev="offset = Math.max(0, offset - 50)"
    @next="offset = data?.nextOffset ?? offset + 50"
    @retry="refresh"
  >
    <template #header-actions>
      <AppButton
        leading-icon="plus"
        type="button"
        variant="primary"
        @click="creating = true"
      >
        {{ t('education.createProgram') }}
      </AppButton>
    </template>
    <template #overlays>
      <AppDialog
        v-model="creating"
        :title="t('education.createProgram')"
        :persistent="busy"
        :confirm-close="Boolean(name || description)"
        size="s"
      >
        <template #default="{ requestClose }">
          <form
            class="edu-form"
            @submit.prevent="create"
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
              :label="t('education.description')"
              multiline
              :rows="4"
              maxlength="5000"
              :disabled="busy || uncertain"
            />
            <p
              v-if="actionError"
              class="edu-error"
              role="alert"
            >
              {{ uncertain ? t('education.uncertain') : issue(actionError) }}
            </p>
            <div class="edu-form-actions">
              <AppButton
                variant="secondary"
                :disabled="busy"
                @click="requestClose"
              >
                {{ t('education.cancel') }}
              </AppButton>
              <AppButton
                leading-icon="check"
                type="submit"
                :disabled="uncertain"
                :loading="busy"
                variant="primary"
              >
                {{ t('education.save') }}
              </AppButton>
            </div>
          </form>
        </template>
      </AppDialog>
    </template>
    <AppDataTable
      :columns="columns"
      :rows="data?.items ?? []"
      :label="t('education.programs')"
      row-key="id"
      mobile-layout="list"
      framed
    >
      <template #cell-name="{ row }">
        <div class="edu-row-meta">
          <RouterLink
            :to="`/programs/${row.id}`"
            class="edu-link"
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
