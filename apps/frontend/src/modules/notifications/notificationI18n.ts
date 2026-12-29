import { i18n } from '@/shared/i18n';
import { formatDate } from '@/shared/formatting/date';
import { formatMoney } from '@/shared/formatting/money';
import { formatNumber } from '@/shared/formatting/number';

// Register inbox-only translations when a view first needs them. Toasts and shell
// state that can appear before the inbox is loaded stay in the shared catalog.
const noticeCopy = {
  notificationBillingInvoiceCreated: ['Выставлен новый счёт', 'New invoice'],
  notificationBillingPaymentPending: [
    'Платёж ожидает подтверждения',
    'Payment awaiting confirmation',
  ],
  notificationBillingPaymentSucceeded: ['Платёж получен', 'Payment received'],
  notificationBillingPaymentFailed: ['Платёж не прошёл', 'Payment failed'],
  notificationBillingPaymentCancelled: ['Платёж отменён', 'Payment cancelled'],
  notificationBillingRefundInitiated: ['Начат возврат средств', 'Refund initiated'],
  notificationBillingRefundCompleted: ['Средства возвращены', 'Refund completed'],
  notificationBillingRefundCancelled: ['Возврат средств отменён', 'Refund cancelled'],
  notificationBillingSubscriptionActivated: ['Подписка активирована', 'Subscription activated'],
  notificationBillingSubscriptionRenewed: ['Подписка продлена', 'Subscription renewed'],
  notificationBillingSubscriptionGraceStarted: [
    'Начался льготный период оплаты',
    'Payment grace period started',
  ],
  notificationBillingSubscriptionExpired: ['Срок подписки истёк', 'Subscription expired'],
  notificationBillingSubscriptionCancelled: ['Подписка отменена', 'Subscription cancelled'],
  notificationBillingWorkspaceRecovered: [
    'Доступ к рабочему пространству восстановлен',
    'Workspace access restored',
  ],
  notificationBillingAmount: ['Сумма {amount}.', 'Amount {amount}.'],
  notificationBillingUntil: ['Подписка действует до {date}.', 'Subscription active until {date}.'],
  notificationBillingGraceUntil: [
    'Льготный период заканчивается {date}.',
    'The grace period ends on {date}.',
  ],
  notificationSecurityAccountCreated: ['Учётная запись создана', 'Account created'],
  notificationSecurityEmailVerification: ['Подтверждение электронной почты', 'Email verification'],
  notificationBrowser: ['Браузер', 'Browser'],
  notificationBrowserMobile: ['Мобильный браузер', 'Mobile browser'],
  notificationBrowserDesktop: ['Браузер на компьютере', 'Desktop browser'],
  notificationCoreSecurity: [
    'Настройки безопасности аккаунта изменились',
    'Account security updated',
  ],
  notificationMissedCall: ['Пропущенный звонок', 'Missed call'],
  notificationStorageConflict: ['Конфликт синхронизации файла', 'File synchronization conflict'],
  notificationClassroomAttention: [
    'Сессия в классе требует внимания',
    'Classroom session needs attention',
  ],
  notificationHomeworkPublished: ['Новое домашнее задание: {title}', 'New homework: {title}'],
  notificationHomeworkSubmitted: ['Работа сдана: {title}', 'Homework submitted: {title}'],
  notificationHomeworkReviewed: ['Работа проверена: {title}', 'Homework reviewed: {title}'],
  notificationHomeworkReturned: [
    'Работа возвращена на доработку: {title}',
    'Homework returned: {title}',
  ],
  notificationHomeworkDeadlineChanged: ['Обновлён срок: {title}', 'Deadline changed: {title}'],
  notificationScheduleCreated: ['Новое занятие: {title}', 'New lesson: {title}'],
  notificationScheduleChanged: ['Изменение в расписании: {title}', 'Schedule changed: {title}'],
  notificationAchievementBody: [
    'Получено новое достижение. Посмотрите условия и результат.',
    'You unlocked an achievement. View its conditions and result.',
  ],
  notificationAchievementUnlocked: ['Получено достижение', 'Achievement unlocked'],
  notificationActivityAssigned: ['Назначена активность: {title}', 'Activity assigned: {title}'],
  notificationActivityRevoked: ['Назначение активности отозвано', 'Activity assignment revoked'],
  notificationActivitySubmitted: [
    'Ответ отправлен на проверку — {title}',
    'Activity submitted — {title}',
  ],
  notificationNeedsReview: [
    'Есть ответы для ручной проверки.',
    'Some answers require manual review.',
  ],
  notificationScore: ['Результат — {score} из {max}.', 'Score — {score} out of {max}.'],
  notificationActivityEvaluated: ['Активность проверена: {title}', 'Activity reviewed: {title}'],
  notificationActivityRegraded: ['Оценка изменена: {title}', 'Score changed: {title}'],
  notificationMediaCompleted: ['Файл обработан', 'File processed'],
  notificationDeviceRevoked: ['Доступ устройства отозван', 'Device access revoked'],
  notificationSecurityGeneric: ['Безопасность аккаунта обновлена', 'Account security updated'],
  notificationSecurityPasswordChanged: ['Пароль изменён', 'Password changed'],
  notificationSecurityPasswordReset: ['Пароль восстановлен', 'Password reset completed'],
  notificationSecurityTotpEnabled: [
    'Двухфакторная аутентификация включена',
    'Two-factor authentication enabled',
  ],
  notificationSecurityTotpDisabled: [
    'Двухфакторная аутентификация отключена',
    'Two-factor authentication disabled',
  ],
  notificationSecurityPasskeyRegistered: ['Ключ доступа добавлен', 'Passkey added'],
  notificationSecurityPasskeyRevoked: ['Ключ доступа отозван', 'Passkey revoked'],
  notificationSecurityExternalLinked: ['Внешний вход подключён', 'External sign-in linked'],
  notificationSecurityExternalUnlinked: ['Внешний вход отключён', 'External sign-in unlinked'],
  notificationSecurityRecoveryRequested: [
    'Запрошено восстановление доступа',
    'Account recovery requested',
  ],
  notificationSecurityRecoveryCompleted: [
    'Восстановление доступа завершено',
    'Account recovery completed',
  ],
  notificationSecurityRecoveryCodes: ['Резервные коды обновлены', 'Recovery codes regenerated'],
} as const;

