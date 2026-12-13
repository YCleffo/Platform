import type { EducationContext } from './educationTypes';

const EDUCATION_REDIRECT_PATTERN =
  /^\/(parent|education\/(?:parent-activate|contexts|profile|interface)|today|calendar|people|messages|more|lessons|groups|students|student|programs|devices|materials|notifications|attention|homework)(?:[/?#]|$)/;
const ASSESSMENT_REDIRECT_PATTERN =
  /^\/assessments(?:\/(?:new|[\w-]+\/(?:edit|results(?:\/[\w-]+)?)))?\/?(?:[?#]|$)/;

export function isEducationActivationTarget(path: string): boolean {
  return /^\/(parent\/activate|education\/student-activate)(?:[?#]|$)/.test(path);
}

export function safeEducationRedirect(path: string): string | null {
  return isEducationActivationTarget(path) ||
    EDUCATION_REDIRECT_PATTERN.test(path) ||
    ASSESSMENT_REDIRECT_PATTERN.test(path)
    ? path
    : null;
}

export function educationContexts(
  context: EducationContext,
): Array<{ kind: 'teacher' | 'student' | 'parent'; path: string }> {
  const choices: Array<{ kind: 'teacher' | 'student' | 'parent'; path: string }> = [];
  if (context.organizations.some((org) => org.teacher))
    choices.push({ kind: 'teacher', path: '/today' });
  if (context.organizations.some((org) => org.student))
    choices.push({ kind: 'student', path: '/student/home' });
  if (context.organizations.some((org) => org.parent))
    choices.push({ kind: 'parent', path: '/parent/home' });
  return choices;
}

export function educationLanding(context: EducationContext): string {
  const choices = educationContexts(context);
  return choices.length === 1
    ? choices[0]!.path
    : choices.length > 1
      ? '/education/contexts'
      : '/parent/activate';
}
