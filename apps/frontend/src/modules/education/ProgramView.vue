<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from './status';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { computed, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import CurriculumItemEditForm from './CurriculumItemEditForm.vue';
import type { CurriculumModule, CurriculumLesson } from './educationTypes';
import { educationApi } from './api';
import { useEducationWorkspace } from './workspace';
import { useEducationResource, useEducationMutation, useEducationFeedback } from './resources';
import { useEducationI18n } from './i18n';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
const workspace = useEducationWorkspace();
const route = useRoute();
const { t } = useEducationI18n();
const { issue } = useEducationFeedback();
const id = computed(() => String(route.params.id));
const moduleId = computed(() => String(route.params.moduleId ?? ''));
const {
  data: response,
  loading,
  error,
  refresh,
} = useEducationResource((org, signal) => educationApi.program(org, id.value, signal), [id]);
const data = computed(() => (response.value?.id === id.value ? response.value : null));
const activeModule = computed(() =>
  data.value?.modules?.find((item) => item.id === moduleId.value),
);
const name = ref('');
const description = ref('');
const moduleName = ref('');
const moduleDescription = ref('');
const editing = ref(false);
const archiveOpen = ref(false);
type ArchiveTarget =
  | { kind: 'program' }
  | { kind: 'module'; value: CurriculumModule }
  | { kind: 'lesson'; value: CurriculumLesson };
const archiveTarget = ref<ArchiveTarget | null>(null);
const moduleDrafts = reactive(
  new Map<string, { name: string; description: string; position: number }>(),
);
const lessonDrafts = reactive(
  new Map<string, { title: string; description: string; position: number }>(),
);
const lessonNames = reactive<Record<string, string>>({});
watch(
  [id, () => workspace.revision],
  () => {
    editing.value = false;
    archiveOpen.value = false;
    archiveTarget.value = null;
    moduleName.value = '';
    moduleDescription.value = '';
    moduleDrafts.clear();
    lessonDrafts.clear();
    for (const key of Object.keys(lessonNames)) delete lessonNames[key];
  },
  { flush: 'sync' },
);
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
const mutation = useEducationMutation(id);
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
function askArchive(target: ArchiveTarget): void {
  actionError.value = null;
  archiveTarget.value = target;
  archiveOpen.value = true;
}
async function confirmArchive(): Promise<void> {
  const target = archiveTarget.value;
  if (!target) return;
  if (target.kind === 'program') await archive();
  else if (target.kind === 'module') await saveModule(target.value, true);
  else await saveLesson(target.value, true);
  if (!actionError.value) archiveOpen.value = false;
}
</script>
<template>
  <AppEntityPage
    :title="activeModule?.name ?? data?.name ?? t('education.programs')"
    :back-to="moduleId ? `/programs/${id}` : '/programs'"
    :back-label="t(moduleId ? 'education.allModules' : 'education.programs')"
    :loading="loading && !data"
    :error="error ? issue(error) : null"
    :error-kind="resolvePageErrorKind(error)"
    :not-found="!!data && !!moduleId && !activeModule"
    @retry="refresh"
  >
    <template
      v-if="data?.archivedAt || activeModule?.archivedAt"
      #status
    >
      <AppBadge
        size="s"
        :variant="educationStatusVariant('archived')"
      >
        {{ t('education.archived') }}
      </AppBadge>
    </template>
    <template
      v-if="data && activeModule"
      #meta
    >
      {{ data.name }}
    </template>
    <template
      v-if="data && !data.archivedAt && !moduleId"
      #actions
    >
      <AppButton
        variant="primary"
        :aria-expanded="editing"
        @click="editing = !editing"
      >
        {{ t('education.edit') }}
      </AppButton>
      <AppButton
        variant="danger"
        :disabled="busy || uncertain"
        @click="askArchive({ kind: 'program' })"
      >
        {{ t('education.archive') }}
      </AppButton>
    </template>
    <p
      v-if="actionError && !archiveOpen"
      class="app-feedback-error"
      role="alert"
    >
      {{ uncertain ? t('education.uncertain') : issue(actionError) }}
    </p>
    <template v-if="data">
      <p
        v-if="data.archivedAt"
        class="app-notice app-notice--warning"
      >
        {{ t('education.programArchivedHint') }}
      </p>
      <AppPageSection
        v-if="!moduleId && (data.description || editing)"
        padding="compact"
      >
        <p v-if="data.description && !editing">{{ data.description }}</p>
        <AppFormPage
          v-if="editing"
          width="full"
          :show-cancel="false"
          :submit-disabled="busy || uncertain"
          :submit-label="t('education.save')"
          @submit="save"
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
            :label="t('common.description')"
            multiline
            :rows="4"
            maxlength="5000"
          />
        </AppFormPage>
      </AppPageSection>
      <div
        v-if="!moduleId"
        class="app-section-heading"
      >
        <h2>{{ t('education.curriculumModules') }}</h2>
      </div>
      <AppCard
        v-for="m in modules"
        :id="`module-${m.id}`"
        :key="m.id"
        class="edu-module"
        as="article"
        stacked
      >
        <header
          v-if="!activeModule"
          class="app-section-heading"
        >
          <h2>
            <RouterLink
              class="app-compact-link"
              :to="`/programs/${id}/modules/${m.id}`"
            >
              {{ m.position }}. {{ m.name }}
            </RouterLink>
          </h2>
          <AppBadge
            size="s"
            v-if="m.archivedAt"
            :variant="educationStatusVariant('archived')"
          >
            {{ t('education.archived') }}
          </AppBadge>
        </header>
        <p class="app-secondary-text">{{ m.description }}</p>
        <AppDisclosure
          v-if="!data.archivedAt && !m.archivedAt"
          :label="t('education.edit')"
        >
          <CurriculumItemEditForm
            v-if="moduleDrafts.get(m.id)"
            :id-prefix="`curriculum-module-${m.id}`"
            v-model:name="moduleDrafts.get(m.id)!.name"
            v-model:description="moduleDrafts.get(m.id)!.description"
            v-model:position="moduleDrafts.get(m.id)!.position"
            :busy="busy"
            :uncertain="uncertain"
            @save="saveModule(m)"
            @archive="askArchive({ kind: 'module', value: m })"
          />
        </AppDisclosure>
        <ol class="edu-module__lessons">
          <li
            v-for="lesson in [...m.lessons].sort((a, b) => a.position - b.position)"
            :key="lesson.id"
          >
            <div>
              <strong>{{ lesson.position }}. {{ lesson.title }}</strong>
              <p class="app-secondary-text">{{ lesson.description }}</p>
              <AppBadge
                size="s"
                v-if="lesson.archivedAt"
                :variant="educationStatusVariant('archived')"
              >
                {{ t('education.archived') }}
              </AppBadge>
            </div>
            <AppDisclosure
              v-if="!data.archivedAt && !m.archivedAt && !lesson.archivedAt"
              :label="t('education.edit')"
            >
              <CurriculumItemEditForm
                v-if="lessonDrafts.get(lesson.id)"
                :id-prefix="`curriculum-lesson-${lesson.id}`"
                v-model:name="lessonDrafts.get(lesson.id)!.title"
                v-model:description="lessonDrafts.get(lesson.id)!.description"
                v-model:position="lessonDrafts.get(lesson.id)!.position"
                :busy="busy"
                :uncertain="uncertain"
                @save="saveLesson(lesson)"
                @archive="askArchive({ kind: 'lesson', value: lesson })"
              />
            </AppDisclosure>
          </li>
        </ol>
        <AppFormPage
          v-if="!data.archivedAt && !m.archivedAt"
          width="full"
          :show-cancel="false"
          :submit-disabled="busy || uncertain"
          :submit-label="t('education.addCurriculumLesson')"
          @submit="addLesson(m)"
        >
          <AppInput
            :id="`new-lesson-${m.id}`"
            v-model="lessonNames[m.id]"
            :label="t('education.addCurriculumLesson')"
            required
            :maxlength="160"
          />
        </AppFormPage>
      </AppCard>
      <AppPageSection
        v-if="!data.archivedAt && !moduleId"
        :title="t('education.addModule')"
      >
        <AppFormPage
          width="full"
          :show-cancel="false"
          :submit-disabled="busy || uncertain"
          :submit-label="t('education.addModule')"
          @submit="addModule"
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
            :label="t('common.description')"
            :maxlength="5000"
          />
        </AppFormPage>
      </AppPageSection>
    </template>
    <AppConfirmDialog
      v-model="archiveOpen"
      :title="t('education.archive')"
      :description="t('education.catalogHistoryHint')"
      :confirm-label="t('education.archive')"
      :busy="busy"
      :confirm-disabled="uncertain"
      danger
      @confirm="confirmArchive"
    >
      <p
        v-if="actionError"
        class="app-feedback-error"
        role="alert"
      >
        {{ uncertain ? t('education.uncertain') : issue(actionError) }}
      </p>
    </AppConfirmDialog>
  </AppEntityPage>
</template>

<style scoped>
.edu-module {
  scroll-margin-block-start: var(--space-8);
}
.edu-module__lessons {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: var(--space-8);
}
.edu-module__lessons > li {
  border-top: var(--control-stroke) solid var(--border);
  padding: var(--space-12) 0;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-12);
}
.edu-module__lessons > li > div:first-child {
  flex: 1;
  min-inline-size: min(100%, 10rem);
  overflow-wrap: anywhere;
}
.edu-module__lessons input {
  max-width: 100%;
}
</style>
