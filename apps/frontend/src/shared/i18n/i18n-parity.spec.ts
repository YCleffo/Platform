import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import { parse } from '@vue/compiler-sfc';
import { NodeTypes, type TemplateChildNode } from '@vue/compiler-dom';
import en from './messages/en';
import ru from './messages/ru';
import { actT } from '@/modules/activity/activityI18n';
import { mafiaT } from '@/modules/activity/mafia/mafiaI18n';
import { familyNoticeLabels, kindLabels } from '@/modules/notifications/notificationI18n';
import { chatT } from '@/modules/chat/chatI18n';
import { QUESTION_TYPES } from '@/modules/activity/assessmentTypes';
import { educationCopy } from '@/modules/education/i18n';
import { i18n } from './index';
import { SUPPORTED_LOCALES } from './locales';
import { shortcutActions } from '@/shared/navigation/shortcuts';
import { breadcrumbs } from '@/shared/navigation/breadcrumbs';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { ApiError, NetworkError, RequestAbortedError } from '@/shared/api/errors';

function collect(
  messages: Record<string, unknown>,
  prefix = '',
  out: Record<string, string> = {},
): Record<string, string> {
  for (const [key, value] of Object.entries(messages)) {
    const path = prefix === '' ? key : `${prefix}.${key}`;
    if (typeof value === 'string') {
      out[path] = value;
    } else if (typeof value === 'object' && value !== null) {
      collect(value as Record<string, unknown>, path, out);
    }
  }
  return out;
}

function getSourceFiles(dir: string, list: string[] = []): string[] {
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const full = resolve(dir, entry.name);
    if (entry.isDirectory()) {
      if (entry.name !== 'node_modules' && entry.name !== 'dist') {
        getSourceFiles(full, list);
      }
    } else if (/\.(vue|ts|css)$/.test(entry.name) && !entry.name.endsWith('.spec.ts')) {
      list.push(full);
    }
  }
  return list;
}

