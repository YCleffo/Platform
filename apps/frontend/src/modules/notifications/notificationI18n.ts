import { i18n } from '@/shared/i18n';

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
