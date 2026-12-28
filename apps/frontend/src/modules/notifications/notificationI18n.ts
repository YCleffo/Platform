import { i18n } from '@/shared/i18n';
import { formatNumber } from '@/shared/formatting/number';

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
  if (item.kind === 'achievement_unlocked') return t('education.activityAwardNotice');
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
