<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError, NetworkError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppItemList from '@/shared/ui/surfaces/AppItemList.vue';
import { activityApi } from '../activityApi';
import { actT } from '../activityI18n';
import {
  isAssessmentQuestionType,
  type AssessmentQuestion,
  type QuestionBankItem,
} from '../assessmentTypes';
import { cloneAssessmentQuestion } from '../composables/useAssessmentQuestions';

const props = defineProps<{
  open: boolean;
  organizationId: string;
}>();

const emit = defineEmits<{
  close: [];
  select: [question: AssessmentQuestion];
}>();

const { t } = useI18n();
const difficultyFilters = [null, 1, 2, 3] as const;
const items = ref<QuestionBankItem[]>([]);
const loading = ref(false);
const error = shallowRef<unknown>(null);
const search = ref('');
const selectedDifficulty = ref<(typeof difficultyFilters)[number]>(null);
const searchQuery = computed(() => search.value.trim());
const filtered = computed(() => Boolean(searchQuery.value || selectedDifficulty.value !== null));
const revision = ref(0);
const errorKind = computed<AppErrorKind | undefined>(() => {
  if (error.value instanceof ApiError) {
    if (error.value.status === 403) return 'access-denied';
    if (error.value.status === 404) return 'not-found';
  }
  if (error.value instanceof NetworkError) return navigator.onLine ? 'network' : 'offline';
  return undefined;
});

function clearFilters(): void {
  search.value = '';
  selectedDifficulty.value = null;
}

watch(
  [
    () => props.open,
    () => props.organizationId,
    searchQuery,
    selectedDifficulty,
    revision,
    coreAdminSessionEpoch,
  ],
  async ([open, organizationId, q, difficulty], _, onCleanup) => {
    items.value = [];
    error.value = null;
    loading.value = Boolean(open && organizationId);
    if (!loading.value) return;

    const controller = new AbortController();
    const { signal } = controller;
    onCleanup(() => controller.abort());
    try {
      const result = await activityApi.listQuestionBank(
        organizationId,
        { q: q || undefined, difficulty: difficulty ?? undefined },
        signal,
      );
      if (signal.aborted) return;
      items.value = result.items.flatMap((item): QuestionBankItem[] => {
        if (!isAssessmentQuestionType(item.questionType)) return [];
        return [
          {
            id: item.id,
            difficulty: item.difficulty === 2 || item.difficulty === 3 ? item.difficulty : 1,
            questionType: item.questionType,
            content: {
              prompt: String(item.content?.prompt ?? ''),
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
          id="question-bank-search"
          v-model="search"
          :label="actT('quizPromptPlaceholder')"
          autofocus
        />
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
      </div>
    </template>

    <AppContentState
      :loading="loading"
      loading-variant="list"
      :error="error ? resolveErrorMessage(error) : null"
      :error-kind="errorKind"
      :empty="!items.length && !filtered ? t('menus.noResults') : null"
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
                {{ actT(`questionType_${item.questionType}`) }}
              </AppBadge>
              <AppBadge
                variant="neutral"
                size="s"
              >
                {{ item.defaultPoints }} {{ actT('score') }}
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
          <AppButton
            type="button"
            @click="handleSelect(item)"
            variant="primary"
            size="s"
          >
            + {{ actT('addQuestion') }}
          </AppButton>
        </li>
      </AppItemList>
    </AppContentState>
  </AppDialog>
</template>

<style scoped>
.question-bank__filters {
  display: flex;
  width: 100%;
  flex-direction: column;
  gap: var(--space-12);
}

.question-bank__badges {
  margin-bottom: var(--space-8);
}
</style>
