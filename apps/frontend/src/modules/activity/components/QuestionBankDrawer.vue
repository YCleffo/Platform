<script setup lang="ts">
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import { computed, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useOrganizationMutation } from '@/shared/composables/useOrganizationResource';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { activityApi } from '../activityApi';
import { assessmentMedia } from '../assessmentMedia';
import QuestionBankImport from './QuestionBankImport.vue';
import { actT, activityCount, questionTypeLabel } from '../activityI18n';
import {
  isAssessmentQuestionType,
  type AssessmentQuestion,
  type QuestionBankItem,
} from '../assessmentTypes';
import { cloneAssessmentQuestion } from '../composables/useAssessmentQuestions';

const props = defineProps<{
  open: boolean;
  organizationId: string;
  questionType?: 'single_choice';
}>();

const emit = defineEmits<{
  close: [];
  select: [question: AssessmentQuestion];
}>();

const { t } = useI18n();
const toast = useToast();
const archived = ref(false);
const archive = useOrganizationMutation(
  () => props.organizationId,
  () => props.open,
);
const difficultyFilters = [null, 1, 2, 3] as const;
const items = ref<QuestionBankItem[]>([]);
const loading = ref(false);
const error = shallowRef<unknown>(null);
const failure = computed(() => error.value ?? archive.error.value);
const search = ref('');
const searchField = ref<InstanceType<typeof AppSearchField> | null>(null);
const selectedDifficulty = ref<(typeof difficultyFilters)[number]>(null);
const searchQuery = computed(() => search.value.trim());
const filtered = computed(() => Boolean(searchQuery.value || selectedDifficulty.value !== null));
const revision = ref(0);
const offset = ref(0);
const limit = 50;
const nextOffset = ref<number | null>(null);
watch(
  [
    () => props.open,
    () => props.organizationId,
    () => props.questionType,
    searchQuery,
    selectedDifficulty,
    archived,
    coreAdminSessionEpoch,
  ],
  () => {
    offset.value = 0;
  },
  { flush: 'sync' },
);

function clearFilters(): void {
  search.value = '';
  selectedDifficulty.value = null;
}

function imported(): void {
  offset.value = 0;
  clearFilters();
  archived.value = false;
  revision.value++;
}

function changeArchive(item: QuestionBankItem): void {
  const restore = archived.value;
  void archive.run(
    () => activityApi.archiveQuestionBankItem(props.organizationId, item.id, restore),
    () => {
      revision.value++;
      searchField.value?.focus();
      toast.success(actT(restore ? 'bankRestored' : 'bankArchived'));
    },
  );
}

watch(
  [
    () => props.open,
    () => props.organizationId,
    searchQuery,
    selectedDifficulty,
    archived,
    revision,
    offset,
    () => props.questionType,
    coreAdminSessionEpoch,
  ],
  async ([open, organizationId, q, difficulty, showArchived], _, onCleanup) => {
    items.value = [];
    nextOffset.value = null;
    error.value = null;
    archive.error.value = null;
    loading.value = Boolean(open && organizationId);
    if (!loading.value) return;

    const controller = new AbortController();
    const { signal } = controller;
    onCleanup(() => controller.abort());
    try {
      const result = await activityApi.listQuestionBank(
        organizationId,
        {
          offset: offset.value,
          limit,
          q: q || undefined,
          difficulty: difficulty ?? undefined,
          archived: showArchived || undefined,
          ...(props.questionType ? { type: props.questionType } : {}),
        },
        signal,
      );
      if (signal.aborted) return;
      archive.uncertain.value = false;
      if (result.items.length === 0 && offset.value > 0) {
        offset.value = Math.max(0, offset.value - limit);
        return;
      }
      nextOffset.value = result.nextOffset;
      items.value = result.items.flatMap((item): QuestionBankItem[] => {
        if (
          !isAssessmentQuestionType(item.questionType) ||
          (props.questionType && item.questionType !== props.questionType)
        )
          return [];
        return [
          {
            id: item.id,
            difficulty: item.difficulty === 2 || item.difficulty === 3 ? item.difficulty : 1,
            questionType: item.questionType,
            content: {
              prompt: String(item.content?.prompt ?? ''),
              media: assessmentMedia(item.content?.media),
              options: Array.isArray(item.content?.options)
                ? (item.content.options as QuestionBankItem['content']['options'])
                : undefined,
              pairs: Array.isArray(item.content?.pairs)
                ? (item.content.pairs as QuestionBankItem['content']['pairs'])
                : undefined,
              items: Array.isArray(item.content?.items)
                ? (item.content.items as string[])
                : undefined,
              tolerance:
                typeof item.content?.tolerance === 'number' ? item.content.tolerance : undefined,
            },
            answerKey: item.answerKey,
            explanation: item.explanation,
            defaultPoints: item.defaultPoints,
          },
        ];
      });
    } catch (failure) {
      if (!signal.aborted) error.value = failure;
    } finally {
      if (!signal.aborted) loading.value = false;
    }
  },
  { immediate: true },
);

