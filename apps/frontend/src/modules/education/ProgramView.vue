<script setup lang="ts">
import EducationStatusBadge from '@/modules/education/EducationStatusBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon } from '@/shared/ui/icons';
import { computed, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { educationApi, type CurriculumModule, type CurriculumLesson } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationResource, useEducationMutation, useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
const workspace = useEducationWorkspace();
const route = useRoute();
const { t } = useEducationI18n();
const issue = useEducationError();
const id = computed(() => String(route.params.id));
const moduleId = computed(() => String(route.params.moduleId ?? ''));
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.program(org, id.value, signal),
  [id],
);
const name = ref('');
const description = ref('');
const moduleName = ref('');
const moduleDescription = ref('');
const editing = ref(false);
const moduleDrafts = reactive(
  new Map<string, { name: string; description: string; position: number }>(),
);
const lessonDrafts = reactive(
  new Map<string, { title: string; description: string; position: number }>(),
);
const lessonNames = reactive<Record<string, string>>({});
watch(data, (value) => {
  if (!value) return;
  name.value = value.name;
  description.value = value.description;
  for (const m of value.modules ?? []) {
    moduleDrafts.set(m.id, { name: m.name, description: m.description, position: m.position });
    for (const l of m.lessons)
      lessonDrafts.set(l.id, { title: l.title, description: l.description, position: l.position });
  }
});
const modules = computed(() =>
  (data.value?.modules ?? [])
    .filter((m) => !moduleId.value || m.id === moduleId.value)
    .sort((a, b) => a.position - b.position),
);
const mutation = useEducationMutation();
const { busy, error: actionError, uncertain } = mutation;
async function save(): Promise<void> {
  await mutation.run(
    () =>
      educationApi.updateProgram(workspace.organizationId, id.value, {
        name: name.value,
        description: description.value,
      }),
    async () => {
      editing.value = false;
      await refresh();
    },
  );
}
async function archive(): Promise<void> {
  await mutation.run(
    () =>
      educationApi.updateProgram(workspace.organizationId, id.value, {
        name: name.value,
        description: description.value,
        archived: true,
      }),
    () => refresh(),
  );
}
async function addModule(): Promise<void> {
  await mutation.run(
    () =>
      educationApi.createCurriculumModule(workspace.organizationId, id.value, {
        name: moduleName.value,
        description: moduleDescription.value,
        position: Math.max(0, ...(data.value?.modules ?? []).map((m) => m.position)) + 1,
      }),
    async () => {
      moduleName.value = '';
      moduleDescription.value = '';
      await refresh();
    },
  );
}
async function saveModule(m: CurriculumModule, archived = false): Promise<void> {
  const draft = moduleDrafts.get(m.id);
  if (draft)
    await mutation.run(
      () =>
        educationApi.updateCurriculumModule(workspace.organizationId, m.id, { ...draft, archived }),
      () => refresh(),
    );
}
async function addLesson(m: CurriculumModule): Promise<void> {
  await mutation.run(
    () =>
      educationApi.createCurriculumLesson(workspace.organizationId, m.id, {
        title: lessonNames[m.id] ?? '',
        description: '',
        position: Math.max(0, ...m.lessons.map((l) => l.position)) + 1,
      }),
    async () => {
      lessonNames[m.id] = '';
      await refresh();
    },
  );
}
async function saveLesson(l: CurriculumLesson, archived = false): Promise<void> {
  const draft = lessonDrafts.get(l.id);
  if (draft)
    await mutation.run(
      () =>
        educationApi.updateCurriculumLesson(workspace.organizationId, l.id, { ...draft, archived }),
      () => refresh(),
    );
}
</script>
<template>
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="data?.name ?? t('education.programs')"
        :back-to="'/programs'"
      />
    </template>
    <EducationState
      :loading="loading && !data"
      :error="error"
      @retry="refresh"
    />
    <p
      v-if="actionError"
      class="edu-error"
      role="alert"
    >
      {{ uncertain ? t('education.uncertain') : issue(actionError) }}
    </p>
    <template v-if="data">
      <p class="edu-subtle">{{ t('education.catalogHistoryHint') }}</p>
      <p
        v-if="data.archivedAt"
        class="edu-notice edu-notice--warning"
      >
        {{ t('education.programArchivedHint') }}
      </p>
      <AppPageSection>
        <template #actions>
          <div
            v-if="!data.archivedAt"
            class="edu-form-actions"
          >
            <AppButton
              :label="t('education.edit')"
              type="button"
              :aria-expanded="editing"
              variant="soft"
              tooltip
              @click="editing = !editing"
            >
              <AppIcon
                name="pencil"
                :size="18"
              />
            </AppButton>
            <AppButton
              type="button"
              :disabled="busy || uncertain"
              variant="soft"
              @click="archive"
            >
              {{ t('education.archive') }}
            </AppButton>
          </div>
        </template>
        <p>{{ data.description }}</p>
        <form
          v-if="editing"
          class="edu-form"
          @submit.prevent="save"
        >
          <AppInput
            id="edit-program-name"
            v-model="name"
            :label="t('education.name')"
            :maxlength="160"
            required
          />
          <AppInput
            id="edit-program-description"
            v-model="description"
            :label="t('education.description')"
            multiline
            :rows="4"
            maxlength="5000"
          />
          <AppButton
            leading-icon="check"
            type="submit"
            :disabled="busy || uncertain"
            variant="primary"
          >
            {{ t('education.save') }}
          </AppButton>
        </form>
      </AppPageSection>
      <div class="edu-section-title">
        <h2>{{ t('education.curriculumModules') }}</h2>
        <RouterLink
          v-if="moduleId"
          :to="`/programs/${id}`"
          class="edu-link"
        >
          {{ t('education.allModules') }}
        </RouterLink>
      </div>
      <AppCard
        v-for="m in modules"
        :id="`module-${m.id}`"
        :key="m.id"
        class="edu-module"
        as="article"
      >
        <header class="edu-section-title">
          <h2>
            <RouterLink
              class="edu-link"
              :to="`/programs/${id}/modules/${m.id}`"
            >
              {{ m.position }}. {{ m.name }}
            </RouterLink>
          </h2>
          <EducationStatusBadge
            v-if="m.archivedAt"
            status="archived"
          >
            {{ t('education.archived') }}
          </EducationStatusBadge>
        </header>
        <p class="edu-subtle">{{ m.description }}</p>
        <details v-if="!data.archivedAt && !m.archivedAt">
          <summary>{{ t('education.edit') }}</summary>
          <form
            v-if="moduleDrafts.get(m.id)"
            class="edu-form"
            @submit.prevent="saveModule(m)"
          >
            <AppInput
              :id="`module-name-${m.id}`"
              v-model="moduleDrafts.get(m.id)!.name"
              :label="t('education.name')"
              required
              :maxlength="160"
            />
            <AppInput
              :id="`module-description-${m.id}`"
              v-model="moduleDrafts.get(m.id)!.description"
              :label="t('education.description')"
              :maxlength="5000"
            />
            <label :for="`module-position-${m.id}`">
              {{ t('education.position') }}
              <input
                :id="`module-position-${m.id}`"
                v-model.number="moduleDrafts.get(m.id)!.position"
                type="number"
                min="0"
                required
              />
            </label>
            <div class="edu-form-actions">
              <AppButton
                leading-icon="check"
                type="submit"
                :disabled="busy || uncertain"
                variant="soft"
              >
                {{ t('education.save') }}
              </AppButton>
              <AppButton
                type="button"
                :disabled="busy || uncertain"
                @click="saveModule(m, true)"
                variant="soft"
              >
                {{ t('education.archive') }}
              </AppButton>
            </div>
          </form>
        </details>
        <ol class="edu-module__lessons">
          <li
            v-for="lesson in [...m.lessons].sort((a, b) => a.position - b.position)"
            :key="lesson.id"
          >
            <div>
              <strong>{{ lesson.position }}. {{ lesson.title }}</strong>
              <p class="edu-subtle">{{ lesson.description }}</p>
              <EducationStatusBadge
                v-if="lesson.archivedAt"
                status="archived"
              >
                {{ t('education.archived') }}
              </EducationStatusBadge>
            </div>
            <details v-if="!data.archivedAt && !m.archivedAt && !lesson.archivedAt">
              <summary>{{ t('education.edit') }}</summary>
              <form
                v-if="lessonDrafts.get(lesson.id)"
                class="edu-form"
                @submit.prevent="saveLesson(lesson)"
              >
                <AppInput
                  :id="`lesson-title-${lesson.id}`"
                  v-model="lessonDrafts.get(lesson.id)!.title"
                  :label="t('education.name')"
                  required
                  :maxlength="160"
                />
                <AppInput
                  :id="`lesson-description-${lesson.id}`"
                  v-model="lessonDrafts.get(lesson.id)!.description"
                  :label="t('education.description')"
                  :maxlength="5000"
                />
                <label :for="`lesson-position-${lesson.id}`">
                  {{ t('education.position') }}
                  <input
                    :id="`lesson-position-${lesson.id}`"
                    v-model.number="lessonDrafts.get(lesson.id)!.position"
                    type="number"
                    min="0"
                    required
                  />
                </label>
                <div class="edu-form-actions">
                  <AppButton
                    leading-icon="check"
                    type="submit"
                    :disabled="busy || uncertain"
                    variant="soft"
                  >
                    {{ t('education.save') }}
                  </AppButton>
                  <AppButton
                    type="button"
                    :disabled="busy || uncertain"
                    @click="saveLesson(lesson, true)"
                    variant="soft"
                  >
                    {{ t('education.archive') }}
                  </AppButton>
                </div>
              </form>
            </details>
          </li>
        </ol>
        <form
          v-if="!data.archivedAt && !m.archivedAt"
          class="edu-form"
          @submit.prevent="addLesson(m)"
        >
          <AppInput
            :id="`new-lesson-${m.id}`"
            v-model="lessonNames[m.id]"
            :label="t('education.addCurriculumLesson')"
            required
            :maxlength="160"
          />
          <AppButton
            leading-icon="check"
            type="submit"
            :disabled="busy || uncertain"
            variant="soft"
          >
            {{ t('education.addCurriculumLesson') }}
          </AppButton>
        </form>
      </AppCard>
      <AppPageSection
        v-if="!data.archivedAt && !moduleId"
        :title="t('education.addModule')"
      >
        <form
          class="edu-form"
          @submit.prevent="addModule"
        >
          <AppInput
            id="new-module-name"
            v-model="moduleName"
            :label="t('education.name')"
            required
            :maxlength="160"
          />
          <AppInput
            id="new-module-description"
            v-model="moduleDescription"
            :label="t('education.description')"
            :maxlength="5000"
          />
          <AppButton
            leading-icon="check"
            type="submit"
            :disabled="busy || uncertain"
            variant="primary"
          >
            {{ t('education.addModule') }}
          </AppButton>
        </form>
      </AppPageSection>
    </template>
  </AppPage>
</template>
