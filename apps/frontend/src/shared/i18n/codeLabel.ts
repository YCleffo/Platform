import { i18n } from './index';

export function isDiagnosticCode(code: unknown): code is string {
  return typeof code === 'string' && /^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,119}$/.test(code);
}

export function labelWithCode(label: string, code: unknown): string {
  return isDiagnosticCode(code) ? `${label} (${code})` : label;
}

/** Resolve a machine value without missing-key warnings or displaying arbitrary diagnostics. */
export function codeLabel(
  key: string | undefined,
  code: string | null | undefined,
  fallbackKey = 'common.otherStatus',
): string {
  const { t, te } = i18n.global;
  if (isDiagnosticCode(code) && key && te(key)) return t(key);
  return labelWithCode(t(fallbackKey), code);
}

export function moduleLabel(code: string): string {
  const name = `moduleNames.${code}`;
  const directory = code === 'device_management' ? 'devices' : code;
  return codeLabel(
    i18n.global.te(name) ? name : `workspace.directory.${directory}.name`,
    code,
    'common.otherModule',
  );
}