const familyNoticeCopy = {
  parent_activity_finished: [
    'Ребёнок завершил учебное упражнение.',
    'Your child completed a learning activity.',
  ],
  parent_achievement_unlocked: [
    'Ребёнок получил новое достижение.',
    'Your child unlocked an achievement.',
  ],
  parent_homework_published: ['Назначено новое домашнее задание.', 'New homework was assigned.'],
  parent_homework_recipient_added: [
    'Ребёнку назначено домашнее задание.',
    'Your child was assigned homework.',
  ],
  parent_homework_reviewed: [
    'Работа проверена. Результат доступен в домашних заданиях.',
    'Homework was reviewed. The result is available in Homework.',
  ],
  parent_homework_returned: [
    'Работа возвращена на доработку.',
    'Homework was returned for revision.',
  ],
  parent_homework_deadline_changed: [
    'Изменён срок домашнего задания.',
    'A homework deadline changed.',
  ],
  parent_schedule_changed: ['Расписание ребёнка изменилось.', 'Your child’s schedule changed.'],
  parent_schedule_created: [
    'В расписании ребёнка появилось новое занятие.',
    'A new lesson was added to your child’s schedule.',
  ],
  parent_family_added: [
    'Добавлена семейная связь. Ожидается подтверждение.',
    'A family relationship was added and awaits confirmation.',
  ],
  parent_family_updated: ['Семейная связь обновлена.', 'A family relationship was updated.'],
  parent_family_relationship_changed: [
    'Изменён тип родства.',
    'The family relationship type changed.',
  ],
  parent_family_revoked: [
    'Семейная связь отозвана. Доступ к данным ребёнка прекращён.',
    'A family relationship was revoked. Access to the child data has ended.',
  ],
  parent_family_invitation_revoked: [
    'Приглашение родителя отозвано.',
    'A parent invitation was revoked.',
  ],
  parent_family_confirmed: [
    'Право представительства подтверждено.',
    'Guardianship authority was confirmed.',
  ],
  parent_family_invited: ['Создано приглашение родителя.', 'A parent invitation was issued.'],
} as const;

