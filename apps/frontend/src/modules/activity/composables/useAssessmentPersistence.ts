import { computed, onScopeDispose, ref } from 'vue';
import { useOrganizationMutation } from '@/shared/composables/useOrganizationResource';
import { i18n } from '@/shared/i18n';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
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
  initialActivity?: ActivityItem;
  model: AssessmentEditorModel;
  questionActions: QuestionActions;
  emit: AssessmentPersistenceEmit;
}

export function useAssessmentPersistence(options: AssessmentPersistenceOptions) {
  const { model, emit } = options;

  const write = useOrganizationMutation(() => options.organizationId);
  const publishingNow = ref(false);
  const busy = computed(() => write.busy.value || write.uncertain.value);
  const publishing = computed(() => write.busy.value && publishingNow.value);
  const saving = computed(() => write.busy.value && !publishingNow.value);
  const previewMode = ref(false);
  const showBankDrawer = ref(false);
  const toastMessage = ref<string | null>(null);
  const validation = ref<string | null>(null);
  const invalidQuestionId = ref<string>();
  const errorMessage = computed(
    () =>
      validation.value ||
      (write.uncertain.value
        ? actT('activityUncertain')
        : write.error.value
          ? mapServerError(write.error.value)
          : null),
  );
  let original = options.initialActivity;
  let loadedQuestions = '';
  let toastTimer: ReturnType<typeof setTimeout> | undefined;
  onScopeDispose(() => clearTimeout(toastTimer));

  function showToast(msg: string): void {
    clearTimeout(toastTimer);
    toastMessage.value = msg;
    toastTimer = setTimeout(() => {
      toastMessage.value = null;
    }, 3500);
  }

  function mapServerError(err: unknown, fallback = actT('errorSaveFailed')): string {
    const raw = err instanceof ApiError ? err.code : err instanceof Error ? err.message : '';
    if (raw.includes('activity_changed')) return actT('errorActivityChanged');
    if (raw.includes('module_unavailable')) return actT('activityUnavailable');
    if (raw.includes('published_version_immutable')) return actT('errorPublishedImmutable');
    if (raw.includes('access_denied') || raw.includes('forbidden'))
      return actT('errorAccessDenied');
    if (raw.includes('title_required')) return actT('validationTitleRequired');
    if (raw.includes('invalid_quiz_board')) return actT('quizBoardError');
    if (raw.includes('invalid_quiz_options')) return actT('quizOptionsError', { num: '?' });
    if (raw.includes('empty_assessment_questions')) return actT('validationQuestionsRequired');
    if (raw.includes('insufficient_matching_pairs') || raw.includes('invalid_matching_pair')) {
      return actT('validationPairsRequired', { num: '?' });
    }
    if (raw.includes('insufficient_ordering_items') || raw.includes('invalid_ordering_item')) {
      return actT('validationOrderingRequired', { num: '?' });
    }
    return resolveErrorMessage(err, fallback);
  }

  function validateBeforeSave(forPublish: boolean): string | null {
    invalidQuestionId.value = undefined;
    if (!model.title.value.trim()) {
      return actT(model.quiz ? 'titleRequired' : 'validationTitleRequired');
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
    if (model.quiz) {
      const regular = model.questions.value.filter((q) => !q.final);
      if (
        !regular.length ||
        model.questions.value.length - regular.length > 1 ||
        model.questions.value.length > 100 ||
        new Set(regular.map((q) => q.topic?.trim() ?? '')).size > 12
      ) {
        return actT('quizBoardError');
      }
    }
    for (let i = 0; i < model.questions.value.length; i += 1) {
      const q = model.questions.value[i]!;
      const num = i + 1;
      invalidQuestionId.value = q.id;
      if (
        model.quiz &&
        (q.type !== 'single_choice' ||
          !Number.isInteger(q.points) ||
          q.points < 1 ||
          q.points > 1000 ||
          (q.topic?.length ?? 0) > 60)
      ) {
        return actT('quizQuestionError', { num });
      }
      if (!q.prompt.trim()) {
        return actT('validationPromptRequired', { num });
      }
      if (q.type === 'single_choice' || q.type === 'multi_choice') {
        const opts = q.options ?? [];
        if (
          model.quiz &&
          (opts.length > 8 ||
            opts.some((o) => o.label.length > 300) ||
            new Set(opts.map((o) => o.label.trim().toLowerCase())).size !== opts.length)
        ) {
          return actT('quizOptionsError', { num });
        }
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
    invalidQuestionId.value = undefined;
    return null;
  }

  function serializeQuestions(): Array<Record<string, unknown>> {
    return model.questions.value.map((q) => {
      if (q.type === 'matching') options.questionActions.syncMatchingAnswerKey(q);
      if (q.type === 'ordering') options.questionActions.syncOrderingAnswerKey(q);
      const media = assessmentMedia(q.media);
      if (model.quiz) {
        return {
          id: q.id,
          questionType: 'single_choice',
          points: Number(q.points),
          topic: q.topic?.trim() ?? '',
          final: q.final === true,
          content: {
            prompt: q.prompt.trim(),
            options: q.options?.map((opt) => ({ id: opt.id, label: opt.label.trim() })),
            ...(media ? { media } : {}),
          },
          answerKey: q.answerKey,
          explanation: q.explanation ?? '',
        };
      }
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

  function timeInMinutes(act: ActivityItem) {
    return act.timeLimitSeconds ? Math.round(act.timeLimitSeconds / 60) : null;
  }

  function practiceEnabled(act: ActivityItem) {
    return Boolean(act.config?.openPractice ?? act.visibility === 'public_catalog');
  }

  function duration() {
    if (original && model.timeLimitMinutes.value === timeInMinutes(original))
      return original.timeLimitSeconds;
    return model.timeLimitMinutes.value !== null && model.timeLimitMinutes.value > 0
      ? Math.max(30, Math.min(14400, Math.round(model.timeLimitMinutes.value * 60)))
      : null;
  }

  function buildPayload(publish: boolean): Record<string, unknown> {
    const practiceChanged = !original || practiceEnabled(original) !== model.openPractice.value;
    const questionsChanged = !original || loadedQuestions !== JSON.stringify(model.questions.value);
    return {
      pluginCode: model.pluginCode,
      title: model.title.value.trim(),
      description: model.description.value.trim(),
      instructions: model.instructions.value.trim(),
      ...(practiceChanged
        ? { visibility: model.openPractice.value ? 'public_catalog' : 'organization' }
        : {}),
      timeLimitSeconds: duration(),
      passingScorePercent: Math.max(0, Math.min(100, Number(model.passingScorePercent.value) || 0)),
      maxAttempts: Math.max(0, Math.min(20, Number(model.maxAttempts.value) || 0)),
      gradingPolicy: model.gradingPolicy.value,
      config: {
        shuffleQuestions: model.shuffleQuestions.value,
        shuffleOptions: model.shuffleOptions.value,
        revealAnswersPolicy: model.revealAnswersPolicy.value,
        ...(practiceChanged
          ? { openPractice: model.openPractice.value, examOnly: !model.openPractice.value }
          : {}),
      },
      // The server retains omitted fields. A metadata edit must not rewrite answer keys.
      ...(questionsChanged
        ? { content: { ...original?.content, questions: serializeQuestions() } }
        : {}),
      publish,
    };
  }

  function initialize(act?: ActivityItem): void {
    if (act) {
      const cfg = (act.config ?? {}) as Record<string, unknown>;
      model.title.value = act.title;
      model.description.value = act.description ?? '';
      model.instructions.value = act.instructions ?? '';
      model.status.value = act.status;
      model.versionNumber.value = act.versionNumber ?? 1;
      model.openPractice.value = practiceEnabled(act);
      model.passingScorePercent.value = act.passingScorePercent ?? 60;
      model.timeLimitMinutes.value = timeInMinutes(act);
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
    }
    if (model.quiz && !model.questions.value.length && !model.isReadOnly.value) {
      options.questionActions.addQuestion('single_choice');
    }
    loadedQuestions = JSON.stringify(model.questions.value);
    model.markClean();
  }

  initialize(original);

  async function save(publish: boolean): Promise<void> {
    if (busy.value || model.isReadOnly.value || (!publish && model.status.value === 'PUBLISHED'))
      return;
    validation.value = validateBeforeSave(publish);
    if (validation.value) return;
    publishingNow.value = publish;
    toastMessage.value = null;
    const payload = buildPayload(publish);
    const id = model.currentId.value;
    await write.run(
      () =>
        id
          ? activityApi.updateActivity(options.organizationId, id, {
              ...payload,
              expectedUpdatedAt: original?.updatedAt,
            })
          : activityApi.createActivity(options.organizationId, payload),
      (saved) => {
        original = saved;
        loadedQuestions = JSON.stringify(model.questions.value);
        model.currentId.value = saved.id;
        model.status.value = saved.status;
        model.versionNumber.value = saved.versionNumber ?? model.versionNumber.value;
        model.editingNewVersion.value = false;
        model.markClean();
        showToast(
          actT(
            model.quiz
              ? publish
                ? 'quizPublished'
                : 'quizDraftSaved'
              : publish
                ? 'publishedNotice'
                : 'draftNotice',
          ),
        );
        if (publish) emit('published', saved);
        else emit('saved', saved);
      },
    );
  }

  async function duplicateAsDraft(): Promise<void> {
    const id = model.currentId.value;
    if (busy.value || !id || model.isDirty.value) return;
    validation.value = null;
    publishingNow.value = false;
    await write.run(
      () => activityApi.duplicateActivity(options.organizationId, id),
      (copy) => emit('duplicated', copy.id),
    );
  }

  const previewExercise = computed<Record<string, unknown>>(() => ({
    timeLimitSeconds: duration(),
    ...(model.quiz
      ? {
          board: Object.fromEntries(
            model.questions.value.map((q) => [
              q.id,
              { topic: q.topic?.trim() ?? '', final: q.final === true },
            ]),
          ),
        }
      : {}),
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
    if (model.isReadOnly.value || busy.value) return;
    if (model.quiz && (q.type !== 'single_choice' || model.questions.value.length >= 100)) return;
    model.questions.value.push(q);
    showBankDrawer.value = false;
    showToast(actT('importedFromBankNotice'));
  }

  async function saveToBank(question: AssessmentQuestion): Promise<void> {
    if (model.isReadOnly.value || busy.value) return;
    validation.value = null;
    publishingNow.value = false;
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
      defaultPoints: Math.min(100, Math.max(1, Number(question.points) || 1)),
      difficulty: 1,
      category: 'general',
    };

    await write.run(
      () => activityApi.createQuestionBankItem(options.organizationId, payload),
      () => showToast(actT('savedToBankNotice')),
    );
  }

  return {
    busy,
    saving,
    publishing,
    previewMode,
    showBankDrawer,
    toastMessage,
    errorMessage,
    invalidQuestionId,
    saveDraft: () => save(false),
    publishTest: () => save(true),
    duplicateAsDraft,
    previewExercise,
    importFromBank,
    saveToBank,
  };
}
