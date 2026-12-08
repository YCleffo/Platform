<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { ref } from 'vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { educationApi } from './api';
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
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.programs(org, offset.value, signal),
  [offset],
);
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
async function create(): Promise<void> {
  await mutation.run(
    () =>
      educationApi.createProgram(workspace.organizationId, {
        name: name.value,
        description: description.value,
      }),
    (result) => router.push(`/programs/${result.id}`).then(() => {}),
  );
}
</script>
<template>
  <AppCollectionPage
    class="edu-page-title"
    :title="t('education.programs')"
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
        :aria-expanded="creating"
        variant="primary"
        @click="creating = !creating"
      >
        {{ t('education.createProgram') }}
      </AppButton>
    </template>
    <template #toolbar>
      <AppPageSection
        v-if="creating"
        :title="t('education.createProgram')"
      >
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
              leading-icon="check"
              type="submit"
              :disabled="busy || uncertain"
              variant="primary"
            >
              {{ t(busy ? 'education.loading' : 'education.save') }}
            </AppButton>
          </div>
        </form>
      </AppPageSection>
    </template>
    <ul class="edu-list">
      <li
        v-for="program in data?.items ?? []"
        :key="program.id"
      >
        <RouterLink
          :to="`/programs/${program.id}`"
          class="edu-list__item"
        >
          <div>
            <strong>{{ program.name }}</strong>
            <p class="edu-subtle">{{ program.description }}</p>
          </div>
          <EducationStatusBadge
            v-if="program.archivedAt"
            status="archived"
          >
            {{ t('education.archived') }}
          </EducationStatusBadge>
          <span class="edu-link">{{ t('education.open') }}</span>
        </RouterLink>
      </li>
    </ul>
  </AppCollectionPage>
</template>