describe('i18n messages', () => {
  it('uses valid UTF-8 and has no common signs of misdecoded Russian text', () => {
    const srcDir = resolve(__dirname, '../..');
    const decoder = new TextDecoder('utf-8', { fatal: true });
    const corrupted =
      /\uFFFD|\u0412\u00b7|\u0432\u0402|[\u0420\u0421][\u2018-\u201E]|\u0420\u045F|(?:[\u00D0\u00D1][\u0080-\u00BF]){2,}/u;
    for (const file of getSourceFiles(srcDir)) {
      let source: string;
      try {
        source = decoder.decode(readFileSync(file));
      } catch {
        throw new Error(`Invalid UTF-8 in ${file}`);
      }
      expect(source.match(corrupted)?.[0], file).toBeUndefined();
    }
  });

  it('en and ru share the same keys', () => {
    expect(Object.keys(collect(en)).sort()).toEqual(Object.keys(collect(ru)).sort());
  });

  it('keeps placeholders and module dictionaries in sync and English free of Russian text', () => {
    const english = collect(i18n.global.getLocaleMessage('en'));
    const russian = collect(i18n.global.getLocaleMessage('ru'));
    expect(Object.keys(english).sort()).toEqual(Object.keys(russian).sort());
    const placeholders = (message: string) => [...new Set(message.match(/\{[\w-]+\}/g))].sort();
    const differences = Object.entries(english).filter(
      ([key, message]) =>
        /\p{Script=Cyrillic}/u.test(message) ||
        placeholders(message).join() !== placeholders(russian[key]!).join(),
    );
    expect(differences).toEqual([]);
    expect(chatT('title')).toBe(i18n.global.t('chat.title'));
    expect(mafiaT('title')).toBe(i18n.global.t('mafia.title'));
  });

  it.each([
    ['ru', 'слов/мин', 'Сопоставление', 'Средний', 'Опубликован'],
    ['en', 'WPM', 'Matching', 'Intermediate', 'Published'],
  ] as const)(
    'resolves Activity question types, statuses and validation in %s',
    (locale, wpm, matching, intermediate, published) => {
      const previousLocale = i18n.global.locale.value;
      i18n.global.locale.value = locale;
      try {
        for (const type of QUESTION_TYPES) {
          expect(actT(`questionType_${type}`)).not.toContain('questionType_');
        }
        for (const status of ['DRAFT', 'PUBLISHED', 'CLOSED', 'ARCHIVED'] as const) {
          expect(actT(`status${status}`)).not.toContain('activity.status');
        }
        expect(actT('questionType_matching')).toBe(matching);
        expect(actT('statusPUBLISHED')).toBe(published);
        expect(actT('difficulty2')).toBe(intermediate);
        expect(actT('typingWpm')).toBe(wpm);
        expect(actT('validationPromptRequired', { num: 17 })).toContain('17');
      } finally {
        i18n.global.locale.value = previousLocale;
      }
    },
  );

  it('covers system-generated inbox labels from the notification registry', () => {
    const registry = readFileSync(
      resolve(
        __dirname,
        '../../../../backend/src/Notifications/Application/NotificationTypeRegistry.php',
      ),
      'utf8',
    );
    const kinds = registry.match(/public const KINDS = \[([\s\S]*?)\];/)?.[1] ?? '';
    const registered = [...kinds.matchAll(/'([^']+)'\s*=>/g)].map(([, kind]) => kind);
    // User-authored chat, system announcements and test fixtures use their own content.
    const expected = registered.filter((kind) => !['message', 'system', 'fixture'].includes(kind!));
    expect([...Object.keys(kindLabels), ...Object.keys(familyNoticeLabels)].sort()).toEqual(
      expected.sort(),
    );
  });

  it.each([
    ['fr-FR', ['fr-FR', 'ru-RU'], 1, '', ru.workspace.notificationsReceived],
    ['ru-', ['en-GB'], 1, '', en.workspace.notificationsReceived],
    ['en-US', ['ru'], 1, '', en.workspace.notificationsReceived],
    ['de-DE', [], 1, '', en.workspace.notificationsReceived],
    ['ru', [], 2, 'Unsupported payload', ru.workspace.notificationsReceived],
    ['ru-RU', [], 1, 'From the sender', 'From the sender'],
  ] as const)(
    'renders Web Push messages for %s with preferences %j',
    async (language, languages, v, body, expected) => {
      const source = readFileSync(
        resolve(__dirname, '../../../public/platform-web-push.js'),
        'utf8',
      );
      type PushEvent = { data: { json(): object }; waitUntil(task: Promise<void>): void };
      const listeners = new Map<string, (event: PushEvent) => void>();
      const shown: string[] = [];
      const worker = {
        navigator: { language, languages },
        addEventListener: listeners.set.bind(listeners),
        registration: {
          showNotification: async (_title: string, options: { body: string }) => {
            shown.push(options.body);
          },
        },
      };
      runInNewContext(source, { ...worker, self: worker });
      const tasks: Promise<void>[] = [];
      listeners.get('push')!({
        data: { json: () => ({ v, body, token: '00000000-0000-4000-8000-000000000000' }) },
        waitUntil: (task) => tasks.push(task),
      });
      await Promise.all(tasks);
      expect(shown).toEqual([expected]);
    },
  );

  it('has no empty translations', () => {
    const locales: Array<[string, Record<string, string>]> = [
      ['en', collect(i18n.global.getLocaleMessage('en'))],
      ['ru', collect(i18n.global.getLocaleMessage('ru'))],
    ];
    for (const [locale, messages] of locales) {
      for (const [key, value] of Object.entries(messages)) {
        expect(value.trim().length, `${locale}:${key}`).toBeGreaterThan(0);
      }
    }
  });

  it.each(SUPPORTED_LOCALES)(
    'resolves registered messages and shortcut actions at runtime in %s',
    (locale) => {
      const messages = collect(i18n.global.getLocaleMessage(locale));
      for (const key of [...Object.values(kindLabels), ...Object.values(familyNoticeLabels)]) {
        expect(messages[key], key).toBeDefined();
      }
      for (const action of shortcutActions) {
        expect(messages[`shortcuts.${action}`], action).toBeDefined();
      }
      for (const [key, source] of Object.entries(messages)) {
        expect(i18n.global.te(key, locale), key).toBe(true);
        const named = Object.fromEntries(
          [...source.matchAll(/\{([\w-]+)\}/g)].map(([, arg]) => [arg, 2]),
        );
        const result = i18n.global.t(key, named, { locale });
        expect(result.trim(), key).not.toBe('');
        expect(result, key).not.toBe(key);
      }
    },
  );

  it('does not hardcode interface copy, accessible names or hints in Vue templates', () => {
    const exceptions = new Set([
      // Example identifiers and URLs, product names and language codes.
      'AccountCreateDialog.vue:placeholder:acme',
      'StudentFamilyPanel.vue:text:/parent/activate',
    ]);
    const copyProps = new Set([
      'aria-label',
      'aria-description',
      'label',
      'placeholder',
      'title',
      'alt',
      'description',
      'help',
      'empty-text',
      'error-message',
      'hint',
      'tooltip',
      'status-text',
      'retry-label',
      'empty-description',
      'empty-title',
      'confirm-label',
      'cancel-label',
      'search-placeholder',
      'summary',
      'caption',
    ]);
    const offenders: string[] = [];
    for (const file of getSourceFiles(resolve(__dirname, '../..')).filter((f) =>
      f.endsWith('.vue'),
    )) {
      const ast = parse(readFileSync(file, 'utf8'), { filename: file }).descriptor.template?.ast;
      if (!ast) continue;
      const check = (kind: string, content: string) => {
        const value = content.trim().replace(/\s+/g, ' ');
        if (!/\p{L}{2,}/u.test(value)) return;
        const signature = `${file.split(/[\\/]/).at(-1)}:${kind}:${value}`;
        if (!exceptions.has(signature)) offenders.push(signature);
      };
      function checkExpression(kind: string, expression: string) {
        // Check visible fallback branches and option labels, not translation keys or data codes.
        for (const [, literal] of expression.matchAll(/(?:\?|:|\|\|)\s*['"]([^'"]+)['"]/gu)) {
          if (literal && /\p{Script=Cyrillic}|\p{L}\s+\p{L}/u.test(literal)) check(kind, literal);
        }
      }
      function walk(node: TemplateChildNode) {
        if (node.type === NodeTypes.TEXT) check('text', node.content);
        if (
          node.type === NodeTypes.INTERPOLATION &&
          node.content.type === NodeTypes.SIMPLE_EXPRESSION
        ) {
          checkExpression('text', node.content.content);
          const literal = node.content.content.match(/^(['"])([^'"]*)\1$/);
          if (literal?.[2]) check('text', literal[2]);
        }
        if (node.type !== NodeTypes.ELEMENT) return;
        for (const prop of node.props) {
          if (prop.type === NodeTypes.ATTRIBUTE && prop.value && copyProps.has(prop.name)) {
            check(prop.name, prop.value.content);
          }
          if (
            prop.type === NodeTypes.DIRECTIVE &&
            prop.name === 'bind' &&
            prop.arg?.type === NodeTypes.SIMPLE_EXPRESSION &&
            prop.arg.isStatic &&
            (copyProps.has(prop.arg.content) || prop.arg.content === 'options') &&
            prop.exp?.type === NodeTypes.SIMPLE_EXPRESSION
          ) {
            const literal = prop.exp.content.match(/^(['"])([^'"]*)\1$/);
            if (literal?.[2] !== undefined) check(prop.arg.content, literal[2]);
            checkExpression(prop.arg.content, prop.exp.content);
          }
          if (
            prop.type === NodeTypes.DIRECTIVE &&
            prop.name === 'tooltip' &&
            prop.exp?.type === NodeTypes.SIMPLE_EXPRESSION
          ) {
            const literal = prop.exp.content.match(/^(['"])([^'"]*)\1$/);
            if (literal?.[2]) check('tooltip', literal[2]);
            checkExpression('tooltip', prop.exp.content);
          }
        }
        node.children.forEach(walk);
      }
      ast.children.forEach(walk);
    }
    expect(offenders).toEqual([]);
  });

  it.each(SUPPORTED_LOCALES)('resolves account and privacy breadcrumb labels in %s', (locale) => {
    const t = (key: string) => {
      expect(i18n.global.te(key, locale), key).toBe(true);
      return i18n.global.t(key, {}, { locale });
    };
    for (const route of [
      'admin-profile-consents',
      'admin-profile-privacy',
      'admin-profile-privacy-request',
      'admin-privacy-registry',
      'admin-security-mfa',
      'account-billing',
      'privacy',
    ]) {
      expect(breadcrumbs(route, { accountId: 'test-account' }, t).length, route).toBeGreaterThan(1);
    }
  });

  it.each(SUPPORTED_LOCALES)(
    'preserves localized errors and replaces unknown server details in %s',
    (locale) => {
      const previous = i18n.global.locale.value;
      i18n.global.locale.value = locale;
      try {
        const fallback = i18n.global.t('education.error');
        expect(resolveErrorMessage(new ApiError(500, 'unknown', 'internal trace'), fallback)).toBe(
          fallback,
        );
        expect(resolveErrorMessage(new Error('internal trace'), fallback)).toBe(fallback);
        expect(resolveErrorMessage(new NetworkError(), fallback)).toBe(
          i18n.global.t('errors.network'),
        );
        expect(resolveErrorMessage(new RequestAbortedError(), fallback)).toBe('');
      } finally {
        i18n.global.locale.value = previous;
      }
    },
  );

  it('checks for untranslated english in russian dictionary', () => {
    const enMap = collect(en);
    const ruMap = collect(ru);
    const whitelist = new Set([
      'picker.dateFormatEn',
      'navigation.core',
      'app.name',
      'admin.brandSubtitle',
    ]);
    for (const [key, enVal] of Object.entries(enMap)) {
      const ruVal = ruMap[key];
      if (enVal === ruVal && /[a-zA-Z]{4,}/.test(enVal)) {
        expect(whitelist.has(key), `Unexpected identical string at ${key}: "${enVal}"`).toBe(true);
      }
    }
  });

  it('provides Russian text for Education labels', () => {
    const technicalLabels = new Set(['csv', 'json', 'cpm']);
    for (const [key, [value]] of Object.entries(educationCopy)) {
      if (!/[A-Za-z]{2}/.test(value)) continue;
      const placeholdersRemoved = value.replace(/\{[\w]+\}/g, '');
      if (!/[A-Za-z]{2}/.test(placeholdersRemoved)) continue;
      expect(/\p{Script=Cyrillic}/u.test(value) || technicalLabels.has(key), key).toBe(true);
    }
  });

  it('every error code key resolves to a valid translation in both locales', () => {
    const enMap = collect(en);
    const ruMap = collect(ru);
    const codeKeys = [
      'operator.authorizationRequired',
      'coreCredentials.insecure',
      'coreCredentials.unsupported',
      'coreCredentials.cancelled',
      'coreCredentials.duplicate',
      'coreCredentials.origin',
      'coreCredentials.unavailable',
      'coreCredentials.popupBlocked',
      'coreCredentials.popupUnsupported',
      'coreCredentials.linkTimeout',
      'coreCredentials.linkCancelled',
      'coreSecurity.recentRequired',
      'coreCredentials.lastMethod',
      'coreCredentials.identityConflict',
      'coreCredentials.invalid',
      'errors.notFound',
      'coreCredentials.providerUnavailable',
      'coreProfile.invalidPreferences',
      'coreAuth.externalInvalid',
      'coreAuth.externalCancelled',
      'coreAuth.externalStorage',
      'auth.invalidCredentials',
      'auth.mfaInvalid',
      'coreAuth.linkInvalid',
      'errors.rate_limited',
      'coreAuth.temporarilyUnavailable',
      'coreAuth.restartLogin',
      'errors.invalidResponse',
      'admin.forbidden',
      'errors.sessionExpired',
      'auth.mfaExpired',
      'security.mfaRequired',
      'auth.resetInvalid',
      'auth.verifyLinkInvalid',
      'errors.email_unavailable',
      'errors.validation_failed',
      'errors.request_too_large',
      'errors.operationRejected',
      'errors.generic',
      'errors.network',
      'common.unexpectedError',
    ];
    for (const key of codeKeys) {
      expect(enMap[key], `en:${key}`).toBeDefined();
      expect(ruMap[key], `ru:${key}`).toBeDefined();
    }
  });

  it('all localization keys used in source files exist in both dictionaries', () => {
    const enMap = collect(i18n.global.getLocaleMessage('en'));
    const ruMap = collect(i18n.global.getLocaleMessage('ru'));
    const helpers: Record<string, string> = { actT: 'activity.', chatT: 'chat.', mafiaT: 'mafia.' };

    const srcDir = resolve(__dirname, '../..');
    const files = getSourceFiles(srcDir);
    const staticKeyRegex =
      /(\$t|\bt|\bte|\bactT|\bchatT|\bmafiaT)\(\s*['"`]([a-zA-Z0-9_.-]+)['"`]/g;
    const missingInEn: Array<{ file: string; key: string }> = [];
    const missingInRu: Array<{ file: string; key: string }> = [];

    const enKeys = Object.keys(enMap);
    const ruKeys = Object.keys(ruMap);

    for (const file of files) {
      const content = readFileSync(file, 'utf8');
      let match: RegExpExecArray | null;
      while ((match = staticKeyRegex.exec(content)) !== null) {
        const key = (helpers[match[1]!] ?? '') + match[2]!;
        if (!key || key === 'en' || key === 'ru') continue;

        if (key.endsWith('.') || key.endsWith('_')) {
          if (!enKeys.some((k) => k.startsWith(key))) {
            missingInEn.push({ file: file.replace(/.*src[\\/]/, 'src/'), key });
          }
          if (!ruKeys.some((k) => k.startsWith(key))) {
            missingInRu.push({ file: file.replace(/.*src[\\/]/, 'src/'), key });
          }
        } else {
          if (!enMap[key]) {
            missingInEn.push({ file: file.replace(/.*src[\\/]/, 'src/'), key });
          }
          if (!ruMap[key]) {
            missingInRu.push({ file: file.replace(/.*src[\\/]/, 'src/'), key });
          }
        }
      }
    }

    expect(
      missingInEn,
      `Missing translations in EN:\n${JSON.stringify(missingInEn, null, 2)}`,
    ).toEqual([]);
    expect(
      missingInRu,
      `Missing translations in RU:\n${JSON.stringify(missingInRu, null, 2)}`,
    ).toEqual([]);
  });
});
