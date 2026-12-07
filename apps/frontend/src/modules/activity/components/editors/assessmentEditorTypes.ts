import type { AssessmentQuestion } from '@/modules/education/activityTypes';
import type { AssessmentQuestionActions } from '../../composables/useAssessmentQuestions';

export interface QuestionEditorProps {
  question: AssessmentQuestion;
  isReadOnly: boolean;
  actions: AssessmentQuestionActions;
}
