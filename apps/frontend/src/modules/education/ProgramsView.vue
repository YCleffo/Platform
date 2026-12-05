<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { ref } from 'vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationResource, useEducationMutation, useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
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
  <section>
    <header class="edu-page-title">
      <div>
        <h1>{{ t('education.programs') }}</h1>
        <p class="edu-subtle">{{ t('education.catalogHistoryHint') }}</p>
      </div>
      <div class="edu-page-title__actions">
        <AppButton
          type="button"
          :aria-expanded="creating"
          @click="creating = !creating"
          variant="primary"
        >
          {{ t('education.createProgram') }}
        </AppButton>
      </div>
    </header>
    <AppCard
      v-if="creating"
      class="edu-form"
      @submit.prevent="create"
      as="form"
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
      <AppButton
        type="submit"
        :disabled="busy || uncertain"
        variant="primary"
      >
        {{ t(busy ? 'education.loading' : 'education.save') }}
      </AppButton>
    </AppCard>
    <EducationState
      :loading="loading && !data"
      :error="error"
      :empty="data && !data.items.length ? t('education.noPrograms') : undefined"
      variant="list"
      @retry="refresh"
    />
    <ul
      v-if="data"
      class="edu-list"
    >
      <li
        v-for="program in data.items"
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
    <div class="edu-form-actions">
      <AppButton
        v-if="offset"
        type="button"
        @click="offset = Math.max(0, offset - 50)"
        variant="soft"
      >
        {{ t('education.back') }}
      </AppButton>
      <AppButton
        v-if="data?.nextOffset !== null && data?.nextOffset !== undefined"
        type="button"
        @click="offset = data!.nextOffset!"
        variant="soft"
      >
        {{ t('education.loadMore') }}
      </AppButton>
    </div>
  </section>
</template>
