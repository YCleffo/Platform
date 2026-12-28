<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { educationStatusVariant } from './status';
import { resolvePageErrorKind } from '@/shared/errors/humanize';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { ApiError } from '@/shared/api/errors';
import AppUnsavedChangesDialog from '@/shared/ui/overlays/AppUnsavedChangesDialog.vue';
import { useUnsavedChangesGuard } from '@/shared/composables/useUnsavedChangesGuard';
import { computed, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import CurriculumItemEditForm from './CurriculumItemEditForm.vue';
import type { CurriculumModule, CurriculumLesson, EducationProgram } from './educationTypes';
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
const moduleName = ref('');
const moduleDescription = ref('');
const editing = ref(false);
const archiveOpen = ref(false);
type CatalogItem = EducationProgram | CurriculumModule | CurriculumLesson;
const archiveTarget = ref<CatalogItem | null>(null);
const lessonNames = reactive<Record<string, string>>({});
const itemName = (item: CatalogItem) => ('title' in item ? item.title : item.name);
const itemKey = (item: CatalogItem) =>
  `${'title' in item ? 'lesson' : 'position' in item ? 'module' : 'program'}:${item.id}`;
function savedFields(item: CatalogItem) {
  return {
    name: itemName(item),
    description: item.description,
    position: 'position' in item ? item.position : 0,
    version: item.version,
  };
}
type Fields = ReturnType<typeof savedFields>;
const drafts = reactive(new Map<string, { saved: Fields; fields: Fields }>());
function changed({ saved, fields }: { saved: Fields; fields: Fields }) {
  return (
    fields.name !== saved.name ||
    fields.description !== saved.description ||
    fields.position !== saved.position
  );
}
function resetDraft(item: CatalogItem) {
  const saved = savedFields(item);
  drafts.set(itemKey(item), { saved, fields: { ...saved } });
}
function draft(item: CatalogItem) {
  return drafts.get(itemKey(item))!.fields;
}
function resetInputs() {
  moduleName.value = '';
  moduleDescription.value = '';
  for (const key of Object.keys(lessonNames)) delete lessonNames[key];
}
watch(
  [id, () => workspace.revision],
  () => {
    editing.value = false;
    archiveOpen.value = false;
    archiveTarget.value = null;
    resetInputs();
    drafts.clear();
  },
  { flush: 'sync' },
);
const catalog = computed<CatalogItem[]>(() =>
  data.value ? [data.value, ...(data.value.modules ?? []).flatMap((m) => [m, ...m.lessons])] : [],
);
watch(
  catalog,
  (items) => {
    for (const item of items) {
      const current = drafts.get(itemKey(item));
      if (!current || !changed(current)) resetDraft(item);
    }
  },
  { flush: 'sync' },
);
const conflicts = computed(() =>
  catalog.value.filter((item) => draft(item).version !== item.version),
);
const conflictNotices = ref<HTMLElement[]>([]);
const actionNotice = ref<HTMLElement>();
watch(
  conflicts,
  (items, previous) => {
    const added = items.find(
      (item) => !previous.some((before) => itemKey(before) === itemKey(item)),
    );
    if (added) {
      conflictNotices.value.find((notice) => notice.dataset.item === itemKey(added))?.focus();
    }
  },
  { flush: 'post' },
);
const dirty = computed(() =>
  Boolean(
    moduleName.value ||
    moduleDescription.value ||
    Object.values(lessonNames).some(Boolean) ||
    [...drafts.values()].some(changed),
  ),
);
const { discardOpen, confirmDiscard } = useUnsavedChangesGuard(
  dirty,
  (to) =>
    (to.name === 'education-program' || to.name === 'education-curriculum-module') &&
    to.params.id === id.value,
);
const modules = computed(() =>
  (data.value?.modules ?? [])
    .filter((m) => !moduleId.value || m.id === moduleId.value)
    .sort((a, b) => a.position - b.position),
);
const mutation = useEducationMutation(id);
const { busy, error: actionError, uncertain } = mutation;
async function save(item: CatalogItem, archived = false): Promise<void> {
  const { name, description, position, version } = archived ? savedFields(item) : draft(item);
  const org = workspace.organizationId;
  await mutation.run(
    () => {
      if ('title' in item)
        return educationApi.updateCurriculumLesson(org, item.id, {
          title: name,
          description,
          position,
          archived,
          version,
        });
      if ('position' in item)
        return educationApi.updateCurriculumModule(org, item.id, {
          name,
          description,
          position,
          archived,
          version,
        });
      return educationApi.updateProgram(org, item.id, { name, description, archived, version });
    },
    async () => {
      resetDraft(item);
      if (!('position' in item)) editing.value = false;
      if (archived) {
        archiveOpen.value = false;
        if ('lessons' in item) {
          delete lessonNames[item.id];
          item.lessons.forEach(resetDraft);
        } else if (!('position' in item)) {
          resetInputs();
          catalog.value.forEach(resetDraft);
        }
      }
      await refresh();
    },
  );
  if (actionError.value instanceof ApiError && actionError.value.status === 409) {
    archiveOpen.value = false;
    const failure = actionError.value;
    await refresh();
    if (actionError.value !== failure) return;
    if (conflicts.value.some((entry) => itemKey(entry) === itemKey(item))) {
      actionError.value = null;
      conflictNotices.value.find((notice) => notice.dataset.item === itemKey(item))?.focus();
    } else {
      actionNotice.value?.focus();
    }
  }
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
function askArchive(item: CatalogItem): void {
  actionError.value = null;
  archiveTarget.value = item;
  archiveOpen.value = true;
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
        @click="askArchive(data)"
      >
        {{ t('education.archive') }}
      </AppButton>
    </template>
    <p
      v-if="
        actionError &&
        !archiveOpen &&
        !(actionError instanceof ApiError && actionError.status === 409 && loading)
      "
      ref="actionNotice"
      tabindex="-1"
      class="app-feedback-error"
      role="alert"
    >
      {{ uncertain ? t('education.uncertain') : issue(actionError) }}
    </p>
    <AppUnsavedChangesDialog
      v-model="discardOpen"
      @discard="confirmDiscard"
    />
    <div
      v-for="item in conflicts"
      :key="itemKey(item)"
      ref="conflictNotices"
      tabindex="-1"
      :data-item="itemKey(item)"
      role="alert"
      class="app-notice app-notice--warning"
    >
      <p>{{ t('education.catalogConflict', { name: itemName(item) }) }}</p>
      <p>{{ [draft(item).name, draft(item).description].filter(Boolean).join(' · ') }}</p>
      <AppButton
        :disabled="busy"
        @click="resetDraft(item)"
      >
        {{ t('education.catalogReload') }}
      </AppButton>
    </div>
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
          @submit="save(data)"
        >
          <AppInput
            id="edit-program-name"
            v-model="draft(data).name"
            :disabled="busy || uncertain"
            :label="t('education.name')"
            :maxlength="160"
            required
          />
          <AppInput
            id="edit-program-description"
            v-model="draft(data).description"
            :disabled="busy || uncertain"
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
            :id-prefix="`curriculum-module-${m.id}`"
            v-model:name="draft(m).name"
            v-model:description="draft(m).description"
            v-model:position="draft(m).position"
            :busy="busy"
            :uncertain="uncertain"
            @save="save(m)"
            @archive="askArchive(m)"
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
                :id-prefix="`curriculum-lesson-${lesson.id}`"
                v-model:name="draft(lesson).name"
                v-model:description="draft(lesson).description"
                v-model:position="draft(lesson).position"
                :busy="busy"
                :uncertain="uncertain"
                @save="save(lesson)"
                @archive="askArchive(lesson)"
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
            :disabled="busy || uncertain"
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
            :disabled="busy || uncertain"
            :label="t('education.name')"
            required
            :maxlength="160"
          />
          <AppInput
            id="new-module-description"
            v-model="moduleDescription"
            :disabled="busy || uncertain"
            :label="t('common.description')"
            :maxlength="5000"
          />
        </AppFormPage>
      </AppPageSection>
    </template>
    <AppConfirmDialog
      v-model="archiveOpen"
      :title="
        t('education.catalogArchiveTitle', { name: archiveTarget ? itemName(archiveTarget) : '' })
      "
      :description="t('education.catalogArchiveHint') + ' ' + t('education.catalogHistoryHint')"
      :confirm-label="t('education.archive')"
      :busy="busy"
      :confirm-disabled="uncertain"
      danger
      @confirm="archiveTarget && save(archiveTarget, true)"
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
