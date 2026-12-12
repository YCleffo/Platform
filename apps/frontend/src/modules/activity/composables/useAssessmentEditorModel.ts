import { computed, ref } from 'vue';
import type { AssessmentQuestion, QuestionType } from '@/modules/activity/assessmentTypes';
import { assessmentMedia } from '../assessmentMedia';
import { nextId } from './useAssessmentQuestions';

export type AssessmentStatus = 'DRAFT' | 'PUBLISHED' | 'CLOSED' | 'ARCHIVED';
export type RevealAnswersPolicy = 'never' | 'immediate' | 'after_grading' | 'deadline';
export type GradingPolicy = 'highest' | 'latest' | 'average';

export interface AssessmentEditorModelOptions {
  assessmentId?: string;
}

export function useAssessmentEditorModel(options: AssessmentEditorModelOptions) {
  const currentId = ref<string | undefined>(options.assessmentId);
  const title = ref('');
  const description = ref('');
  const instructions = ref('');
  const status = ref<AssessmentStatus>('DRAFT');
  const versionNumber = ref<number>(1);
  const openPractice = ref(false);
  const passingScorePercent = ref(60);
  const timeLimitMinutes = ref<number | null>(30);
  const maxAttempts = ref(1);
  const shuffleQuestions = ref(false);
  const shuffleOptions = ref(false);
  const revealAnswersPolicy = ref<RevealAnswersPolicy>('after_grading');
  const gradingPolicy = ref<GradingPolicy>('highest');
  const questions = ref<AssessmentQuestion[]>([]);
  const initialSnapshot = ref('');
  const loading = ref(false);
  const editingNewVersion = ref(false);

  const isPublishedLocked = computed(
    () => status.value === 'PUBLISHED' && !editingNewVersion.value,
  );

  const isReadOnly = computed(
    () => isPublishedLocked.value || status.value === 'CLOSED' || status.value === 'ARCHIVED',
  );

  const totalPoints = computed(() =>
    questions.value.reduce((acc, q) => acc + Math.max(1, Number(q.points) || 1), 0),
  );

  function normalizeLoadedQuestion(raw: Record<string, unknown>): AssessmentQuestion {
    const type = String(raw.type ?? raw.questionType ?? 'single_choice') as QuestionType;
    const content = (
      typeof raw.content === 'object' && raw.content !== null ? raw.content : {}
    ) as Record<string, unknown>;
    const prompt = String(raw.prompt ?? content.prompt ?? '');
    const points = Number(raw.points ?? raw.defaultPoints ?? 1) || 1;
    const explanation = typeof raw.explanation === 'string' ? raw.explanation : '';
    const tolerance =
      typeof raw.tolerance === 'number'
        ? raw.tolerance
        : typeof content.tolerance === 'number'
          ? content.tolerance
          : undefined;

    const rawOptions = Array.isArray(raw.options)
      ? raw.options
      : Array.isArray(content.options)
        ? content.options
        : undefined;
    const options = rawOptions?.map((opt) => {
      if (typeof opt === 'string') {
        return { id: opt, label: opt };
      }
      const o = opt as Record<string, unknown>;
      return {
        id: String(o.id ?? o.value ?? nextId('opt')),
        label: String(o.label ?? o.value ?? o.id ?? ''),
      };
    });

    const rawPairs = Array.isArray(raw.pairs)
      ? raw.pairs
      : Array.isArray(content.pairs)
        ? content.pairs
        : undefined;
    const pairs = rawPairs?.map((p) => {
      const pair = p as Record<string, unknown>;
      return { left: String(pair.left ?? ''), right: String(pair.right ?? '') };
    });

    const rawItems = Array.isArray(raw.items)
      ? raw.items
      : Array.isArray(content.items)
        ? content.items
        : undefined;
    const items = rawItems?.map((it) => String(it));

    return {
      id: String(raw.id ?? nextId('q')),
      type,
      prompt,
      media: assessmentMedia(content.media ?? raw.media),
      points,
      options,
      pairs,
      items,
      tolerance,
      answerKey: raw.answerKey ?? raw.answer_key,
      explanation,
    };
  }

  function buildSnapshot(): string {
    return JSON.stringify({
      title: title.value,
      description: description.value,
      instructions: instructions.value,
      openPractice: openPractice.value,
      passingScorePercent: passingScorePercent.value,
      timeLimitMinutes: timeLimitMinutes.value,
      maxAttempts: maxAttempts.value,
      shuffleQuestions: shuffleQuestions.value,
      shuffleOptions: shuffleOptions.value,
      revealAnswersPolicy: revealAnswersPolicy.value,
      gradingPolicy: gradingPolicy.value,
      questions: questions.value,
    });
  }

  const isDirty = computed(() => {
    if (loading.value) return false;
    if (!initialSnapshot.value) return false;
    return buildSnapshot() !== initialSnapshot.value;
  });

  function markClean(): void {
    initialSnapshot.value = buildSnapshot();
  }

  return {
    currentId,
    title,
    description,
    instructions,
    status,
    versionNumber,
    openPractice,
    passingScorePercent,
    timeLimitMinutes,
    maxAttempts,
    shuffleQuestions,
    shuffleOptions,
    revealAnswersPolicy,
    gradingPolicy,
    questions,
    initialSnapshot,
    loading,
    editingNewVersion,
    isPublishedLocked,
    isReadOnly,
    totalPoints,
    normalizeLoadedQuestion,
    buildSnapshot,
    isDirty,
    markClean,
  };
}

export type AssessmentEditorModel = ReturnType<typeof useAssessmentEditorModel>;
