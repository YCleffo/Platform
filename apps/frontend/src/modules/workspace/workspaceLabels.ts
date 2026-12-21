import { codeLabel } from '@/shared/i18n/codeLabel';

export function categoryLabel(category: string): string {
  return codeLabel(`workspace.cat_${category}`, category, 'common.otherCategory');
}

export function operationStatusLabel(status: string): string {
  const value = status === 'committed' ? 'completed' : status;
  return codeLabel(`workspace.operationStatus.${value}`, value);
}

export function operationTitle(code: string, title?: string): string {
  // A title supplied by a user or provider is content. Core returns the
  // action key itself for operations without their own title.
  if (title && title !== code) return title;
  return codeLabel(
    `workspace.operationName.${code.replaceAll('.', '_')}`,
    code,
    'workspace.otherOperation',
  );
}

export function operationError(code?: string | null): string {
  return codeLabel(undefined, code, 'workspace.operationFailed');
}
