import { computed, ref } from 'vue';
import { i18n } from '@/shared/i18n';
import { actT } from '../activityI18n';
import { assessmentMedia } from '../assessmentMedia';
import { activityApi, type ActivityItem } from '../activityApi';
import type { AssessmentQuestion } from '@/modules/activity/assessmentTypes';
import type { AssessmentEditorModel } from './useAssessmentEditorModel';
import type { AssessmentQuestionActions as QuestionActions } from './useAssessmentQuestions';

export interface AssessmentPersistenceEmit {
  (event: 'saved', item: ActivityItem): void;
  (event: 'published', item: ActivityItem): void;
  (event: 'duplicated', id: string): void;
}

export interface AssessmentPersistenceOptions {
  organizationId: string;
  model: AssessmentEditorModel;
  questionActions: QuestionActions;
  emit: AssessmentPersistenceEmit;
}

export interface AssessmentVersion {
  id: string;
  versionNumber: number;
  questionsCount?: number;
  attemptsCount?: number;
  createdAt: string;
}

export function useAssessmentPersistence(options: AssessmentPersistenceOptions) {
  const { model, emit } = options;

  const saving = ref(false);
  const publishing = ref(false);
  const previewMode = ref(false);
  const showBankDrawer = ref(false);
  const showVersions = ref(false);
  const versions = ref<AssessmentVersion[]>([]);
  const toastMessage = ref<string | null>(null);
  const errorMessage = ref<string | null>(null);
  let expectedUpdatedAt: string | undefined;

  function showToast(msg: string): void {
    toastMessage.value = msg;
    setTimeout(() => {
      if (toastMessage.value === msg) {
        toastMessage.value = null;
      }
    }, 3500);
  }

  function mapServerError(err: unknown): string {
    const raw = err instanceof Error ? err.message : String(err ?? '');
    if (raw.includes('activity_changed')) return actT('errorActivityChanged');
    if (raw.includes('published_version_immutable')) return actT('errorPublishedImmutable');
    if (raw.includes('access_denied') || raw.includes('forbidden'))
      return actT('errorAccessDenied');
    if (raw.includes('title_required')) return actT('validationTitleRequired');
    if (raw.includes('empty_assessment_questions')) return actT('validationQuestionsRequired');
    if (raw.includes('insufficient_matching_pairs') || raw.includes('invalid_matching_pair')) {
      return actT('validationPairsRequired', { num: '?' });
    }
    if (raw.includes('insufficient_ordering_items') || raw.includes('invalid_ordering_item')) {
      return actT('validationOrderingRequired', { num: '?' });
    }
    return actT('errorSaveFailed');
  }

  function validateBeforeSave(forPublish: boolean): string | null {
    if (!model.title.value.trim()) {
      return actT('validationTitleRequired');
    }
    if (model.questions.value.some((q) => q.media?.url.trim() && !assessmentMedia(q.media))) {
      return i18n.global.t('media.invalidLink');
    }
    if (!forPublish) {
      return null;
    }
    if (model.questions.value.length === 0) {
      return actT('validationQuestionsRequired');
    }
    for (let i = 0; i < model.questions.value.length; i += 1) {
      const q = model.questions.value[i]!;
      const num = i + 1;
      if (!q.prompt.trim()) {
        return actT('validationPromptRequired', { num });
      }
      if (q.type === 'single_choice' || q.type === 'multi_choice') {
        const opts = q.options ?? [];
        if (opts.length < 2 || opts.some((o) => !o.label.trim())) {
          return actT('validationOptionsRequired', { num });
        }
        if (q.type === 'single_choice') {
          if (!q.answerKey || !opts.some((o) => o.id === q.answerKey)) {
            return actT('validationAnswerRequired', { num });
          }
        } else {
          if (!Array.isArray(q.answerKey) || q.answerKey.length === 0) {
            return actT('validationAnswerRequired', { num });
          }
        }
      } else if (q.type === 'true_false') {
        if (typeof q.answerKey !== 'boolean') {
          return actT('validationAnswerRequired', { num });
        }
      } else if (q.type === 'short_text') {
        if (typeof q.answerKey !== 'string' || !q.answerKey.trim()) {
          return actT('validationAnswerRequired', { num });
        }
      } else if (q.type === 'numeric') {
        if (q.answerKey === '' || q.answerKey === null || Number.isNaN(Number(q.answerKey))) {
          return actT('validationAnswerRequired', { num });
        }
      } else if (q.type === 'matching') {
        const pairs = q.pairs ?? [];
        const leftSet = new Set(pairs.map((p) => p.left.trim()).filter(Boolean));
        if (
          pairs.length < 2 ||
          pairs.some((p) => !p.left.trim() || !p.right.trim()) ||
          leftSet.size !== pairs.length
        ) {
          return actT('validationPairsRequired', { num });
        }
        options.questionActions.syncMatchingAnswerKey(q);
      } else if (q.type === 'ordering') {
        const items = q.items ?? [];
        if (items.length < 2 || items.some((it) => !it.trim())) {
          return actT('validationOrderingRequired', { num });
        }
        options.questionActions.syncOrderingAnswerKey(q);
      }
    }
    return null;
  }

  function serializeQuestions(): Array<Record<string, unknown>> {
    return model.questions.value.map((q) => {
      if (q.type === 'matching') options.questionActions.syncMatchingAnswerKey(q);
      if (q.type === 'ordering') options.questionActions.syncOrderingAnswerKey(q);
      const media = assessmentMedia(q.media);
      return {
        id: q.id,
        type: q.type,
        questionType: q.type,
        prompt: q.prompt.trim(),
        points: Math.max(1, Math.min(100, Number(q.points) || 1)),
        options: q.options,
        pairs: q.pairs,
        items: q.items,
        tolerance: q.tolerance,
        content: {
          prompt: q.prompt.trim(),
          ...(media ? { media } : {}),
          ...(q.options ? { options: q.options } : {}),
          ...(q.pairs ? { pairs: q.pairs } : {}),
          ...(q.items ? { items: q.items } : {}),
          ...(q.tolerance !== undefined ? { tolerance: q.tolerance } : {}),
        },
        answerKey: q.answerKey,
        explanation: q.explanation ?? '',
      };
    });
  }

  function buildPayload(publish: boolean): Record<string, unknown> {
    const timeLimitSeconds =
      model.timeLimitMinutes.value !== null && model.timeLimitMinutes.value > 0
        ? Math.max(30, Math.min(14400, Math.round(model.timeLimitMinutes.value * 60)))
        : null;

    const serializedQuestions = serializeQuestions();

    return {
      pluginCode: 'platform-assessment',
      title: model.title.value.trim(),
      description: model.description.value.trim(),
      instructions: model.instructions.value.trim(),
      visibility: model.openPractice.value ? 'public_catalog' : 'organization',
      timeLimitSeconds,
      passingScorePercent: Math.max(0, Math.min(100, Number(model.passingScorePercent.value) || 0)),
      maxAttempts: Math.max(0, Math.min(20, Number(model.maxAttempts.value) || 0)),
      gradingPolicy: model.gradingPolicy.value,
      config: {
        shuffleQuestions: model.shuffleQuestions.value,
        shuffleOptions: model.shuffleOptions.value,
        revealAnswersPolicy: model.revealAnswersPolicy.value,
        openPractice: model.openPractice.value,
        examOnly: !model.openPractice.value,
      },
      content: { questions: serializedQuestions },
      publish,
    };
  }

  async function loadAssessment(): Promise<void> {
    if (!model.currentId.value) {
      model.markClean();
      return;
    }
    model.loading.value = true;
    errorMessage.value = null;
    try {
      const act = await activityApi.getActivity(options.organizationId, model.currentId.value);
      expectedUpdatedAt = act.updatedAt;
      const cfg = (act.config ?? {}) as Record<string, unknown>;
      model.title.value = act.title;
      model.description.value = act.description ?? '';
      model.instructions.value = act.instructions ?? '';
      model.status.value = act.status;
      model.versionNumber.value = act.versionNumber ?? 1;
      model.openPractice.value = Boolean(cfg.openPractice ?? act.visibility === 'public_catalog');
      model.passingScorePercent.value = act.passingScorePercent ?? 60;
      model.timeLimitMinutes.value = act.timeLimitSeconds
        ? Math.round(act.timeLimitSeconds / 60)
        : null;
      model.maxAttempts.value = act.maxAttempts ?? 1;
      model.shuffleQuestions.value = Boolean(cfg.shuffleQuestions);
      model.shuffleOptions.value = Boolean(cfg.shuffleOptions);
      model.revealAnswersPolicy.value = (act.revealAnswersPolicy ??
        cfg.revealAnswersPolicy ??
        'after_grading') as typeof model.revealAnswersPolicy.value;
      model.gradingPolicy.value = (act.gradingPolicy ??
        'highest') as typeof model.gradingPolicy.value;
      const rawQs = Array.isArray(act.content?.questions) ? act.content.questions : [];
      model.questions.value = rawQs.map((q) =>
        model.normalizeLoadedQuestion(q as Record<string, unknown>),
      );
      model.editingNewVersion.value = false;
      model.markClean();
    } catch (err) {
      errorMessage.value = mapServerError(err);
    } finally {
      model.loading.value = false;
    }
  }

  async function saveDraft(): Promise<void> {
    if (
      saving.value ||
      publishing.value ||
      model.isReadOnly.value ||
      model.status.value === 'PUBLISHED'
    )
      return;
    const validationError = validateBeforeSave(false);
    if (validationError) {
      errorMessage.value = validationError;
      return;
    }
    errorMessage.value = null;
    saving.value = true;
    try {
      const payload = buildPayload(false);
      const saved = model.currentId.value
        ? await activityApi.updateActivity(options.organizationId, model.currentId.value, {
            ...payload,
            expectedUpdatedAt,
          })
        : await activityApi.createActivity(options.organizationId, payload);
      expectedUpdatedAt = saved.updatedAt;
      model.currentId.value = saved.id;
      model.status.value = saved.status;
      model.versionNumber.value = saved.versionNumber ?? model.versionNumber.value;
      model.markClean();
      showToast(actT('draftNotice'));
      emit('saved', saved);
    } catch (err) {
      errorMessage.value = mapServerError(err);
    } finally {
      saving.value = false;
    }
  }

  async function publishTest(): Promise<void> {
    if (saving.value || publishing.value || model.isPublishedLocked.value) return;
    const validationError = validateBeforeSave(true);
    if (validationError) {
      errorMessage.value = validationError;
      return;
    }
    errorMessage.value = null;
    publishing.value = true;
    try {
      const payload = buildPayload(true);
      const published = model.currentId.value
        ? await activityApi.updateActivity(options.organizationId, model.currentId.value, {
            ...payload,
            expectedUpdatedAt,
          })
        : await activityApi.createActivity(options.organizationId, payload);
      expectedUpdatedAt = published.updatedAt;
      model.currentId.value = published.id;
      model.status.value = 'PUBLISHED';
      model.versionNumber.value = published.versionNumber ?? model.versionNumber.value;
      model.editingNewVersion.value = false;
      model.markClean();
      showToast(actT('publishedNotice'));
      emit('published', published);
    } catch (err) {
      errorMessage.value = mapServerError(err);
    } finally {
      publishing.value = false;
    }
  }

  async function duplicateAsDraft(): Promise<void> {
    if (saving.value || publishing.value) return;
    errorMessage.value = null;
    saving.value = true;
    try {
      if (model.currentId.value) {
        const copy = await activityApi.duplicateActivity(
          options.organizationId,
          model.currentId.value,
        );
        model.currentId.value = copy.id;
        model.status.value = 'DRAFT';
        model.editingNewVersion.value = false;
        await loadAssessment();
        emit('duplicated', copy.id);
        showToast(actT('draftNotice'));
      }
    } catch (err) {
      errorMessage.value = mapServerError(err);
    } finally {
      saving.value = false;
    }
  }

  async function toggleVersionHistory(): Promise<void> {
    if (showVersions.value) {
      showVersions.value = false;
      return;
    }
    if (!model.currentId.value) return;
    showVersions.value = true;
    try {
      versions.value = await activityApi.listVersions(
        options.organizationId,
        model.currentId.value,
      );
    } catch {
      versions.value = [];
    }
  }

  const previewExercise = computed<Record<string, unknown>>(() => ({
    timeLimitSeconds: model.timeLimitMinutes.value ? model.timeLimitMinutes.value * 60 : null,
    questions: model.questions.value.map((q) => ({
      id: q.id,
      questionType: q.type,
      points: q.points,
      content: {
        prompt: q.prompt || actT('quizPromptPlaceholder'),
        media: assessmentMedia(q.media),
        options: q.options?.map((o) => ({ value: o.id, label: o.label || o.id })),
        pairs: q.pairs,
        items: q.items,
      },
    })),
  }));

  function importFromBank(q: AssessmentQuestion): void {
    if (model.isReadOnly.value) return;
    model.questions.value.push(q);
    showBankDrawer.value = false;
    showToast(actT('importedFromBankNotice'));
  }

  async function saveToBank(question: AssessmentQuestion): Promise<void> {
    errorMessage.value = null;
    const content: Record<string, unknown> = {
      prompt: question.prompt,
      media: assessmentMedia(question.media),
      options: question.options,
      pairs: question.pairs,
      items: question.items,
      tolerance: question.tolerance,
    };
    const payload = {
      questionType: question.type,
      content,
      answerKey: question.answerKey ?? (question.type === 'long_text' ? '' : null),
      explanation: question.explanation ?? '',
      defaultPoints: Math.max(1, Number(question.points) || 1),
      difficulty: 1,
      category: 'general',
    };

    try {
      await activityApi.createQuestionBankItem(options.organizationId, payload);
      showToast(actT('savedToBankNotice'));
    } catch (err) {
      errorMessage.value = mapServerError(err);
    }
  }

  return {
    saving,
    publishing,
    previewMode,
    showBankDrawer,
    showVersions,
    versions,
    toastMessage,
    errorMessage,
    showToast,
    mapServerError,
    validateBeforeSave,
    serializeQuestions,
    buildPayload,
    loadAssessment,
    saveDraft,
    publishTest,
    duplicateAsDraft,
    toggleVersionHistory,
    previewExercise,
    importFromBank,
    saveToBank,
  };
}
