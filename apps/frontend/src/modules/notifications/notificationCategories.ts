export const NOTIFICATION_CATEGORIES = [
  ['', 'catAll'],
  ['message', 'catMessage'],
  ['homework', 'catHomework'],
  ['assessment', 'catAssessment'],
  ['activity', 'catActivity'],
  ['schedule', 'catSchedule'],
  ['family', 'catFamily'],
  ['storage', 'catStorage'],
  ['media', 'catMedia'],
  ['devices', 'catDevices'],
  ['billing', 'catBilling'],
  ['security', 'catSecurity'],
  ['system', 'catSystem'],
  ['general', 'catGeneral'],
] as const;

export type NotificationCategoryLabelKey = (typeof NOTIFICATION_CATEGORIES)[number][1];

const CATEGORY_LABELS = new Map<string, NotificationCategoryLabelKey>(
  NOTIFICATION_CATEGORIES.filter(([category]) => category !== '').map(([category, label]) => [
    category,
    label,
  ]),
);

export function notificationCategoryLabelKey(category: string): NotificationCategoryLabelKey {
  return CATEGORY_LABELS.get(category) ?? 'catGeneral';
}