export const familyNoticeLabels = Object.fromEntries(
  Object.keys(familyNoticeCopy).map((kind) => [kind, 'familyNotice.' + kind]),
);
for (const [locale, index] of [
  ['ru', 0],
  ['en', 1],
] as const) {
  i18n.global.mergeLocaleMessage(locale, {
    workspace: Object.fromEntries(
      Object.entries(noticeCopy).map(([key, copy]) => [key, copy[index]]),
    ),
    familyNotice: Object.fromEntries(
      Object.entries(familyNoticeCopy).map(([kind, copy]) => [kind, copy[index]]),
    ),
  });
}

export const kindLabels: Readonly<Record<string, string>> = {
  achievement_unlocked: 'workspace.notificationAchievementUnlocked',
  core_account_security_changed: 'workspace.notificationCoreSecurity',
  storage_file_conflict: 'workspace.notificationStorageConflict',
  chat_call_missed: 'workspace.notificationMissedCall',
  classroom_session_needs_attention: 'workspace.notificationClassroomAttention',
  homework_published: 'workspace.notificationHomeworkPublished',
  homework_submitted: 'workspace.notificationHomeworkSubmitted',
  homework_reviewed: 'workspace.notificationHomeworkReviewed',
  homework_returned: 'workspace.notificationHomeworkReturned',
  homework_deadline_changed: 'workspace.notificationHomeworkDeadlineChanged',
  schedule_created: 'workspace.notificationScheduleCreated',
  schedule_changed: 'workspace.notificationScheduleChanged',
  activity_assigned: 'workspace.notificationActivityAssigned',
  activity_assignment_revoked: 'workspace.notificationActivityRevoked',
  activity_submitted: 'workspace.notificationActivitySubmitted',
  activity_evaluated: 'workspace.notificationActivityEvaluated',
  activity_regraded: 'workspace.notificationActivityRegraded',
  media_processing_completed: 'workspace.notificationMediaCompleted',
  media_processing_failed: 'workspace.notificationMediaFailed',
  device_revoked: 'workspace.notificationDeviceRevoked',
  'billing.invoice.created': 'workspace.notificationBillingInvoiceCreated',
  'billing.payment.pending': 'workspace.notificationBillingPaymentPending',
  'billing.payment.succeeded': 'workspace.notificationBillingPaymentSucceeded',
  'billing.payment.failed': 'workspace.notificationBillingPaymentFailed',
  'billing.payment.cancelled': 'workspace.notificationBillingPaymentCancelled',
  'billing.refund.initiated': 'workspace.notificationBillingRefundInitiated',
  'billing.refund.completed': 'workspace.notificationBillingRefundCompleted',
  'billing.refund.cancelled': 'workspace.notificationBillingRefundCancelled',
  'billing.subscription.activated': 'workspace.notificationBillingSubscriptionActivated',
  'billing.subscription.renewed': 'workspace.notificationBillingSubscriptionRenewed',
  'billing.subscription.grace_started': 'workspace.notificationBillingSubscriptionGraceStarted',
  'billing.subscription.expired': 'workspace.notificationBillingSubscriptionExpired',
  'billing.subscription.cancelled': 'workspace.notificationBillingSubscriptionCancelled',
  'billing.workspace.recovered': 'workspace.notificationBillingWorkspaceRecovered',
  'auth.account.created': 'workspace.notificationSecurityAccountCreated',
  'auth.email.verification': 'workspace.notificationSecurityEmailVerification',
  'auth.security_change': 'workspace.notificationSecurityGeneric',
  'auth.password.changed': 'workspace.notificationSecurityPasswordChanged',
  'auth.password.reset': 'workspace.notificationSecurityPasswordReset',
  'auth.totp.enabled': 'workspace.notificationSecurityTotpEnabled',
  'auth.totp.disabled': 'workspace.notificationSecurityTotpDisabled',
  'auth.passkey.registered': 'workspace.notificationSecurityPasskeyRegistered',
  'auth.passkey.revoked': 'workspace.notificationSecurityPasskeyRevoked',
  'auth.external_identity.linked': 'workspace.notificationSecurityExternalLinked',
  'auth.external_identity.unlinked': 'workspace.notificationSecurityExternalUnlinked',
  'auth.mfa.recovery_requested': 'workspace.notificationSecurityRecoveryRequested',
  'auth.mfa.recovery_completed': 'workspace.notificationSecurityRecoveryCompleted',
  'auth.recovery_codes.regenerated': 'workspace.notificationSecurityRecoveryCodes',
};

