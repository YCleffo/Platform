export const QUESTION_TYPES = [
  'single_choice',
  'multi_choice',
  'true_false',
  'short_text',
  'long_text',
  'numeric',
  'matching',
  'ordering',
] as const;

export type QuestionType = (typeof QUESTION_TYPES)[number];

export function isAssessmentQuestionType(value: string): value is QuestionType {
  return QUESTION_TYPES.some((type) => type === value);
}

export interface AssessmentOption {
  id: string;
  label: string;
}

export interface MatchingPair {
  left: string;
  right: string;
}

export interface AssessmentQuestionView {
  id: string;
  questionType: string;
  points: number;
  content: {
    prompt?: string;
    media?: unknown;
    options?: Array<string | { id?: string; value?: string; label?: string }>;
    pairs?: Array<{ left: string; right?: string }>;
    items?: string[];
  };
}

export interface AssessmentQuestion {
  id: string;
  type: QuestionType;
  prompt: string;
  topic?: string;
  final?: boolean;
  media?: { kind: 'audio' | 'video'; url: string };
  points: number;
  options?: AssessmentOption[];
  pairs?: MatchingPair[];
  items?: string[];
  answerKey?: unknown;
  explanation?: string;
  tolerance?: number;
}

export type AssessmentPluginCode = 'platform-assessment' | 'platform-quiz';

export interface AssessmentQuestionEvaluation {
  questionId: string;
  type: QuestionType;
  correct: boolean;
  earnedPoints: number;
  possiblePoints: number;
  explanation?: string;
  correctAnswer?: unknown;
  clientAnswer?: unknown;
}

export interface AssessmentResult {
  attemptId?: string;
  score: number;
  maxScore: number;
  percentage: number;
  passed: boolean;
  passingScorePercent: number;
  totalQuestions: number;
  correctQuestions: number;
  elapsedSeconds: number;
  questions?: AssessmentQuestionEvaluation[];
}

export interface QuestionBankItem {
  id: string;
  difficulty: 1 | 2 | 3;
  questionType: QuestionType;
  content: {
    prompt: string;
    media?: AssessmentQuestion['media'];
    options?: AssessmentOption[];
    pairs?: MatchingPair[];
    items?: string[];
    tolerance?: number;
  };
  answerKey: unknown;
  explanation: string;
  defaultPoints: number;
}