function handleSelect(item: QuestionBankItem): void {
  emit(
    'select',
    cloneAssessmentQuestion({
      ...item.content,
      type: item.questionType,
      points: item.defaultPoints || 1,
      answerKey: item.answerKey,
      explanation: item.explanation,
    }),
  );
}
</script>

<template>
  <AppDialog
    :model-value="open"
    :title="actT('questionBank')"
    size="l"
    @update:model-value="
      (value) => {
        if (!value) emit('close');
      }
    "
  >
    <template #toolbar>
      <div class="question-bank__filters">
        <AppSearchField
          ref="searchField"
          id="question-bank-search"
          v-model="search"
          :label="actT('quizPromptPlaceholder')"
          autofocus
        />
      </div>
    </template>
    <div class="app-field-stack">
      <div class="app-inline-actions">
        <div
          class="app-inline-actions"
          role="group"
          :aria-label="actT('difficulty')"
        >
          <AppButton
            v-for="d in difficultyFilters"
            :key="String(d)"
            type="button"
            :variant="selectedDifficulty === d ? 'primary' : 'secondary'"
            size="s"
            :aria-pressed="selectedDifficulty === d"
            @click="selectedDifficulty = d"
          >
            {{ d === null ? t('common.all') : `${d} · ${actT(`difficulty${d}`)}` }}
          </AppButton>
        </div>
        <AppCheckbox
          id="question-bank-archived"
          v-model="archived"
          :disabled="archive.busy.value"
          :label="actT('bankArchivedOnly')"
        />
      </div>
      <QuestionBankImport
        v-if="open && organizationId"
        :key="`${organizationId}:${coreAdminSessionEpoch}`"
        :organization-id="organizationId"
        @imported="imported"
      />
    </div>
    <AppContentState
      :loading="loading"
      loading-variant="list"
      :error="failure ? resolveErrorMessage(failure) : null"
      :error-kind="resolvePageErrorKind(failure)"
      :empty="!items.length && !filtered ? actT(archived ? 'bankNoArchived' : 'bankEmpty') : null"
      :search-empty="!items.length && filtered ? t('menus.noResults') : null"
      :allow-global-search="false"
      compact
      retry
      @retry="revision++"
      @clear-search="clearFilters"
    >
      <AppItemList>
        <li
          v-for="item in items"
          :key="item.id"
          class="app-item-list__row"
        >
          <div class="app-item-list__main">
            <div class="question-bank__badges app-inline-actions">
              <AppBadge
                variant="neutral"
                size="s"
              >
                {{ questionTypeLabel(item.questionType) }}
              </AppBadge>
              <AppBadge
                variant="neutral"
                size="s"
              >
                {{ activityCount('points', item.defaultPoints) }}
              </AppBadge>
              <AppBadge
                variant="neutral"
                size="s"
              >
                {{ actT(`difficulty${item.difficulty}`) }}
              </AppBadge>
            </div>
            <strong>{{ item.content.prompt }}</strong>
            <p
              v-if="item.explanation"
              class="app-secondary-text"
            >
              <em>{{ item.explanation }}</em>
            </p>
          </div>
          <div class="app-inline-actions">
            <AppButton
              v-if="!archived"
              type="button"
              @click="handleSelect(item)"
              :disabled="archive.busy.value"
              variant="primary"
              size="s"
              leading-icon="plus"
            >
              {{ actT('addQuestion') }}
            </AppButton>
            <AppButton
              :icon="archived ? 'undo' : 'archive'"
              :label="actT(archived ? 'restore' : 'archive')"
              :disabled="archive.busy.value"
              variant="secondary"
              size="s"
              @click="changeArchive(item)"
            />
          </div>
        </li>
      </AppItemList>
    </AppContentState>
    <AppPagination
      :offset="offset"
      :limit="limit"
      :next-offset="nextOffset"
      :loading="loading || archive.busy.value"
      :label="actT('questionBank')"
      @update:offset="offset = $event"
    />
  </AppDialog>
</template>

<style scoped>
.question-bank__filters {
  width: 100%;
}

.question-bank__badges {
  margin-bottom: var(--space-8);
}
</style>
