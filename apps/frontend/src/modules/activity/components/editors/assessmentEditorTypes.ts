import type { AssessmentQuestion } from '@/modules/activity/assessmentTypes';
import type { AssessmentQuestionActions } from '../../composables/useAssessmentQuestions';

export interface QuestionEditorProps {
  quiz?: boolean;
  question: AssessmentQuestion;
  isReadOnly: boolean;
  actions: AssessmentQuestionActions;
}