// Only translate the labels generated by the web client and the server.
// A label chosen by the owner of another client is user content.
export const pushBrowser = { mobile: 'Mobile browser', desktop: 'Desktop browser' } as const;

export function pushDeviceLabel(label: string): string {
  const { t } = i18n.global;
  if (label === pushBrowser.mobile) return t('workspace.notificationBrowserMobile');
  if (label === pushBrowser.desktop) return t('workspace.notificationBrowserDesktop');
  if (label === 'Browser') return t('workspace.notificationBrowser');
  return label;
}

export interface NotificationSummary {
  id: string;
  kind: string;
  title: string;
  createdAt: string;
  parentStudentId?: string | null;
  body?: string | null;
  payload?: Record<string, unknown> | [];
}

export function notificationTitle(item: NotificationSummary): string {
  const { t } = i18n.global;
  const familyLabel = item.parentStudentId && familyNoticeLabels[item.kind];
  if (familyLabel) return t(familyLabel);
  const label = kindLabels[item.kind];
  if (label) {
    const title = item.title?.trim();
    const text = t(label, { title: title || '' });
    return title ? text : text.replace(/\s*[:—]\s*$/u, '').trim();
  }
  if (item.kind?.startsWith('auth.')) return t('workspace.notificationSecurityGeneric');
  return item.title || t('nav.notifications');
}

export function notificationBody(item: NotificationSummary): string {
  if (item.parentStudentId) return '';
  const { t, locale } = i18n.global;
  if (item.kind?.startsWith('billing.')) {
    const data = item.payload;
    if (!data || Array.isArray(data)) return '';
    if (
      item.kind === 'billing.invoice.created' ||
      item.kind.startsWith('billing.payment.') ||
      item.kind.startsWith('billing.refund.')
    ) {
      const minor = data.amount_minor ?? data.total_minor;
      const currency = data.currency;
      if (
        typeof minor !== 'number' ||
        !Number.isSafeInteger(minor) ||
        minor < 0 ||
        typeof currency !== 'string' ||
        !/^[A-Z]{3}$/.test(currency)
      )
        return '';
      return t('workspace.notificationBillingAmount', {
        amount: formatMoney(minor, currency, locale.value),
      });
    }
    const grace = item.kind === 'billing.subscription.grace_started';
    if (
      grace ||
      item.kind === 'billing.subscription.activated' ||
      item.kind === 'billing.subscription.renewed'
    ) {
      const instant = grace ? data.grace_until : data.current_period_end;
      if (typeof instant !== 'string' || !Number.isFinite(Date.parse(instant))) return '';
      // Keep the UTC billing day used by the event and the email.
      const date = formatDate(instant, locale.value, 'UTC');
      return grace
        ? t('workspace.notificationBillingGraceUntil', { date })
        : t('workspace.notificationBillingUntil', { date });
    }
    return '';
  }
  if (item.kind === 'achievement_unlocked') return t('workspace.notificationAchievementBody');
  if (item.kind === 'activity_assigned') return '';
  if (item.kind === 'activity_submitted') {
    const payload = Array.isArray(item.payload) ? undefined : item.payload;
    if (payload?.requiresManualReview) return t('workspace.notificationNeedsReview');
    if (typeof payload?.score === 'number' && typeof payload.maxScore === 'number')
      return t('workspace.notificationScore', {
        score: formatNumber(payload.score, locale.value),
        max: formatNumber(payload.maxScore, locale.value),
      });
    return '';
  }
  return item.body ?? '';
}
