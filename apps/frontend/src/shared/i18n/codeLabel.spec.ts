import { afterEach, describe, expect, it, vi } from 'vitest';
import { i18n } from './index';
import { codeLabel, isDiagnosticCode, moduleLabel } from './codeLabel';

const initial = i18n.global.locale.value;
afterEach(() => {
  i18n.global.locale.value = initial;
  vi.restoreAllMocks();
});

describe('localized extension codes', () => {
  it.each(['ru', 'en'] as const)('resolves values in %s without missing-key warnings', (locale) => {
    i18n.global.locale.value = locale;
    const warn = vi.spyOn(console, 'warn');
    expect(moduleLabel('chat')).toBe(i18n.global.t('workspace.directory.chat.name'));
    expect(moduleLabel('device_management')).toBe(
      i18n.global.t('workspace.directory.devices.name'),
    );
    expect(moduleLabel('custom-module')).toBe(
      `${i18n.global.t('common.otherModule')} (custom-module)`,
    );
    expect(codeLabel('workspace.operationStatus.queued', 'queued')).toBe(
      i18n.global.t('workspace.operationStatus.queued'),
    );
    expect(codeLabel('workspace.operationStatus.future', 'future')).toContain('future');
    expect(codeLabel('workspace.operationStatus.future', 'future')).toContain(
      i18n.global.t('common.otherStatus'),
    );
    expect(warn).not.toHaveBeenCalled();
  });

  it('does not echo a diagnostic sentence, URL or payload as a code', () => {
    for (const input of [null, '', 'GET /data failed', 'https://internal', '{}', 'a'.repeat(121)]) {
      expect(isDiagnosticCode(input)).toBe(false);
      expect(codeLabel(undefined, input)).toBe(i18n.global.t('common.otherStatus'));
    }
    expect(isDiagnosticCode('auth.session.invalid')).toBe(true);
  });
});
