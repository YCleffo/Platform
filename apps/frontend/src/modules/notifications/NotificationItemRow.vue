<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { chatT } from '@/modules/chat/chatI18n';
import type { NotificationItem } from '@/shared/api/notificationsApi';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';

defineProps<{
  item: NotificationItem;
  title: string;
  meta: string;
  selected: boolean;
  targetAvailable: boolean;
}>();

const emit = defineEmits<{
  select: [];
  open: [];
  'mark-read': [];
}>();

const { t } = useI18n();
</script>

<template>
  <li
    class="unotif__item"
    :class="{
      'unotif__item--unread': !item.readAt,
    }"
    data-testid="notif-item"
  >
    <div class="unotif__item-lead">
      <AppCheckbox
        :id="`notif-select-${item.id}`"
        class="unotif__checkbox"
        :label="title"
        hide-label
        :model-value="selected"
        data-testid="notif-item-checkbox"
        @update:model-value="emit('select')"
      />
      <div class="unotif__item-body">
        <div class="unotif__item-title-row">
          <strong>
            {{ title }}
          </strong>
          <AppBadge
            v-if="!item.readAt && !item.archivedAt"
            variant="primary"
            size="s"
          >
            {{ chatT('notifUnread') }}
          </AppBadge>
          <AppBadge
            v-if="item.resourceAvailable === false"
            variant="warning"
            data-testid="notif-unavailable-badge"
          >
            {{ t('workspace.notificationsUnavailable') }}
          </AppBadge>
        </div>
        <p v-if="item.body && !item.parentStudentId">
          {{
            item.kind === 'achievement_unlocked' ? t('education.activityAwardNotice') : item.body
          }}
        </p>
        <small class="unotif__item-meta">
          {{ meta }}
        </small>
      </div>
    </div>

    <div class="unotif__item-actions">
      <AppButton
        icon="external-link"
        :label="t('workspace.notificationsOpenTarget')"
        v-if="item.resourcePath || item.roomId"
        size="s"
        variant="secondary"
        :disabled="item.resourceAvailable === false || !targetAvailable"
        data-testid="notif-open-target"
        @click="emit('open')"
      />
      <AppButton
        icon="check"
        :label="t('education.markRead')"
        v-if="!item.readAt && !item.archivedAt"
        size="s"
        variant="ghost"
        :data-testid="'notif-mark-read'"
        @click="emit('mark-read')"
      />
    </div>
  </li>
</template>

<style scoped>
.unotif__item {
  border-bottom: 1px solid var(--border);
  padding: var(--space-10) var(--space-8);
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
  transition: var(--theme-transition);
}

.unotif__item--unread {
  background: var(--surface);
}

.unotif__item-lead {
  display: flex;
  align-items: flex-start;
  gap: var(--space-10);
  flex: 1 1 14rem;
  min-width: 0;
}

.unotif__checkbox {
  margin-top: var(--space-4);
  flex: 0 0 auto;
}

.unotif__item-body {
  min-width: 0;
  overflow-wrap: anywhere;
}

.unotif__item-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}

.unotif__item-body p {
  margin: var(--space-4) 0;
}

.unotif__item-meta {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
}

.unotif__item-actions {
  display: flex;
  align-items: center;
  gap: var(--space-6);
  margin-inline-start: auto;
}
</style>
